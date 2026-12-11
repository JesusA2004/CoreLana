<?php

use App\Dominios\Contabilidad\Acciones\InstalarCatalogoBase;
use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Enums\EstrategiaExcedente;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\SaldoCredito;
use App\Dominios\Creditos\Servicios\FechaNegocio;
use App\Dominios\Creditos\Servicios\ServicioCredito;
use App\Dominios\Creditos\Servicios\ServicioDevengo;
use App\Dominios\Creditos\Servicios\VerificadorIntegridad;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Soporte/apoyo.php';

/*
| Crédito base: 10,000.00, 1 % mensual, desembolso 2026-01-15, cuota 1 (2026-01-15 → 2026-02-15,
| 31 días) con interés 100.00 y capital 788.49. Moratorio 18 % anual real/360 sobre capital vencido.
*/

function devengar(Credito $c, string $fecha): array
{
    return app(ServicioDevengo::class)->devengarCredito($c->id, FechaNegocio::de($fecha));
}

function polizasCuadradas(): bool
{
    return DB::table('partidas_contables')->selectRaw('poliza_id, SUM(cargo) c, SUM(abono) a')->groupBy('poliza_id')
        ->havingRaw('SUM(cargo) <> SUM(abono)')->count() === 0;
}

it('devenga el interés lineal, es idempotente y contabiliza pólizas cuadradas', function () {
    $c = prepararCreditos($this);
    app(InstalarCatalogoBase::class)->ejecutar();
    $credito = creditoActivo($c);

    // 10 días: 100 × 10/31 = 32.258064516129 → contable 32.26
    $r = devengar($credito, '2026-01-25');
    expect($r)->toBe(['dias' => 10, 'interes' => '32.26']);
    expect(devengar($credito, '2026-01-25'))->toBe(['dias' => 0, 'interes' => '0.00']);
    expect(DB::table('devengos')->where('credito_id', $credito->id)->count())->toBe(10);

    // Al vencimiento el acumulado es exactamente el interés de la tabla.
    devengar($credito, '2026-02-15');
    expect((string) DB::table('devengos')->where('credito_id', $credito->id)->sum('monto_contable'))->toBe('100.00');
    expect((string) SaldoCredito::query()->where('credito_id', $credito->id)->value('interes_devengado'))->toBe('100.000000000000');

    $polizas = DB::table('polizas')->where('empresa_id', $c['empresa']->id)->count();
    expect($polizas)->toBe(2)->and(polizasCuadradas())->toBeTrue();
    expect(app(VerificadorIntegridad::class)->verificar())->toBe([]);
});

it('calcula días de atraso, mora y moratorio a fechas conocidas', function () {
    $c = prepararCreditos($this);
    $credito = creditoActivo($c);

    devengar($credito, '2026-02-20');
    $s = SaldoCredito::query()->where('credito_id', $credito->id)->first();
    // cuota 1 vencida el 2026-02-15, sin tolerancia: 5 días; moratorio 788.49 × 0.18 × 5/360 = 1.971225 → 1.97
    expect([$s->dias_vencido, $s->dias_atraso, $s->dias_mora, $s->tramo_mora])->toBe([5, 5, 5, '1-30'])
        ->and((string) $s->saldo_moratorio)->toBe('1.97')
        ->and((string) $s->capital_atrasado)->toBe('788.49')
        ->and($s->cuotas_vencidas)->toBe(1);

    // Pagando solo el interés queda capital vencido: dias_mora sigue; pagando todo vuelve a 0.
    pagar($credito, '888.49', '2026-02-20', estrategia: EstrategiaExcedente::SaldoAFavor);
    $s->refresh();
    // 1.97 moratorio + 100 interés + 786.52 capital; quedan 1.97 de capital vencido.
    expect((string) $s->capital_atrasado)->toBe('1.97')->and($s->dias_mora)->toBe(5);
    pagar($credito, '1.97', '2026-02-20');
    $s->refresh();
    expect([$s->dias_vencido, $s->dias_atraso, $s->dias_mora, $s->tramo_mora])->toBe([0, 0, 0, '0']);
});

it('respeta los días de tolerancia del producto en atraso y moratorio', function () {
    $c = prepararCreditos($this, ['tolerancia_dias_moratorio' => 3]);
    $credito = creditoActivo($c);

    devengar($credito, '2026-02-17');
    $s = SaldoCredito::query()->where('credito_id', $credito->id)->first();
    // fecha límite 2026-02-18: vencido 2 días, atraso 0, sin moratorio.
    expect([$s->dias_vencido, $s->dias_atraso])->toBe([2, 0])->and((string) $s->saldo_moratorio)->toBe('0.00');

    devengar($credito, '2026-02-20');
    $s->refresh();
    // Pasada la tolerancia el moratorio corre desde el día siguiente al vencimiento: 5 días → 1.97
    expect([$s->dias_vencido, $s->dias_atraso])->toBe([5, 5])->and((string) $s->saldo_moratorio)->toBe('1.97');
});

it('traspasa a cartera vencida a los 90 días y regulariza solo tras el pago sostenido', function () {
    $c = prepararCreditos($this);
    app(InstalarCatalogoBase::class)->ejecutar();
    $credito = creditoActivo($c);
    $servicio = app(ServicioDevengo::class);

    expect($servicio->marcarVencido($credito->id, FechaNegocio::de('2026-05-15')))->toBeFalse(); // 89 días
    expect($servicio->marcarVencido($credito->id, FechaNegocio::de('2026-05-16')))->toBeTrue();  // 90 días
    $credito->refresh();
    expect($credito->estado)->toBe(EstadoCredito::Vencido)->and($credito->fecha_traspaso_vencida->toDateString())->toBe('2026-05-16');
    expect(DB::table('movimientos_credito')->where('credito_id', $credito->id)->where('tipo', 'traspaso_vencida')->count())->toBe(1);
    expect(DB::table('eventos_outbox')->where('tipo', 'creditos.credito_vencido')->count())->toBe(1);
    expect(DB::table('historial_estado_credito')->where('credito_id', $credito->id)->pluck('estado_nuevo')->all())->toBe(['pendiente_desembolso', 'vigente', 'vencido']);

    $credito->refresh();
    expect($credito->pago_sostenido_requerido)->toBeTrue()->and($credito->pago_sostenido_motivo)->toBe('cartera_vencida');

    $cot = app(ServicioCredito::class)->cotizarLiquidacion($credito->uuid, '2026-05-16');
    $vencido = $cot['vencido'];
    pagar($credito, $vencido, '2026-05-16', estrategia: EstrategiaExcedente::SaldoAFavor);
    // Al corriente pero sin pago sostenido (3 cuotas posteriores al traspaso pagadas a tiempo): sigue vencido.
    expect(Credito::query()->find($credito->id)->estado)->toBe(EstadoCredito::Vencido);
    // Cuotas 5, 6 y 7 (vencen 06-15, 07-15, 08-15) pagadas el día de su vencimiento: 888.49 cada una.
    pagar($credito, '888.49', '2026-06-15');
    pagar($credito, '888.49', '2026-07-15');
    expect(Credito::query()->find($credito->id)->pagos_sostenidos_consecutivos)->toBe(2)
        ->and(Credito::query()->find($credito->id)->estado)->toBe(EstadoCredito::Vencido);
    pagar($credito, '888.49', '2026-08-15');
    $credito->refresh();
    expect($credito->estado)->toBe(EstadoCredito::Vigente)->and($credito->pago_sostenido_alcanzado_en->toDateString())->toBe('2026-08-15');
    expect(DB::table('historial_estado_credito')->where('credito_id', $credito->id)->pluck('estado_nuevo')->all())->toBe(['pendiente_desembolso', 'vigente', 'vencido', 'vigente']);
    expect(DB::table('eventos_outbox')->where('tipo', 'creditos.pago_sostenido_alcanzado')->count())->toBe(1)
        ->and(DB::table('eventos_outbox')->where('tipo', 'creditos.credito_regularizado')->count())->toBe(1);
    expect(polizasCuadradas())->toBeTrue();
    expect(app(VerificadorIntegridad::class)->verificar())->toBe([]);
});
