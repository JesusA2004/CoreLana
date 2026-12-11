<?php

use App\Dominios\Pagos\Datos\DatosPagoCaja;
use App\Dominios\Pagos\Modelos\AplicacionPago;
use App\Dominios\Pagos\Servicios\ServicioPagos;
use App\Dominios\Pagos\Servicios\ServicioReversosPago;
use App\Dominios\Reportes\Contratos\FuenteIngresosCobranzaLendus;
use App\Dominios\Reportes\Datos\ContextoReporte;
use App\Dominios\Reportes\Enums\TipoCorte;
use App\Dominios\Reportes\Lendus\LayoutsLendus;
use App\Dominios\Reportes\Servicios\ServicioCortes;
use Carbon\Carbon;
use Carbon\CarbonImmutable;

require_once __DIR__.'/Soporte/apoyo.php';

beforeEach(function () {
    $this->c = prepararPagos($this);
    $this->credito = creditoActivo($this->c, '2026-01-15');
    Carbon::setTestNow('2026-02-15 10:00:00');
    cajaAbiertaPagos($this->c);
});

function contextoLendus(array $c, array $parametros): ContextoReporte
{
    return new ContextoReporte($c['empresa']->id, $c['usuario']->id, $parametros, conexion: (string) config('database.default'), puedeVerPii: true);
}

it('corte de cobranza y exportación Lendus Ingresos Cobranza: filas por cuota, reverso negativo y pago extemporáneo al siguiente corte', function () {
    $pagos = app(ServicioPagos::class);
    $pago = $pagos->registrarPagoCaja(new DatosPagoCaja($this->credito->uuid, '1000.00', $this->c['usuario']))->pago;

    $corte = app(ServicioCortes::class)->cerrar(TipoCorte::Cobranza, CarbonImmutable::parse('2026-02-15'), $this->c['usuario']);
    expect($pago->fresh()->corte_id)->toBe($corte->id)
        ->and(AplicacionPago::query()->whereNull('corte_id')->count())->toBe(0);

    $filas = iterator_to_array(app(FuenteIngresosCobranzaLendus::class)->filas(contextoLendus($this->c, ['corte' => $corte->uuid])), false);
    // A mano: cuota 1 → interés 100.00 + capital 788.49 = 888.49; cuota 2 → 111.51 adelantado (1,000.00 − 888.49).
    expect($filas)->toHaveCount(2)
        ->and(array_keys($filas[0]))->toContain(...array_map(fn ($col) => $col->encabezado, LayoutsLendus::ingresos()))
        ->and([$filas[0]['Número cuota'], $filas[0]['Capital'], $filas[0]['Interés'], $filas[0]['Total'], $filas[0]['Transacción'], $filas[0]['Concepto']])
        ->toBe([1, '788.49', '100.00', '888.49', 'PAGO', 'PRINCIPAL'])
        ->and([$filas[1]['Número cuota'], $filas[1]['Pago adelantado'], $filas[1]['Capital'], $filas[1]['Total']])->toBe([2, '111.51', '0.00', '111.51'])
        ->and($filas[0]['ID movimiento'])->toBe($pago->uuid)
        ->and($filas[0]['Extemporáneo'])->toBe('NO');

    // Pago con fecha valor del corte cerrado, registrado después: extemporáneo y en el SIGUIENTE corte. Y un reverso.
    Carbon::setTestNow('2026-02-16 09:00:00');
    $tardio = $pagos->registrarPagoCaja(new DatosPagoCaja($this->credito->uuid, '50.00', $this->c['usuario'], fechaValor: '2026-02-15'))->pago->fresh();
    expect($tardio->extemporaneo)->toBeTrue()->and($tardio->corte_id)->toBeNull();
    $rev = app(ServicioReversosPago::class)->solicitar($pago->uuid, 'Cheque devuelto por el banco', $this->c['usuario']);
    app(ServicioReversosPago::class)->autorizar($rev->uuid, otroUsuarioPagos($this->c));

    $siguiente = app(ServicioCortes::class)->cerrar(TipoCorte::Cobranza, CarbonImmutable::parse('2026-02-16'), $this->c['usuario']);
    $filas2 = iterator_to_array(app(FuenteIngresosCobranzaLendus::class)->filas(contextoLendus($this->c, ['corte' => $siguiente->uuid])), false);
    $porTransaccion = collect($filas2)->groupBy('Transacción');
    expect($porTransaccion['REVERSO']->pluck('Total')->all())->toBe(['-888.49', '-111.51'])
        ->and($porTransaccion['PAGO']->pluck('Extemporáneo')->unique()->all())->toBe(['SI']);
    // El corte pasado sigue dando el mismo resultado.
    expect(iterator_to_array(app(FuenteIngresosCobranzaLendus::class)->filas(contextoLendus($this->c, ['corte' => $corte->uuid])), false))->toHaveCount(2);
});
