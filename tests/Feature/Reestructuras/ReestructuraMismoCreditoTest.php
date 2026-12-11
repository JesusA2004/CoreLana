<?php

use App\Dominios\Contabilidad\Acciones\InstalarCatalogoBase;
use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\SaldoCredito;
use App\Dominios\Creditos\Servicios\VerificadorIntegridad;
use App\Dominios\Reestructuras\Acciones\AplicarReestructura;
use App\Dominios\Reestructuras\Acciones\ConfigurarPoliticaReestructura;
use App\Dominios\Reestructuras\Acciones\EnviarAAutorizacion;
use App\Dominios\Reestructuras\Acciones\SimularReestructura;
use App\Dominios\Reestructuras\Enums\EstadoSolicitudReestructura;
use App\Dominios\Reestructuras\Excepciones\ErrorReestructura;
use App\Dominios\Reestructuras\Modelos\RegistroReestructura;
use App\Dominios\Reestructuras\Modelos\SimulacionReestructura;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Soporte/apoyo.php';

/*
| Caso calculado a mano (hoja: docs/reestructuras.md §9):
| Crédito 10,000.00, 1 % mensual, 12 pagos, cuota 888.49. Cuota 1 (15-ene → 15-feb) NO pagada:
| capital 788.49 + interés 100.00 vencidos al 01-mar-2026. Cuota 2 en curso (15-feb → 15-mar).
|
| A) Extensión de plazo SIN capitalizar, 18 pagos desde el 15-feb:
|    capital trasladado = 788.49 (vencido) + 9,211.51 (cuota 2..12) = 10,000.00
|    interés vencido 100.00 + moratorio quedan exigibles en la cuota 1 (remanente).
|    cuota nivelada = 10,000 × 0.01 / (1 − 1.01^−18)
|      1.01^18 = 1.196147476; 1/… = 0.836017318; 1 − … = 0.163982682 → 100 / 0.163982682 = 609.8205 → 609.82
|    primera cuota nueva (#2, 15-feb → 15-mar): interés 100.00, capital 509.82.
|
| B) Capitalizando intereses, 12 pagos: principal = 10,000.00 + 100.00 = 10,100.00
|    cuota = 10,100 × 0.01 / (1 − 1.01^−12); 1.01^12 = 1.126825030; 1/… = 0.887449225;
|    1 − … = 0.112550775 → 101 / 0.112550775 = 897.3727 → 897.37 (interés 101.00, capital 796.37).
*/

beforeEach(function () {
    $this->c = prepararReestructuras($this);
    app(InstalarCatalogoBase::class)->ejecutar();
    $this->credito = creditoActivo($this->c);
    Carbon::setTestNow('2026-03-01 10:00:00');
});

it('extiende el plazo con el calendario exacto, conserva la versión anterior y el saldo', function () {
    $credito = $this->credito;
    $antes = SaldoCredito::query()->where('credito_id', $credito->id)->first();
    expect((string) $antes->saldo_capital)->toBe('10000.00');
    $versionAnterior = DB::table('versiones_condiciones_credito')->where('credito_id', $credito->id)->first();

    $s = solicitudR($this->c, 'reestructura', $credito, ['nuevo_plazo' => 18]);
    $s = hastaAutorizada($this->c, $s);
    $sim = $s->simulacionVigente;
    expect((string) $sim->nuevo_principal)->toBe('10000.00')
        ->and($sim->condiciones_nuevas['cuota'])->toBe('609.82')
        ->and($sim->condiciones_nuevas['capital_trasladado'])->toBe('10000.00')
        ->and($sim->condiciones_nuevas['interes_capitalizado'])->toBe('0.00')
        ->and($sim->condiciones_nuevas['primera_cuota'])->toBe(2)
        ->and($sim->tabla_nueva['cuotas'][0]['fecha_vencimiento'])->toBe('2026-03-15')
        ->and($sim->tabla_nueva['cuotas'][0]['interes'])->toBe('100.00')
        ->and($sim->tabla_nueva['cuotas'][0]['capital'])->toBe('509.82')
        ->and($sim->tabla_nueva['totales']['capital'])->toBe('10000.00')
        ->and($sim->cat_nuevo)->not->toBeNull();

    $r = app(AplicarReestructura::class)->ejecutar($s, $this->c['usuario']);
    expect($r['repetida'])->toBeFalse()->and($r['credito']['numero_cuotas'])->toBe(18);
    $s->refresh();
    expect($s->estado)->toBe(EstadoSolicitudReestructura::Aplicada);

    // Versión anterior intacta; la nueva es la vigente.
    $versiones = DB::table('versiones_condiciones_credito')->where('credito_id', $credito->id)->orderBy('numero')->get();
    expect($versiones)->toHaveCount(2)
        ->and((array) $versiones[0])->toEqual((array) $versionAnterior)
        ->and($versiones[1]->motivo)->toBe('reestructura');
    $credito = Credito::query()->find($credito->id);
    expect($credito->version_condiciones_vigente_id)->toBe($versiones[1]->id)
        ->and($credito->subestatus)->toBe('reestructurado')
        ->and($credito->estado)->toBe(EstadoCredito::Vigente)
        ->and($credito->fecha_vencimiento->toDateString())->toBe('2027-08-15'); // 15-feb-2026 + 18 meses

    // Cuotas anteriores 2..12 reemplazadas (no borradas); cuota 1 sigue vigente con interés + moratorio.
    expect(DB::table('cuotas')->where('credito_id', $credito->id)->where('vigente', false)->count())->toBe(11)
        ->and(DB::table('cuotas')->where('credito_id', $credito->id)->where('vigente', true)->count())->toBe(19);
    $saldos = saldosCuotas($credito);
    expect($saldos[1]['capital'])->toBe('0.00')
        ->and($saldos[1]['interes_ordinario'])->toBe('100.00')
        ->and($saldos[2]['capital'])->toBe('509.82')
        ->and($saldos[2]['interes_ordinario'])->toBe('100.00');

    // Σ capital preservado.
    $despues = SaldoCredito::query()->where('credito_id', $credito->id)->first();
    expect((string) $despues->saldo_capital)->toBe('10000.00');
    expect(RegistroReestructura::query()->where('credito_id', $credito->id)->count())->toBe(1)
        ->and(DB::table('relaciones_creditos')->where('credito_origen_id', $credito->id)->where('tipo', 'reestructura')->count())->toBe(1)
        ->and(DB::table('eventos_outbox')->where('tipo', 'creditos.credito_reestructurado')->count())->toBe(1)
        ->and(DB::table('eventos_outbox')->where('tipo', 'reestructuras.solicitud_aplicada')->count())->toBe(1)
        ->and(app(VerificadorIntegridad::class)->verificar())->toBe([]);
});

it('capitaliza intereses vencidos según la política y contabiliza la capitalización', function () {
    $s = solicitudR($this->c, 'reestructura', $this->credito, ['nuevo_plazo' => 12, 'capitalizar_intereses' => true]);
    $s = hastaAutorizada($this->c, $s);
    expect((string) $s->simulacionVigente->nuevo_principal)->toBe('10100.00')
        ->and($s->simulacionVigente->condiciones_nuevas['cuota'])->toBe('897.37')
        ->and($s->simulacionVigente->condiciones_nuevas['interes_capitalizado'])->toBe('100.00');

    $r = app(AplicarReestructura::class)->ejecutar($s, $this->c['usuario']);
    expect($r['credito']['nuevo_principal'])->toBe('10100.00')
        ->and($r['credito']['interes_capitalizado'])->toBe('100.00');
    $saldos = saldosCuotas($this->credito);
    expect($saldos[1]['interes_ordinario'])->toBe('0.00')
        ->and($saldos[2]['interes_ordinario'])->toBe('101.00')
        ->and($saldos[2]['capital'])->toBe('796.37');
    expect((string) SaldoCredito::query()->where('credito_id', $this->credito->id)->value('saldo_capital'))->toBe('10100.00');

    // Póliza de capitalización (regla instalada por Reestructuras): cargo 1.2.01 / abono 1.2.02 por 100.00.
    expect(DB::table('reglas_contabilizacion')->where('evento', 'reestructura.capitalizada')->count())->toBe(1)
        ->and(reestPolizasCuadradas())->toBeTrue();
    $capitalizacion = DB::table('partidas_contables as p')->join('cuentas_contables as c', 'c.id', '=', 'p.cuenta_id')
        ->join('polizas as po', 'po.id', '=', 'p.poliza_id')->where('po.evento_tipo', 'reestructura.capitalizada')
        ->get(['c.codigo', 'p.cargo', 'p.abono']);
    expect($capitalizacion)->toHaveCount(2)
        ->and($capitalizacion->firstWhere('codigo', '1.2.01')->cargo)->toBe('100.00')
        ->and($capitalizacion->firstWhere('codigo', '1.2.02')->abono)->toBe('100.00');
});

it('rechaza capitalizar cuando la política de la empresa no lo permite', function () {
    app(ConfigurarPoliticaReestructura::class)->ejecutar(['permite_capitalizar_intereses' => false], $this->c['usuario']);
    $s = solicitudR($this->c, 'reestructura', $this->credito, ['nuevo_plazo' => 12, 'capitalizar_intereses' => true]);
    app(SimularReestructura::class)->ejecutar($s, [], $this->c['usuario']);
    $s->refresh();
    expect($s->evaluacion['resultado'])->toBe('no_apta')
        ->and(implode(' ', $s->evaluacion['motivos']))->toContain('capitalizar intereses');
    expect(fn () => app(EnviarAAutorizacion::class)->ejecutar($s, $this->c['usuario']))
        ->toThrow(ErrorReestructura::class, 'no es apta');
});

it('aplica una sola vez (idempotente en dominio y por Idempotency-Key)', function () {
    $s = hastaAutorizada($this->c, solicitudR($this->c, 'reestructura', $this->credito, ['nuevo_plazo' => 18]));
    $clave = claveIdem();
    $r1 = $this->postJson("/api/v1/reestructuras/solicitudes/{$s->uuid}/aplicar", [], $clave)->assertCreated();
    $r2 = $this->postJson("/api/v1/reestructuras/solicitudes/{$s->uuid}/aplicar", [], $clave)->assertOk();
    expect($r2->json())->toEqual($r1->json());
    $otra = app(AplicarReestructura::class)->ejecutar($s->refresh(), $this->c['usuario']);
    expect($otra['repetida'])->toBeTrue();
    expect(DB::table('movimientos_credito')->where('credito_id', $this->credito->id)->where('tipo', 'recalculo')->count())->toBe(1)
        ->and(DB::table('versiones_condiciones_credito')->where('credito_id', $this->credito->id)->count())->toBe(2);
});

it('detecta simulación desactualizada si el saldo cambió antes de aplicar', function () {
    $s = hastaAutorizada($this->c, solicitudR($this->c, 'reestructura', $this->credito, ['nuevo_plazo' => 18]));
    pagar($this->credito, '300.00', '2026-03-01');
    expect(fn () => app(AplicarReestructura::class)->ejecutar($s, $this->c['usuario']))
        ->toThrow(ErrorReestructura::class, 'vuelva a simular');
    expect(DB::table('versiones_condiciones_credito')->where('credito_id', $this->credito->id)->count())->toBe(1);
});

it('guarda simulaciones inmutables y un historial de estados', function () {
    $s = solicitudR($this->c, 'reestructura', $this->credito, ['nuevo_plazo' => 18]);
    app(SimularReestructura::class)->ejecutar($s, [], $this->c['usuario']);
    app(SimularReestructura::class)->ejecutar($s->refresh(), ['nuevo_plazo' => 24], $this->c['usuario']);
    expect(SimulacionReestructura::query()->where('solicitud_reestructura_id', $s->id)->count())->toBe(2);
    $sim = SimulacionReestructura::query()->where('solicitud_reestructura_id', $s->id)->first();
    // Savepoint: el error del trigger no aborta la transacción de la prueba.
    expect(fn () => DB::transaction(fn () => DB::table('simulaciones_reestructura')->where('id', $sim->id)->update(['diferencia' => '0'])))
        ->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('historial_estado_reestructura')->where('solicitud_reestructura_id', $s->id)->delete()))
        ->toThrow(QueryException::class);
    expect(DB::table('historial_estado_reestructura')->where('solicitud_reestructura_id', $s->id)->pluck('estado_nuevo')->all())
        ->toBe(['borrador', 'simulada', 'simulada']);
});
