<?php

use App\Dominios\Contabilidad\Modelos\Poliza;
use App\Dominios\Fondeo\Enums\EstadoCuotaPasivo;
use App\Dominios\Fondeo\Enums\EstadoDisposicion;
use App\Dominios\Fondeo\Enums\EstadoLineaFondeo;
use App\Dominios\Fondeo\Excepciones\ErrorFondeo;
use App\Dominios\Fondeo\Modelos\CuotaPasivoFondeo;
use App\Dominios\Fondeo\Modelos\DisposicionFondeo;
use App\Dominios\Fondeo\Modelos\PagoPasivo;
use App\Dominios\Fondeo\Servicios\ServicioDisposiciones;
use App\Dominios\Fondeo\Servicios\ServicioFuentesFondeo;
use Brick\Math\BigDecimal;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Fondeo\Soporte\EscenarioFondeo as E;

/*
 * Pasivo de fondeo: disposiciones, calendario (Motor), devengo, pagos y contabilidad.
 *
 * Caso calculado a mano (30E/360, capital constante, mensual):
 *   monto 120 000.00 · tasa 12 % anual · disposición 2026-01-15 · 3 cuotas (15-feb, 15-mar, 15-abr)
 *   tasa del periodo = 0.12 × 30 / 360 = 0.01
 *   capital por cuota = 120 000 / 3 = 40 000.00
 *   interés: 120 000 × 0.01 = 1 200.00 · 80 000 × 0.01 = 800.00 · 40 000 × 0.01 = 400.00  (Σ 2 400.00)
 */
beforeEach(function () {
    $this->empresa = E::empresa();
    $this->servicio = app(ServicioDisposiciones::class);
});

it('genera el calendario del pasivo exacto para el caso calculado a mano', function () {
    $linea = E::linea(['monto_autorizado' => '200000.00']);
    $d = E::disponer($linea, '120000.00');

    $cuotas = CuotaPasivoFondeo::query()->where('disposicion_fondeo_id', $d->id)->orderBy('numero')->get();
    $filas = $cuotas->map(fn ($c) => [
        $c->fecha_vencimiento->toDateString(), $c->dias, (string) $c->saldo_inicial, (string) $c->capital, (string) $c->interes, (string) $c->total, (string) $c->saldo_final,
    ])->all();

    expect($filas)->toBe([
        ['2026-02-15', 30, '120000.00', '40000.00', '1200.00', '41200.00', '80000.00'],
        ['2026-03-15', 30, '80000.00', '40000.00', '800.00', '40800.00', '40000.00'],
        ['2026-04-15', 30, '40000.00', '40000.00', '400.00', '40400.00', '0.00'],
    ])
        ->and($d->folio)->toBe('DF-000001')
        ->and((string) $d->saldo_capital)->toBe('120000.00')
        ->and((string) $linea->refresh()->monto_dispuesto)->toBe('120000.00')
        ->and((string) $linea->monto_disponible)->toBe('80000.00')
        ->and(DB::table('eventos_outbox')->where('tipo', 'fondeo.disposicion_registrada')->count())->toBe(1)
        ->and(DB::table('bitacoras_auditoria')->where('accion', 'fondeo.disposicion.registrar')->count())->toBe(1);
});

it('el disponible nunca queda negativo: una segunda disposición que lo excede se rechaza', function () {
    $linea = E::linea(['monto_autorizado' => '100000.00']);
    E::disponer($linea, '70000.00');

    expect(fn () => E::disponer($linea, '70000.00'))
        ->toThrow(fn (ErrorFondeo $e) => expect($e->codigo)->toBe('fondeo.disponible_insuficiente')->and($e->estado)->toBe(409));

    $linea->refresh();
    expect((string) $linea->monto_dispuesto)->toBe('70000.00')
        ->and((string) $linea->monto_disponible)->toBe('30000.00')
        ->and(DisposicionFondeo::query()->count())->toBe(1);

    // Exactamente el disponible sí se admite y lo deja en cero.
    E::disponer($linea, '30000.00');
    expect((string) $linea->refresh()->monto_disponible)->toBe('0.00');
});

it('PostgreSQL rechaza un dispuesto mayor al autorizado aunque se salte el servicio (CHECK)', function () {
    $linea = E::linea(['monto_autorizado' => '100000.00']);

    expect(fn () => DB::table('lineas_fondeo')->where('id', $linea->id)->update(['monto_dispuesto' => '100000.01']))
        ->toThrow(QueryException::class);
});

it('no dispone de líneas suspendidas, fuera de vigencia ni con fuente suspendida', function () {
    $linea = E::linea(['monto_autorizado' => '100000.00']);

    expect(fn () => E::disponer($linea, '1000.00', ['fecha_disposicion' => '2027-01-15']))
        ->toThrow(fn (ErrorFondeo $e) => expect($e->codigo)->toBe('fondeo.linea_no_vigente'));

    app(ServicioFuentesFondeo::class)->cambiarEstadoLinea($linea, EstadoLineaFondeo::Suspendida, 'Revisión de covenants');
    expect(fn () => E::disponer($linea, '1000.00'))
        ->toThrow(fn (ErrorFondeo $e) => expect($e->codigo)->toBe('fondeo.linea_no_activa'));

    expect(DisposicionFondeo::query()->count())->toBe(0);
});

it('devenga el interés del pasivo por días 30E/360 y no lo repite', function () {
    $d = E::disponer(E::linea(), '120000.00');

    $devengo = $this->servicio->devengar($d, '2026-02-15');

    // 120 000 × 0.12 × 30 / 360 = 1 200.00
    expect((string) $devengo->monto)->toBe('1200.00')
        ->and($devengo->dias)->toBe(30)
        ->and($devengo->fecha_desde->toDateString())->toBe('2026-01-16')
        ->and($this->servicio->devengar($d, '2026-02-15'))->toBeNull()
        ->and((string) $d->refresh()->interes_devengado)->toBe('1200.00');
});

it('el pago aplica primero el interés devengado, amortiza cuotas y la línea revolvente recupera disponible', function () {
    $linea = E::linea(['monto_autorizado' => '150000.00', 'revolvente' => true]);
    $d = E::disponer($linea, '120000.00');

    // Pago de la cuota 1 el 15-feb: se devengan 1 200.00 automáticamente antes de aplicar.
    $pago = $this->servicio->pagar($d, ['fecha_pago' => '2026-02-15', 'capital' => '40000.00', 'interes' => '1200.00', 'cuenta_contable_banco' => '1.1.02']);

    $d->refresh();
    $cuota1 = CuotaPasivoFondeo::query()->where('disposicion_fondeo_id', $d->id)->where('numero', 1)->first();
    expect((string) $pago->interes_devengado_aplicado)->toBe('1200.00')
        ->and((string) $pago->monto_total)->toBe('41200.00')
        ->and((string) $d->saldo_capital)->toBe('80000.00')
        ->and((string) $d->interesDevengadoPendiente())->toBe('0.00')
        ->and($cuota1->estado)->toBe(EstadoCuotaPasivo::Pagada)
        ->and((string) $linea->refresh()->monto_disponible)->toBe('70000.00');

    // Prepago total con interés no devengado (se reconoce directo a gasto).
    $this->servicio->pagar($d, ['fecha_pago' => '2026-02-15', 'capital' => '80000.00', 'interes' => '50.00']);
    $d->refresh();
    expect($d->estado)->toBe(EstadoDisposicion::Liquidada)
        ->and((string) $d->saldo_capital)->toBe('0.00')
        ->and((string) $linea->refresh()->monto_disponible)->toBe('150000.00');

    expect(fn () => $this->servicio->pagar($d, ['fecha_pago' => '2026-02-16', 'capital' => '1.00', 'interes' => '0.00']))
        ->toThrow(fn (ErrorFondeo $e) => expect($e->codigo)->toBe('fondeo.disposicion_liquidada'));
});

it('rechaza capital mayor al saldo y los pagos son inmutables', function () {
    $d = E::disponer(E::linea(), '1000.00');

    expect(fn () => $this->servicio->pagar($d, ['fecha_pago' => '2026-02-15', 'capital' => '1000.01', 'interes' => '0.00']))
        ->toThrow(fn (ErrorFondeo $e) => expect($e->codigo)->toBe('fondeo.capital_excede_saldo'));

    $pago = $this->servicio->pagar($d, ['fecha_pago' => '2026-02-15', 'capital' => '100.00', 'interes' => '10.00']);
    expect(fn () => DB::transaction(fn () => DB::table('pagos_pasivo')->where('id', $pago->id)->update(['capital' => '0'])))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('pagos_pasivo')->where('id', $pago->id)->delete()))->toThrow(QueryException::class)
        ->and(PagoPasivo::query()->count())->toBe(1);
});

it('contabiliza disposición, devengo y pago con pólizas cuadradas y el pasivo conciliado', function () {
    $d = E::disponer(E::linea(), '120000.00', ['comision' => '600.00']);
    $this->servicio->devengar($d, '2026-02-15');
    $this->servicio->pagar($d, ['fecha_pago' => '2026-02-15', 'capital' => '40000.00', 'interes' => '1250.00']);

    $polizas = Poliza::query()->whereIn('evento_tipo', ['fondeo.disposicion', 'fondeo.interes_pasivo_devengado', 'fondeo.pago_pasivo'])->with('partidas')->get();
    expect($polizas)->toHaveCount(3);
    foreach ($polizas as $p) {
        expect($p->estado->value)->toBe('contabilizada')
            ->and((string) $p->partidas->reduce(fn ($s, $x) => $s->plus($x->cargo), BigDecimal::zero()))
            ->toBe((string) $p->partidas->reduce(fn ($s, $x) => $s->plus($x->abono), BigDecimal::zero()));
    }

    // Pasivo 2.1.01 (acreedor ⇒ saldo negativo): +120 000 +1 200 devengado −40 000 −1 200 = 80 000.
    // Gasto 5.4.01: comisión 600 + devengo 1 200 + interés no devengado 50 = 1 850.
    // Bancos 1.1.02: +120 000 −600 −41 250 = 78 150.
    expect(E::saldoCuenta('2.1.01'))->toBe('-80000.00')
        ->and(E::saldoCuenta('5.4.01'))->toBe('1850.00')
        ->and(E::saldoCuenta('1.1.02'))->toBe('78150.00');

    // El auxiliar del pasivo es la fuente de fondeo.
    expect(DB::table('partidas_contables')->join('cuentas_contables', 'cuentas_contables.id', '=', 'partidas_contables.cuenta_id')
        ->where('cuentas_contables.codigo', '2.1.01')->distinct()->pluck('tercero_tipo')->all())->toBe(['fuente_fondeo']);
});

it('la disposición revierte completa si la contabilidad falla (sin reglas instaladas)', function () {
    DB::table('lineas_reglas_contabilizacion')->whereIn('regla_id', DB::table('reglas_contabilizacion')->where('evento', 'fondeo.disposicion')->pluck('id'))->delete();
    DB::table('reglas_contabilizacion')->where('evento', 'fondeo.disposicion')->delete();
    $linea = E::linea();

    expect(fn () => E::disponer($linea, '5000.00'))->toThrow(Throwable::class);

    expect(DisposicionFondeo::query()->count())->toBe(0)
        ->and((string) $linea->refresh()->monto_dispuesto)->toBe('0.00');
});
