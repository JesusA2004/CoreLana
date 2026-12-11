<?php

use App\Dominios\Creditos\Consultas\CarteraDispositivoCreditos;
use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Reportes\Enums\TipoCorte;
use App\Dominios\Reportes\Modelos\Corte;
use App\Dominios\Reportes\Servicios\ServicioCortes;
use App\Dominios\Sincronizacion\Contratos\FuenteCarteraDispositivo;
use App\Dominios\Sincronizacion\Datos\ElementoCarteraDispositivo;
use App\Models\User;
use App\Nucleo\Dinero\Decimal;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Soporte/apoyo.php';

/*
| Cortes de cartera (ADR 0005) con créditos reales. Producto base de apoyo.php: 10,000.00 al 1 % mensual,
| 12 cuotas de 888.49 los días 15 desde 2026-02-15, sin IVA ni tolerancia. Tabla calculada a mano
| (saldo × 0.01 redondeado a 2, capital = 888.49 − interés; la última cuota cierra el saldo):
|   n  interés  capital  saldo
|   1  100.00   788.49   9211.51
|   2   92.12   796.37   8415.14
|   3   84.15   804.34   7610.80   …   12  8.80  879.67  0.00      Σ interés = 661.86
| Crédito A: paga 888.49 el 2026-02-15 (cuota 1 completa). Crédito B: sin pagos.
| Corte de cartera 2026-03-20:
|   A: saldo capital 9211.51; atrasado = cuota 2 (796.37 + 92.12 = 888.49); 5 días (15→20 mar), bucket 1-30;
|      saldo actual = 10,661.86 − 888.49 = 9,773.37; capital pendiente = 9211.51 − 796.37 = 8,415.14.
|   B: saldo capital 10,000.00; atrasado = cuotas 1-2 (capital 1,584.86 + interés 192.12 = 1,776.98);
|      33 días (15 feb→20 mar), bucket 31-60; saldo actual 10,661.86.
*/

beforeEach(function () {
    $this->c = prepararCreditos($this);
    $this->a = creditoActivo($this->c);
    $this->b = creditoActivo($this->c);
    pagar($this->a, '888.49', '2026-02-15', $this->c['usuario']);
    $this->t0 = CarbonImmutable::now();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
    Carbon::setTestNow();
});

function cerrarCarteraEn(CarbonImmutable $instante, string $fecha): Corte
{
    CarbonImmutable::setTestNow($instante);
    Carbon::setTestNow($instante);

    return app(ServicioCortes::class)->cerrar(TipoCorte::Cartera, CarbonImmutable::parse($fecha));
}

/** @return array<string, object> contrato => fila del snapshot */
function snapshotPorContrato(Corte $corte): array
{
    return DB::table('snapshots_cartera')->where('corte_id', $corte->id)->orderBy('credito_id')->get()
        ->mapWithKeys(fn ($f) => [(string) $f->contrato => $f])->all();
}

it('al cerrar asigna corte_id a los movimientos de crédito previos y el snapshot cuadra con la tabla calculada a mano', function () {
    $corte = cerrarCarteraEn($this->t0->addMinute(), '2026-03-20');

    $movs = DB::table('movimientos_credito')->whereIn('credito_id', [$this->a->id, $this->b->id]);
    expect((clone $movs)->whereNull('corte_id')->count())->toBe(0)
        ->and((clone $movs)->where('corte_id', $corte->id)->count())->toBe($corte->resumen['movimientos']['creditos.movimientos_credito'])
        ->and($corte->resumen['snapshots']['creditos.cartera'] ?? null)->toBe(2);

    $s = snapshotPorContrato($corte);
    $a = $s[$this->a->numero_contrato];
    $b = $s[$this->b->numero_contrato];

    expect([$a->capital, $a->capital_pagado, $a->saldo_capital, $a->interes, $a->interes_pagado])->toBe(['10000.00', '788.49', '9211.51', '661.86', '100.00'])
        ->and([$a->total_a_pagar, $a->total_pagado, $a->saldo_actual])->toBe(['10661.86', '888.49', '9773.37'])
        ->and([$a->capital_atrasado, $a->interes_atrasado, $a->total_atrasado, $a->capital_pendiente])->toBe(['796.37', '92.12', '888.49', '8415.14'])
        ->and([$a->pagos, $a->pagos_realizados, $a->pagos_pendientes, $a->pagos_atrasados])->toBe([12, 1, 11, 1])
        ->and([$a->numero_siguiente_pago, $a->fecha_siguiente_pago, $a->fecha_primer_pago_realizado])->toBe([2, '2026-03-15', '2026-02-15'])
        ->and([$a->dias_vencido, $a->dias_atraso, $a->dias_mora, $a->bucket, $a->cartera_vencida])->toBe([5, 5, 5, '1-30', '888.49'])
        ->and([$a->estatus, $a->estado_credito, $a->fecha_vencimiento])->toBe(['VIGENTE', 'vigente', '2027-01-15']);

    expect([$b->saldo_capital, $b->saldo_actual, $b->capital_atrasado, $b->interes_atrasado, $b->total_atrasado])
        ->toBe(['10000.00', '10661.86', '1584.86', '192.12', '1776.98'])
        ->and([$b->pagos_atrasados, $b->numero_siguiente_pago, $b->fecha_siguiente_pago, $b->fecha_primer_pago_realizado])->toBe([2, 1, '2026-02-15', null])
        ->and([$b->dias_vencido, $b->bucket, $b->cartera_vencida])->toBe([33, '31-60', '1776.98']);

    // Agregados del corte = Σ filas (cuadre global).
    expect(DB::table('agregados_corte_cartera')->where('corte_id', $corte->id)->sum('saldo_capital'))->toEqual('19211.51');
});

it('un pago registrado después del cierre con fecha valor anterior va al siguiente corte y el corte cerrado no cambia', function () {
    $c1 = cerrarCarteraEn($this->t0->addMinute(), '2026-03-20');
    $columnas = array_values(array_diff(array_keys((array) DB::table('snapshots_cartera')->where('corte_id', $c1->id)->first()), ['id', 'creado_en']));
    $foto = fn () => DB::table('snapshots_cartera')->where('corte_id', $c1->id)->orderBy('credito_id')->get($columnas)->toArray();
    $antes = $foto();

    CarbonImmutable::setTestNow($this->t0->addMinutes(2));
    Carbon::setTestNow($this->t0->addMinutes(2));
    $r = pagar($this->b, '888.49', '2026-03-18', $this->c['usuario']); // fecha valor ANTERIOR al corte 1
    $mov = DB::table('movimientos_credito')->where('uuid', $r->movimientoUuid)->first();
    expect($mov->corte_id)->toBeNull();

    $c2 = cerrarCarteraEn($this->t0->addMinutes(3), '2026-03-21');
    $b1 = snapshotPorContrato($c1)[$this->b->numero_contrato];
    $b2 = snapshotPorContrato($c2)[$this->b->numero_contrato];

    expect(DB::table('movimientos_credito')->where('uuid', $r->movimientoUuid)->value('corte_id'))->toBe($c2->id)
        ->and($foto())->toEqual($antes) // reproducible: el corte cerrado da el mismo resultado
        ->and($b1->total_pagado)->toBe('0.00')
        ->and($b2->total_pagado)->toBe('888.49')
        ->and($b2->fecha_ultimo_pago_realizado)->toBe('2026-03-18')
        // saldo actual del corte 2 = saldo del corte 1 + moratorio asentado por el pago − pago
        ->and(Decimal::texto(Decimal::de($b1->saldo_actual)->plus($b2->interes_moratorio)->minus('888.49')))->toBe($b2->saldo_actual);
});

it('los movimientos de crédito solo admiten asignar corte_id una vez: cualquier otro cambio o borrado falla', function () {
    $corte = cerrarCarteraEn($this->t0->addMinute(), '2026-03-20');
    $id = DB::table('movimientos_credito')->where('credito_id', $this->a->id)->where('tipo', 'pago')->value('id');

    expect(fn () => DB::transaction(fn () => DB::update('UPDATE movimientos_credito SET monto = 1 WHERE id = ?', [$id])))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::update('UPDATE movimientos_credito SET corte_id = NULL WHERE id = ?', [$id])))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::update('UPDATE movimientos_credito SET corte_id = corte_id WHERE id = ?', [$id])))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::update('UPDATE movimientos_credito SET corte_id = ?, motivo = ? WHERE id = ?', [$corte->id, 'x', $id])))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::delete('DELETE FROM movimientos_credito WHERE id = ?', [$id])))->toThrow(QueryException::class)
        ->and(DB::table('movimientos_credito')->where('id', $id)->value('corte_id'))->toBe($corte->id);
});

it('la cartera del paquete offline trae los créditos asignados al gestor con PII mínima y saldos al instante', function () {
    $gestor = User::factory()->create();
    foreach ([$this->a, $this->b] as $credito) {
        DB::table('asignaciones_cartera')->insert([
            'uuid' => (string) Str::uuid7(), 'empresa_id' => $credito->empresa_id, 'credito_id' => $credito->id, 'usuario_id' => $gestor->id,
            'rol' => 'volante_temporal', 'vigente_desde' => '2026-01-01 00:00:00+00', 'motivo' => 'Cobertura de prueba', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }
    $otro = User::factory()->create();

    expect(app(FuenteCarteraDispositivo::class))->toBeInstanceOf(CarteraDispositivoCreditos::class);
    $fuente = app(FuenteCarteraDispositivo::class);
    $instante = CarbonImmutable::parse('2026-03-20 18:00:00+00'); // 12:00 en Ciudad de México

    $cartera = collect(iterator_to_array($fuente->cartera($gestor, new Dispositivo, $instante), false))->keyBy('numeroContrato');
    expect($cartera)->toHaveCount(2)
        ->and(iterator_to_array($fuente->cartera($otro, new Dispositivo, $instante), false))->toBe([]);

    $pf = DB::table('personas_fisicas')->where('persona_id', $this->a->persona_id)->first();
    /** @var ElementoCarteraDispositivo $a */
    $a = $cartera[$this->a->numero_contrato];
    $datos = $a->aArreglo();
    expect($a->nombreCorto)->toBe(ElementoCarteraDispositivo::nombreCorto($pf->nombres, $pf->primer_apellido))
        ->and($a->nombreCorto)->not->toContain((string) $pf->primer_apellido)
        ->and(array_keys($datos))->not->toContain('curp', 'rfc', 'correo', 'clabe', 'domicilio')
        ->and([$a->saldoExigible, $a->diasAtraso, $a->proximaFechaPago, $a->cuotaMonto])->toBe(['888.49', 5, '2026-04-15', '888.49'])
        ->and($datos['saldos_por_concepto']['capital'])->toBe('9211.51')
        ->and($cartera[$this->b->numero_contrato]->saldoExigible)->toBe('1776.98')
        ->and($cartera[$this->b->numero_contrato]->diasAtraso)->toBe(33);

    $cobros = collect(iterator_to_array($fuente->cobrosDelDia($gestor, new Dispositivo, $instante), false));
    // A: cuota 2 atrasada; B: cuotas 1 y 2 atrasadas (ninguna vence hoy).
    expect($cobros)->toHaveCount(3)
        ->and($cobros->where('creditoUuid', $this->b->uuid)->pluck('montoAtrasado')->all())->toBe(['888.49', '888.49'])
        ->and($cobros->where('creditoUuid', $this->a->uuid)->first()->numeroCuota)->toBe(2);
});
