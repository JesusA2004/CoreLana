<?php

use App\Dominios\Contabilidad\Datos\DatosPoliza;
use App\Dominios\Contabilidad\Datos\EventoContable;
use App\Dominios\Contabilidad\Datos\TerceroContable;
use App\Dominios\Contabilidad\Enums\TipoPoliza;
use App\Dominios\Contabilidad\Servicios\ConciliacionContable;
use App\Dominios\Contabilidad\Servicios\MotorContabilizacion;
use App\Dominios\Contabilidad\Servicios\ServicioPolizas;
use Illuminate\Support\Str;
use Tests\Feature\Contabilidad\Soporte\EscenarioContable as E;

/*
| Crédito 1: desembolso 10,000 (03-01) ; pago capital 2,500 (03-10) ; devengo interés 300 (03-31)
| Crédito 2: desembolso 4,000 (03-05) ; pago capital 4,000 (04-02) -> saldo 0
| Esperado 1.2.01 al 03-31: crédito 1 = 7,500 ; crédito 2 = 4,000 ; total 11,500
| Esperado 1.2.01 al 04-30: crédito 1 = 7,500 ; crédito 2 = 0
| Esperado 1.2 (subcuentas) al 03-31 = 11,500 + 300 = 11,800
*/

beforeEach(function () {
    $this->empresa = E::empresaConCatalogo();
    $motor = app(MotorContabilizacion::class);
    $evento = fn (string $tipo, string $fecha, array $importes, int $credito) => $motor->contabilizar(new EventoContable(
        $this->empresa->id, $tipo, (string) Str::uuid7(), $fecha, $importes,
        terceros: ['principal' => new TerceroContable('credito', $credito, $credito === 1 ? '0191e8a0-0000-7000-8000-000000000001' : null), 'medio_pago' => new TerceroContable('cuenta_bancaria', 1)],
        cuentas: ['medio_pago' => '1.1.02'],
    ));

    $evento('desembolso.ejecutado', '2026-03-01', ['capital' => '10000.00'], 1);
    $evento('desembolso.ejecutado', '2026-03-05', ['capital' => '4000.00'], 2);
    $evento('pago.aplicado', '2026-03-10', ['capital' => '2500.00'], 1);
    $evento('interes.devengado', '2026-03-31', ['interes' => '300.00'], 1);
    $evento('pago.aplicado', '2026-04-02', ['capital' => '4000.00'], 2);

    $this->conciliacion = app(ConciliacionContable::class);
});

it('devuelve el saldo del auxiliar por id o por uuid y a una fecha', function () {
    expect((string) $this->conciliacion->saldoAuxiliar('1.2.01', 'credito', 1))->toBe('7500.00')
        ->and((string) $this->conciliacion->saldoAuxiliar('1.2.01', 'credito', null, '0191E8A0-0000-7000-8000-000000000001'))->toBe('7500.00')
        ->and((string) $this->conciliacion->saldoAuxiliar('1.2.01', 'credito', 2, hasta: E::fecha('2026-03-31')))->toBe('4000.00')
        ->and((string) $this->conciliacion->saldoAuxiliar('1.2.01', 'credito', 2))->toBe('0.00')
        ->and((string) $this->conciliacion->saldoAuxiliar('1.2.01', 'credito', 99))->toBe('0.00');
});

it('devuelve saldos por tercero y por cuenta acumulativa', function () {
    $saldos = $this->conciliacion->saldosPorTercero('1.2.01', 'credito', E::fecha('2026-03-31'));
    expect(array_map('strval', $saldos))->toBe([1 => '7500.00', 2 => '4000.00']);

    expect((string) $this->conciliacion->saldoCuenta('1.2', E::fecha('2026-03-31')))->toBe('11800.00')
        ->and((string) $this->conciliacion->saldoCuenta('1.1.02'))->toBe('-7500.00');
});

it('reporta diferencias contra el submayor operativo', function () {
    $diferencias = $this->conciliacion->diferencias('1.2.01', 'credito', [1 => '7500.00', 2 => '10.00', 3 => '5.00']);

    expect($diferencias)->toBe([
        ['tercero_id' => 2, 'contable' => '0.00', 'operativo' => '10.00', 'diferencia' => '-10.00'],
        ['tercero_id' => 3, 'contable' => '0.00', 'operativo' => '5.00', 'diferencia' => '-5.00'],
    ]);
});

it('excluye pólizas en borrador', function () {
    app(ServicioPolizas::class)->crearBorrador(new DatosPoliza(
        TipoPoliza::Diario, E::fecha('2026-03-20'), 'borrador'
    ), [
        E::partida('1.2.01', '999.00', '0', tercero: new TerceroContable('credito', 1)),
        E::partida('2.3.05', '0', '999.00'),
    ]);

    expect((string) $this->conciliacion->saldoAuxiliar('1.2.01', 'credito', 1))->toBe('7500.00');
});
