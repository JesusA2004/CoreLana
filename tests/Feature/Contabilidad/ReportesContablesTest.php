<?php

use App\Dominios\Contabilidad\Datos\DatosPoliza;
use App\Dominios\Contabilidad\Datos\TerceroContable;
use App\Dominios\Contabilidad\Enums\TipoPoliza;
use App\Dominios\Contabilidad\Servicios\ReportesContables;
use App\Dominios\Contabilidad\Servicios\ServicioPolizas;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Contabilidad\Soporte\EscenarioContable as E;

/*
| Escenario calculado a mano (resultados esperados independientes del código):
|
|  P1 2026-02-10  Bancos 10,000.00            / Capital social 10,000.00
|  P2 2026-03-05  Capital vigente 4,000.00    / Bancos 4,000.00
|  P3 2026-03-20  Caja 1,160.00               / Capital vigente 1,000.00 ; Intereses 160.00
|  P4 2026-03-31  Gastos admón. 300.00        / Bancos 300.00
|  P5 2026-04-02  Caja 50.00                  / Comisiones 50.00        (fuera del rango)
|  B  2026-03-15  borrador Caja 999.99 / Otros acreedores 999.99       (no cuenta)
|
| Balanza marzo 2026 (SI = saldo inicial, C = cargos, A = abonos, SF = saldo final):
|  1.1.01 Caja             SI 0        C 1,160  A 0      SF 1,160
|  1.1.02 Bancos           SI 10,000   C 0      A 4,300  SF 5,700
|  1.1    Disponibilidades SI 10,000   C 1,160  A 4,300  SF 6,860
|  1.2.01 Capital vigente  SI 0        C 4,000  A 1,000  SF 3,000
|  1      ACTIVO           SI 10,000   C 5,160  A 5,300  SF 9,860
|  3.1.01 Capital social   SI 10,000 (acreedora)                 SF 10,000
|  4.1.01 Intereses                             A 160    SF 160
|  5.3.01 Gastos admón.                C 300             SF 300
|  Totales: C 5,460 = A 5,460; SI deudor 10,000 = acreedor 10,000; SF deudor 10,160 = acreedor 10,160
*/

beforeEach(function () {
    $this->empresa = E::empresaConCatalogo();
    $servicio = app(ServicioPolizas::class);

    E::polizaManual('2026-02-10', [['1.1.02', '3.1.01', '10000.00']]);
    E::polizaManual('2026-03-05', [['1.2.01', '1.1.02', '4000.00']]);
    $p3 = $servicio->crearBorrador(new DatosPoliza(TipoPoliza::Ingreso, E::fecha('2026-03-20'), 'Cobro'), [
        E::partida('1.1.01', '1160.00', '0', tercero: new TerceroContable('caja', 1)),
        E::partida('1.2.01', '0', '1000.00', tercero: new TerceroContable('credito', 1)),
        E::partida('4.1.01', '0', '160.00'),
    ]);
    $servicio->contabilizar($p3);
    E::polizaManual('2026-03-31', [['5.3.01', '1.1.02', '300.00']], TipoPoliza::Egreso);
    E::polizaManual('2026-04-02', [['1.1.01', '4.2.01', '50.00']]);
    E::polizaManual('2026-03-15', [['1.1.01', '2.3.05', '999.99']], contabilizar: false);

    $this->reportes = app(ReportesContables::class);
});

function contFilaBalanza(array $balanza, string $codigo): array
{
    $fila = collect($balanza['cuentas'])->firstWhere('codigo', $codigo);
    expect($fila)->not->toBeNull();

    return [$fila['saldo_inicial'], $fila['cargos'], $fila['abonos'], $fila['saldo_final']];
}

it('calcula la balanza de comprobación con saldos iniciales y acumulación a cuentas padre', function () {
    $b = $this->reportes->balanza(E::fecha('2026-03-01'), E::fecha('2026-03-31'));

    expect(contFilaBalanza($b, '1.1.01'))->toBe(['0.00', '1160.00', '0.00', '1160.00'])
        ->and(contFilaBalanza($b, '1.1.02'))->toBe(['10000.00', '0.00', '4300.00', '5700.00'])
        ->and(contFilaBalanza($b, '1.1'))->toBe(['10000.00', '1160.00', '4300.00', '6860.00'])
        ->and(contFilaBalanza($b, '1.2.01'))->toBe(['0.00', '4000.00', '1000.00', '3000.00'])
        ->and(contFilaBalanza($b, '1.2'))->toBe(['0.00', '4000.00', '1000.00', '3000.00'])
        ->and(contFilaBalanza($b, '1'))->toBe(['10000.00', '5160.00', '5300.00', '9860.00'])
        ->and(contFilaBalanza($b, '3.1.01'))->toBe(['10000.00', '0.00', '0.00', '10000.00'])
        ->and(contFilaBalanza($b, '3'))->toBe(['10000.00', '0.00', '0.00', '10000.00'])
        ->and(contFilaBalanza($b, '4.1.01'))->toBe(['0.00', '0.00', '160.00', '160.00'])
        ->and(contFilaBalanza($b, '4.2.01'))->toBe(['0.00', '0.00', '0.00', '0.00'])
        ->and(contFilaBalanza($b, '5.3.01'))->toBe(['0.00', '300.00', '0.00', '300.00'])
        ->and(contFilaBalanza($b, '2.3.05'))->toBe(['0.00', '0.00', '0.00', '0.00'])
        ->and($b['totales'])->toBe([
            'cargos' => '5460.00', 'abonos' => '5460.00',
            'saldo_inicial_deudor' => '10000.00', 'saldo_inicial_acreedor' => '10000.00',
            'saldo_final_deudor' => '10160.00', 'saldo_final_acreedor' => '10160.00',
        ])
        ->and($b['cuadrada'])->toBeTrue();
});

it('puede omitir cuentas sin saldo ni movimiento', function () {
    $b = $this->reportes->balanza(E::fecha('2026-03-01'), E::fecha('2026-03-31'), soloConSaldoOMovimiento: true);

    expect(collect($b['cuentas'])->pluck('codigo')->all())
        ->toBe(['1', '1.1', '1.1.01', '1.1.02', '1.2', '1.2.01', '3', '3.1', '3.1.01', '4', '4.1', '4.1.01', '5', '5.3', '5.3.01']);
});

it('calcula el libro mayor con saldo corrido (cuenta de detalle y acumulativa)', function () {
    $bancos = $this->reportes->libroMayor('1.1.02', E::fecha('2026-03-01'), E::fecha('2026-03-31'));
    expect($bancos['saldo_inicial'])->toBe('10000.00')
        ->and(array_map(fn ($m) => [$m['fecha'], $m['cargo'], $m['abono'], $m['saldo']], $bancos['movimientos']))->toBe([
            ['2026-03-05', '0.00', '4000.00', '6000.00'],
            ['2026-03-31', '0.00', '300.00', '5700.00'],
        ])
        ->and($bancos['saldo_final'])->toBe('5700.00');

    $disponibilidades = $this->reportes->libroMayor('1.1', E::fecha('2026-03-01'), E::fecha('2026-03-31'));
    expect(array_column($disponibilidades['movimientos'], 'saldo'))->toBe(['6000.00', '7160.00', '6860.00'])
        ->and(array_column($disponibilidades['movimientos'], 'cuenta'))->toBe(['1.1.02', '1.1.01', '1.1.02']);

    // Cuenta acreedora: el saldo crece con abonos.
    $capital = $this->reportes->libroMayor('3.1.01', E::fecha('2026-01-01'), E::fecha('2026-12-31'));
    expect($capital['movimientos'][0]['saldo'])->toBe('10000.00');
});

it('genera el libro diario sin borradores', function () {
    $diario = $this->reportes->libroDiario(E::fecha('2026-03-01'), E::fecha('2026-03-31'));

    expect(array_column($diario, 'fecha'))->toBe(['2026-03-05', '2026-03-20', '2026-03-31'])
        ->and(array_sum(array_map(fn ($p) => count($p['partidas']), $diario)))->toBe(7)
        ->and($diario[1]['partidas'][0])->toMatchArray(['cuenta' => '1.1.01', 'cargo' => '1160.00', 'abono' => '0.00']);
});

it('genera estado de resultados y balance general cuadrado', function () {
    $er = $this->reportes->estadoResultados(E::fecha('2026-03-01'), E::fecha('2026-03-31'));
    expect($er['total_ingresos'])->toBe('160.00')
        ->and($er['total_gastos'])->toBe('300.00')
        ->and($er['resultado'])->toBe('-140.00');

    $bg = $this->reportes->balanceGeneral(E::fecha('2026-03-31'));
    expect($bg['activo'])->toBe('9860.00')
        ->and($bg['pasivo'])->toBe('0.00')
        ->and($bg['capital'])->toBe('10000.00')
        ->and($bg['resultado_no_traspasado'])->toBe('-140.00')
        ->and($bg['cuadra'])->toBeTrue();
});

it('admite conexión inyectable y agrega en una sola consulta (sin N+1)', function () {
    $reportes = app()->makeWith(ReportesContables::class, ['conexion' => config('database.default')]);

    DB::enableQueryLog();
    DB::flushQueryLog();
    $reportes->balanza(E::fecha('2026-03-01'), E::fecha('2026-03-31'));
    // 1 para el catálogo vigente + 1 consulta agregada.
    expect(count(DB::getQueryLog()))->toBe(2);
    DB::disableQueryLog();
});
