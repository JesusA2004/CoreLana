<?php

use App\Dominios\Contabilidad\Acciones\InstalarCatalogoBase;
use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Servicios\FechaNegocio;
use App\Dominios\Creditos\Servicios\ServicioDevengo;
use App\Dominios\Reestructuras\Acciones\AplicarReestructura;
use App\Dominios\Reestructuras\Acciones\AutorizarReestructura;
use App\Dominios\Reestructuras\Acciones\EnviarAAutorizacion;
use App\Dominios\Reestructuras\Acciones\SimularReestructura;
use App\Dominios\Reestructuras\Enums\EstadoSolicitudReestructura;
use App\Dominios\Reestructuras\Excepciones\ErrorReestructura;
use Brick\Math\BigDecimal;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Soporte/apoyo.php';

/*
| Crédito base (10,000 @ 1 % mensual). Al 01-mar la cuota 1 está vencida: interés 100.00, capital 788.49.
| Política de empresa en estas pruebas: autorización dual para condonaciones > 1,000.00 y SIEMPRE para castigos.
*/

beforeEach(function () {
    $this->c = prepararReestructuras($this);
    app(InstalarCatalogoBase::class)->ejecutar();
    $this->credito = creditoActivo($this->c);
});

function enAutorizacion(array $c, $s)
{
    app(SimularReestructura::class)->ejecutar($s, [], $c['usuario']);
    app(EnviarAAutorizacion::class)->ejecutar($s->refresh(), $c['usuario']);

    return $s->refresh();
}

it('condona con límite por monto y segregación (nadie autoriza lo propio)', function () {
    Carbon::setTestNow('2026-03-01 10:00:00');
    $s = enAutorizacion($this->c, solicitudR($this->c, 'condonacion', $this->credito, [
        'monto_condonacion' => '100.00', 'categorias_condonacion' => ['interes_ordinario'],
    ]));
    expect($s->autorizaciones_requeridas)->toBe(1);
    $autoriza = app(AutorizarReestructura::class);

    // Segregación: el solicitante no autoriza su propia solicitud.
    expect(fn () => $autoriza->autorizar($s, $this->c['usuario']))->toThrow(AuthorizationException::class);
    // Límite por monto: autoriza hasta 50.00 < 100.00.
    $corto = usuarioOriginacion($this->c['empresa']);
    $this->c['autorizador']->limites[$corto->id] = '50.00';
    expect(fn () => $autoriza->autorizar($s->refresh(), $corto))->toThrow(AuthorizationException::class);

    $gerente = usuarioOriginacion($this->c['empresa']);
    $autoriza->autorizar($s->refresh(), $gerente);
    expect($s->refresh()->estado)->toBe(EstadoSolicitudReestructura::Autorizada);

    $r = app(AplicarReestructura::class)->ejecutar($s, $this->c['usuario']);
    expect($r['aplicado'])->toBe('100.00');
    $mov = DB::table('movimientos_credito')->where('credito_id', $this->credito->id)->where('clase_transaccion', 'CONDONACION')->sole();
    expect((string) $mov->monto_aplicado)->toBe('100.00')->and((int) $mov->autorizado_por)->toBe($gerente->id);
    expect(saldosCuotas($this->credito)[1]['interes_ordinario'])->toBe('0.00')
        ->and(saldosCuotas($this->credito)[1]['capital'])->toBe('788.49');
});

it('exige autorización dual de personas distintas sobre el límite de la empresa', function () {
    Carbon::setTestNow('2026-03-01 10:00:00');
    $s = enAutorizacion($this->c, solicitudR($this->c, 'condonacion', $this->credito, ['monto_condonacion' => '1500.00']));
    expect($s->autorizaciones_requeridas)->toBe(2);
    $autoriza = app(AutorizarReestructura::class);
    $uno = usuarioOriginacion($this->c['empresa']);
    $autoriza->autorizar($s, $uno);
    expect($s->refresh()->estado)->toBe(EstadoSolicitudReestructura::EnAutorizacion);
    expect(fn () => $autoriza->autorizar($s->refresh(), $uno))->toThrow(ErrorReestructura::class, 'personas distintas');
    expect(fn () => app(AplicarReestructura::class)->ejecutar($s->refresh(), $this->c['usuario']))->toThrow(ErrorReestructura::class);
    $autoriza->autorizar($s->refresh(), usuarioOriginacion($this->c['empresa']));
    expect($s->refresh()->estado)->toBe(EstadoSolicitudReestructura::Autorizada)
        ->and(DB::table('autorizaciones_reestructura')->where('solicitud_reestructura_id', $s->id)->count())->toBe(2);
});

it('un rechazo cierra la solicitud', function () {
    Carbon::setTestNow('2026-03-01 10:00:00');
    $s = enAutorizacion($this->c, solicitudR($this->c, 'condonacion', $this->credito, ['monto_condonacion' => '100.00']));
    app(AutorizarReestructura::class)->rechazar($s, usuarioOriginacion($this->c['empresa']), 'No procede por historial');
    expect($s->refresh()->estado)->toBe(EstadoSolicitudReestructura::Rechazada)->and($s->motivo_cierre)->toBe('No procede por historial');
});

it('castiga: cuentas de orden, póliza cuadrada, crédito castigado que sigue cobrándose', function () {
    // Cuota 1 vence el 15-feb sin pago: 90 días al 16-may → cartera vencida (Créditos).
    expect(app(ServicioDevengo::class)->marcarVencido($this->credito->id, FechaNegocio::de('2026-05-16')))->toBeTrue();
    Carbon::setTestNow('2026-05-16 10:00:00');

    $s = solicitudR($this->c, 'castigo', $this->credito, ['fecha_efectiva' => '2026-05-16', 'monto_no_reservado' => '0.00', 'motivo' => 'Incobrable tras gestión extrajudicial']);
    $s = hastaAutorizada($this->c, $s, 2);
    expect($s->autorizaciones_requeridas)->toBe(2)->and($s->simulacionVigente->saldo_actual['creditos'][0]['dias_vencido'])->toBe(90);

    $r = app(AplicarReestructura::class)->ejecutar($s, $this->c['usuario']);
    $credito = Credito::query()->find($this->credito->id);
    expect($credito->estado)->toBe(EstadoCredito::Castigado)->and($credito->castigado_en)->not->toBeNull();
    expect($r['credito']['poliza_uuid'] ?? null)->not->toBeNull();

    // Capital vencido castigado completo (10,000.00 sin pagos) contra la estimación (sumas en SQL, sin float).
    $capital = DB::table('partidas_contables as p')->join('cuentas_contables as c', 'c.id', '=', 'p.cuenta_id')
        ->join('polizas as po', 'po.id', '=', 'p.poliza_id')->where('po.evento_tipo', 'castigo.aplicado')->where('c.codigo', '1.3.01')->sum('p.abono');
    expect((string) $capital)->toBe('10000.00');
    $orden = DB::table('partidas_contables as p')->join('cuentas_contables as c', 'c.id', '=', 'p.cuenta_id')
        ->join('polizas as po', 'po.id', '=', 'p.poliza_id')->where('po.evento_tipo', 'castigo.aplicado')
        ->selectRaw("SUM(CASE WHEN c.codigo = '7.1.02' THEN p.cargo ELSE 0 END) AS deudora, SUM(CASE WHEN c.codigo = '7.2.02' THEN p.abono ELSE 0 END) AS acreedora")->first();
    expect($orden->deudora)->toBe($orden->acreedora)
        ->and(BigDecimal::of($orden->deudora)->isGreaterThan('10000.00'))->toBeTrue();
    expect(reestPolizasCuadradas())->toBeTrue();

    // La cobranza continúa: un pago posterior se aplica y se clasifica como recuperación.
    $pago = pagar($credito, '500.00', '2026-05-20');
    expect($pago->aplicado)->toBe('500.00');
    $this->getJson('/api/v1/reestructuras/recuperacion-castigada')->assertOk()
        ->assertJsonPath('data.0.credito_uuid', $credito->uuid)
        ->assertJsonPath('data.0.recuperado', '500.00');
});

it('no castiga créditos que no están en cartera vencida', function () {
    Carbon::setTestNow('2026-03-01 10:00:00');
    $s = solicitudR($this->c, 'castigo', $this->credito, ['motivo' => 'Prueba de castigo prematuro']);
    app(SimularReestructura::class)->ejecutar($s, [], $this->c['usuario']);
    expect($s->refresh()->evaluacion['resultado'])->toBe('no_apta')
        ->and(implode(' ', $s->evaluacion['motivos']))->toContain('cartera vencida');
});
