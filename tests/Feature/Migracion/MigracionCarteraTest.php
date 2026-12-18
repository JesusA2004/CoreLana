<?php

use App\Dominios\Contabilidad\Modelos\Poliza;
use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\SaldoCredito;
use App\Dominios\Migracion\Enums\EstadoFila;
use App\Dominios\Migracion\Modelos\FilaMigracion;
use App\Dominios\Migracion\Modelos\LoteMigracion;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Pagos\Datos\DatosPagoCaja;
use App\Dominios\Pagos\Servicios\ServicioPagos;
use App\Dominios\Personas\Modelos\Cliente;
use App\Dominios\Personas\Modelos\Persona;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/Soporte/apoyo.php';

/*
| Cartera sintética al corte 2026-01-10 (fixtures/cartera_saldos.csv + cartera_calendario.csv).
| Cálculos a mano (docs/migracion.md §8):
|  ORI25M0007 vigente mensual: cuotas 3 (12-15→01-15: capital 750.00 + interés 15.00) y 4 (01-15→02-15:
|    750.00 + 7.50) ⇒ capital 1,500.00, interés 22.50, total 1,522.50. Devengado al corte de la cuota 3:
|    15.00 × 26/31 = 12.58; cuota 4 aún no inicia ⇒ 0.
|  10ABC000123 vencido catorcenal: cuotas 2–6 de 700.00 + 20.00; moratorio Lendus 40.00 + 15.00 + 8.00 =
|    63.00; cargo por vencimiento 100.00 en la cuota 2 (vence 2025-11-26 ⇒ 45 días al corte). Total 3,763.00.
|    Interés de cuotas vencidas 4 × 20.00 = 80.00 + cuota 6 (01-07→01-21) 20.00 × 3/14 = 4.29 ⇒ 84.29.
|  10ABC000124 vigente mensual (misma CURP que ORI25M0007): 1,000.00 + 20.00 y 1,000.00 + 10.00 ⇒ 2,030.00;
|    devengado 20.00 × 21/31 = 13.55.
|  Filas con error: 10ABC000125 (Σ conceptos 1,000.00 ≠ saldo actual 999.00), 10ABC000126 (oficina sin
|    mapeo) y una cuota de un contrato inexistente (ZZZ999).
|  Póliza de apertura: capital 3,500.00 + interés 26.13 (12.58 + 13.55) + capital vencido 3,500.00 +
|    interés vencido 84.29 + moratorio vencido 63.00 + cargos 100.00 = 7,273.42 contra cuenta puente.
*/

beforeEach(function () {
    $this->c = prepararMigracion($this);
});

it('valida por fila sin abortar: reporta los errores y deja válidas las demás', function () {
    $lote = cargarCartera($this);
    expect($lote->estado->value)->toBe('cargado')->and($lote->filas_total)->toBe(17);

    $this->postJson("/api/v1/migracion/lotes/{$lote->uuid}/validar")->assertStatus(202)
        ->assertJsonPath('data.estado', 'con_errores')
        ->assertJsonPath('data.filas.con_error', 3);

    $errores = $this->getJson("/api/v1/migracion/lotes/{$lote->uuid}/filas?estado=con_error")->assertOk()->json('data');
    $porClave = collect($errores)->mapWithKeys(fn ($f) => [$f['clave'] => collect($f['errores'])->pluck('codigo')->all()]);
    expect($porClave['10ABC000125'])->toBe(['suma_conceptos'])
        ->and($porClave['10ABC000126'])->toBe(['sucursal_sin_mapeo'])
        ->and($porClave['ZZZ999'])->toBe(['cuota_sin_credito']);

    // Advertencias: tasa en porcentaje (12 → 0.12), frecuencia fuera de producto, persona repetida.
    $a = FilaMigracion::query()->where('lote_id', $lote->id)->where('clave', 'ORI25M0007')->where('tipo_registro', 'credito')->sole();
    expect(collect($a->advertencias)->pluck('codigo')->all())->toContain('tasa_porcentaje')
        ->and($a->normalizado['tasa_anual'])->toBe('0.120000000000')
        ->and($a->normalizado['dias_vencido_calculado'])->toBe(0);
    $b = FilaMigracion::query()->where('lote_id', $lote->id)->where('clave', '10ABC000123')->where('tipo_registro', 'credito')->sole();
    expect($b->normalizado['dias_vencido_calculado'])->toBe(45)->and($b->normalizado['estatus'])->toBe('vencido');
    $cc = FilaMigracion::query()->where('lote_id', $lote->id)->where('clave', '10ABC000124')->where('tipo_registro', 'credito')->sole();
    expect($cc->clave_persona)->toBe($a->clave_persona)
        ->and(collect($cc->advertencias)->pluck('codigo')->all())->not->toContain('nombre_distinto');

    // La API nunca devuelve la fila original (PII).
    $json = json_encode($this->getJson("/api/v1/migracion/lotes/{$lote->uuid}/filas")->json());
    expect($json)->not->toContain('PUFA800101MDFRCN01')->not->toContain('Ficticia');

    // No se puede simular con errores sin omitirlos.
    $this->postJson("/api/v1/migracion/lotes/{$lote->uuid}/simular")->assertStatus(409)->assertJsonPath('error.codigo', 'migracion.lote_con_errores');
});

it('la simulación no deja datos y concilia al centavo', function () {
    $lote = cargarCartera($this);
    $this->postJson("/api/v1/migracion/lotes/{$lote->uuid}/validar")->assertStatus(202);
    $antes = ['creditos' => Credito::query()->count(), 'personas' => Persona::query()->count(), 'polizas' => Poliza::query()->count(), 'mov' => DB::table('movimientos_credito')->count()];

    $r = $this->postJson("/api/v1/migracion/lotes/{$lote->uuid}/simular", ['omitir_errores' => true])->assertStatus(202)
        ->assertJsonPath('data.estado', 'simulado');

    expect(['creditos' => Credito::query()->count(), 'personas' => Persona::query()->count(), 'polizas' => Poliza::query()->count(), 'mov' => DB::table('movimientos_credito')->count()])->toBe($antes)
        ->and(FilaMigracion::query()->where('lote_id', $lote->id)->where('estado', EstadoFila::Aplicada->value)->count())->toBe(0);

    $lote->refresh();
    expect($lote->resumen['simulacion']['creditos'])->toBe(3)
        ->and($lote->resumen['simulacion']['personas_nuevas'])->toBe(2)
        ->and($lote->resumen['simulacion']['poliza']['importes'])->toEqual([
            'capital' => '3500.00', 'interes' => '26.13', 'capital_vencido' => '3500.00', 'interes_vencido' => '84.29', 'moratorio_vencido' => '63.00', 'cargo' => '100.00',
        ])
        ->and($lote->resumen['simulacion']['conciliacion'])->toBe(['creditos' => 3, 'con_diferencia' => 0, 'diferencia_total' => '0.00']);

    $conc = $this->getJson("/api/v1/migracion/lotes/{$lote->uuid}/conciliacion?etapa=simulacion")->assertOk();
    $total = collect($conc->json('totales'))->firstWhere('concepto', 'total');
    expect($total)->toBe(['numero_contrato' => null, 'concepto' => 'total', 'saldo_origen' => '7315.50', 'saldo_corelana' => '7315.50', 'diferencia' => '0.00', 'estado' => 'cuadra']);
});

it('exige autorización de otra persona y que el lote esté simulado', function () {
    $lote = cargarCartera($this);
    $this->postJson("/api/v1/migracion/lotes/{$lote->uuid}/validar")->assertStatus(202);

    Sanctum::actingAs($this->c['autorizador_lote']);
    $this->postJson("/api/v1/migracion/lotes/{$lote->uuid}/autorizar")->assertStatus(409)->assertJsonPath('error.codigo', 'migracion.requiere_simulacion');

    Sanctum::actingAs($this->c['usuario']);
    $this->postJson("/api/v1/migracion/lotes/{$lote->uuid}/simular", ['omitir_errores' => true])->assertStatus(202);
    $this->postJson("/api/v1/migracion/lotes/{$lote->uuid}/aplicar", [], ['Idempotency-Key' => (string) Str::uuid()])
        ->assertStatus(409)->assertJsonPath('error.codigo', 'migracion.requiere_autorizacion');
    $this->postJson("/api/v1/migracion/lotes/{$lote->uuid}/autorizar")->assertForbidden(); // quien cargó no autoriza
    expect(Credito::query()->count())->toBe(0);
});

it('de extremo a extremo: 3 créditos con saldos exactos por concepto, calendario, persona deduplicada y póliza cuadrada', function () {
    $lote = migrarCartera($this, $this->c);

    expect($lote->estado->value)->toBe('aplicado')
        ->and($lote->filas_aplicadas)->toBe(3 + 9) // 3 contratos + 9 cuotas
        ->and(Credito::query()->count())->toBe(3);

    $a = Credito::query()->where('numero_contrato', 'ORI25M0007')->sole();
    $b = Credito::query()->where('numero_contrato', '10ABC000123')->sole();
    $cc = Credito::query()->where('numero_contrato', '10ABC000124')->sole();

    expect($a->estado)->toBe(EstadoCredito::Vigente)->and($a->origen_credito)->toBe('migracion')
        ->and($a->numero_contrato_origen)->toBe('ORI25M0007')
        ->and($a->fecha_corte_migracion->toDateString())->toBe('2026-01-10')
        ->and((string) $a->monto)->toBe('3000.00')
        ->and(saldosMigrados($a->id))->toBe(['capital' => '1500.00', 'interes_ordinario' => '22.50']);
    expect($b->estado)->toBe(EstadoCredito::Vencido)
        ->and(saldosMigrados($b->id))->toBe(['capital' => '3500.00', 'cargo_vencimiento' => '100.00', 'interes_moratorio' => '63.00', 'interes_ordinario' => '100.00']);
    expect(saldosMigrados($cc->id))->toBe(['capital' => '2000.00', 'interes_ordinario' => '30.00']);

    // Calendario remanente exacto (números y fechas de Lendus).
    $cuotasB = DB::table('cuotas')->where('credito_id', $b->id)->where('vigente', true)->orderBy('numero')->get(['numero', 'fecha_inicio', 'fecha_vencimiento']);
    expect($cuotasB->pluck('numero')->all())->toBe([2, 3, 4, 5, 6])
        ->and($cuotasB->first()->fecha_vencimiento)->toBe('2025-11-26')
        ->and($cuotasB->last()->fecha_vencimiento)->toBe('2026-01-21');

    // Saldos del crédito y días de atraso históricos.
    $sb = SaldoCredito::query()->where('credito_id', $b->id)->sole();
    expect((string) $sb->saldo_capital)->toBe('3500.00')->and((string) $sb->saldo_total)->toBe('3763.00')
        ->and((int) $sb->dias_atraso)->toBe(45);
    expect((string) SaldoCredito::query()->where('credito_id', $a->id)->value('saldo_total'))->toBe('1522.50');

    // Un movimiento inmutable por concepto, clase MIGRACION, nunca pagos.
    $movs = DB::table('movimientos_credito')->where('credito_id', $b->id)->get(['tipo', 'clase_transaccion']);
    expect($movs->pluck('tipo')->unique()->values()->all())->toBe(['saldo_inicial_migracion'])
        ->and($movs->pluck('clase_transaccion')->unique()->values()->all())->toBe(['MIGRACION'])
        ->and($movs)->toHaveCount(4)
        ->and(DB::table('pagos')->count())->toBe(0);

    // Persona deduplicada: ORI25M0007 y 10ABC000124 son del mismo cliente.
    expect($a->cliente_id)->toBe($cc->cliente_id)->and($a->cliente_id)->not->toBe($b->cliente_id)
        ->and(Persona::query()->count())->toBe(Persona::query()->count())
        ->and(Cliente::query()->whereIn('id', [$a->cliente_id, $b->cliente_id])->count())->toBe(2);

    // Asignación de cartera al gestor.
    expect(DB::table('asignaciones_cartera')->where('credito_id', $a->id)->where('rol', 'titular')->whereNull('vigente_hasta')->value('usuario_id'))->toBe($this->c['gestor']->id);

    // Póliza única y cuadrada.
    $poliza = Poliza::query()->where('evento_tipo', 'migracion.saldos_iniciales')->sole();
    $sumas = DB::table('partidas_contables')->where('poliza_id', $poliza->id)->selectRaw('SUM(cargo) AS c, SUM(abono) AS a')->first();
    expect((string) $sumas->c)->toBe('7273.42')->and((string) $sumas->a)->toBe('7273.42')
        ->and($lote->poliza_uuid)->toBe($poliza->uuid);
    $puente = DB::table('partidas_contables as p')->join('cuentas_contables as c', 'c.id', '=', 'p.cuenta_id')
        ->where('p.poliza_id', $poliza->id)->where('c.codigo', '2.9.01')->sum('p.abono');
    expect((string) $puente)->toBe('7273.42');

    // Conciliación de aplicación: cero diferencias.
    expect($lote->resumen['aplicacion']['conciliacion'])->toBe(['creditos' => 3, 'con_diferencia' => 0, 'diferencia_total' => '0.00']);

    // El folio de contratos de la sucursal ORI/25/M avanzó a 7 (Originación no repetirá ORI25M0007).
    $sucursalId = $this->c['sucursal']->id;
    expect((int) DB::table('secuencias_folios')->where('serie', 'contrato')->where('ambito', "{$sucursalId}:25:M")->value('ultimo_valor'))->toBe(7);
});

it('aplicar es idempotente: misma clave, nueva clave y filas ya aplicadas no duplican', function () {
    $lote = migrarCartera($this, $this->c);
    $clave = (string) Str::uuid();
    $this->postJson("/api/v1/migracion/lotes/{$lote->uuid}/aplicar", [], ['Idempotency-Key' => $clave])->assertStatus(202)->assertJsonPath('data.estado', 'aplicado');
    $this->postJson("/api/v1/migracion/lotes/{$lote->uuid}/aplicar", [], ['Idempotency-Key' => $clave])->assertOk();

    // Reaplicación tras una falla: una fila ya creada vuelve a «valida» y el lote a con_errores.
    $fila = FilaMigracion::query()->where('lote_id', $lote->id)->where('clave', 'ORI25M0007')->where('tipo_registro', 'credito')->sole();
    $fila->forceFill(['estado' => EstadoFila::Valida])->save();
    DB::table('lotes_migracion')->where('id', $lote->id)->update(['estado' => 'con_errores']);
    $this->postJson("/api/v1/migracion/lotes/{$lote->uuid}/aplicar", [], ['Idempotency-Key' => (string) Str::uuid()])->assertStatus(202)->assertJsonPath('data.estado', 'aplicado');

    expect(Credito::query()->count())->toBe(3)
        ->and(DB::table('movimientos_credito')->count())->toBe(2 + 4 + 2)
        ->and(Poliza::query()->where('evento_tipo', 'migracion.saldos_iniciales')->count())->toBe(1);

    // El mismo archivo no se vuelve a cargar mientras el lote no se revierta.
    $r = $this->post('/api/v1/migracion/lotes', ['tipo_fuente' => 'cartera', 'fecha_corte' => '2026-01-10',
        'archivos' => ['saldos' => fixtureMigracion('cartera_saldos.csv'), 'calendario' => fixtureMigracion('cartera_calendario.csv')]], ['Accept' => 'application/json']);
    $r->assertOk()->assertJsonPath('data.uuid', $lote->uuid);
});

it('detecta una diferencia deliberada en la conciliación y la exporta en CSV', function () {
    $lote = migrarCartera($this, $this->c);
    $fila = FilaMigracion::query()->where('lote_id', $lote->id)->where('clave', 'ORI25M0007')->where('tipo_registro', 'credito')->sole();
    $n = $fila->normalizado;
    $n['saldos']['capital'] = '1500.01'; // el sistema anterior reporta un centavo más
    $fila->forceFill(['normalizado' => $n])->save();

    $this->postJson("/api/v1/migracion/lotes/{$lote->uuid}/conciliar")->assertOk()
        ->assertJson(['data' => ['creditos' => 3, 'con_diferencia' => 1, 'diferencia_total' => '-0.01']]);
    $dif = $this->getJson("/api/v1/migracion/lotes/{$lote->uuid}/conciliacion?etapa=revision&solo_diferencias=1")->assertOk()->json('data');
    expect($dif)->toContain(['numero_contrato' => 'ORI25M0007', 'concepto' => 'capital', 'saldo_origen' => '1500.01', 'saldo_corelana' => '1500.00', 'diferencia' => '-0.01', 'estado' => 'diferencia']);

    $csv = $this->get("/api/v1/migracion/lotes/{$lote->uuid}/conciliacion/exportar?etapa=revision")->assertOk()->streamedContent();
    expect($csv)->toContain('ORI25M0007,capital,1500.01,1500.00,-0.01,diferencia')
        ->toContain('"TOTAL LOTE",total,7315.51,7315.50,-0.01,diferencia');
});

it('un crédito migrado recibe un pago normal en caja con resultado exacto', function () {
    $lote = migrarCartera($this, $this->c);
    $a = Credito::query()->where('numero_contrato', 'ORI25M0007')->sole();
    Carbon::setTestNow('2026-01-15 10:00:00');
    cajaAbiertaPagos($this->c);

    // A mano: la cuota 3 vence hoy: interés 15.00 + capital 750.00 = 765.00. Queda la cuota 4: 750.00 + 7.50.
    $r = app(ServicioPagos::class)->registrarPagoCaja(new DatosPagoCaja($a->uuid, '765.00', $this->c['usuario']));
    $pago = $r->pago->fresh();
    expect($r->estado)->toBe('aplicado')
        ->and((string) $pago->monto_aplicado)->toBe('765.00')
        ->and((string) $pago->saldo_anterior)->toBe('1522.50')
        ->and(saldosMigrados($a->id))->toBe(['capital' => '750.00', 'interes_ordinario' => '7.50'])
        ->and((string) SaldoCredito::query()->where('credito_id', $a->id)->value('saldo_capital'))->toBe('750.00')
        ->and(DB::table('cuotas')->where('credito_id', $a->id)->where('numero', 3)->value('estado'))->toBe('pagada');

    // Con operaciones posteriores el lote ya no se puede revertir.
    $this->postJson("/api/v1/migracion/lotes/{$lote->uuid}/revertir", ['motivo' => 'Prueba de reversión bloqueada'], ['Idempotency-Key' => (string) Str::uuid()])
        ->assertStatus(409)->assertJsonPath('error.codigo', 'migracion.reversion_bloqueada');
});

it('revierte el lote completo con compensaciones y permite volver a cargar el archivo', function () {
    $lote = migrarCartera($this, $this->c);
    $this->postJson("/api/v1/migracion/lotes/{$lote->uuid}/revertir", ['motivo' => 'Cifras de Lendus equivocadas'], ['Idempotency-Key' => (string) Str::uuid()])
        ->assertStatus(202)->assertJsonPath('data.estado', 'revertido');

    expect(Credito::query()->where('estado', '<>', EstadoCredito::Cancelado->value)->count())->toBe(0)
        ->and(DB::table('movimientos_credito')->where('tipo', 'reverso')->count())->toBe(8)
        ->and(DB::table('asignaciones_cartera')->where('rol', 'titular')->whereNull('vigente_hasta')->count())->toBe(0);
    $neto = DB::selectOne("SELECT SUM(CASE WHEN d.efecto IN ('cargo','ajuste') THEN d.monto ELSE -d.monto END) AS s FROM detalles_movimiento_credito d")->s;
    expect((string) $neto)->toBe('0.00');
    $original = Poliza::query()->where('evento_tipo', 'migracion.saldos_iniciales')->sole();
    expect(Poliza::query()->where('poliza_reversada_id', $original->id)->exists())->toBeTrue();

    // El mismo archivo se puede volver a cargar (nuevo lote) y los números de contrato quedan libres.
    $nuevo = cargarCartera($this);
    expect($nuevo->uuid)->not->toBe($lote->uuid);
});

it('aísla los lotes por empresa', function () {
    $lote = cargarCartera($this);
    $otra = Empresa::factory()->create();
    enEmpresa($otra, function () use ($lote) {
        expect(LoteMigracion::query()->count())->toBe(0)
            ->and(FilaMigracion::query()->count())->toBe(0);
        $this->getJson("/api/v1/migracion/lotes/{$lote->uuid}")->assertNotFound();
    });
});
