<?php

use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Reportes\Enums\TipoCorte;
use App\Dominios\Reportes\Modelos\Corte;
use App\Dominios\Reportes\Servicios\ServicioCortes;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Caja\Soporte\EscenarioCaja as E;

/*
| Corte de CAJA (ADR 0005) sobre movimientos_caja: al cerrar se asigna corte_id a lo registrado hasta el
| instante de cierre; lo registrado después va al siguiente corte. La tabla sigue siendo inmutable salvo
| esa asignación única (trigger corelana_prohibir_modificacion_salvo_corte).
*/

beforeEach(function () {
    $this->empresa = E::empresa();
    E::autorizador();
    $this->cajero = User::factory()->create();
    $this->sesion = E::abrir(E::caja(['fondo_fijo' => '1000.00', 'limite_efectivo' => '5000.00']), $this->cajero, '1000.00');
    $this->t0 = CarbonImmutable::now();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
    Carbon::setTestNow();
});

function cerrarCajaEn(CarbonImmutable $instante, string $fecha): Corte
{
    CarbonImmutable::setTestNow($instante);
    Carbon::setTestNow($instante);

    return app(ServicioCortes::class)->cerrar(TipoCorte::Caja, CarbonImmutable::parse($fecha));
}

it('asigna corte a los movimientos previos al cierre y los posteriores van al siguiente corte', function () {
    $m1 = E::movimiento($this->sesion, $this->cajero, TipoMovimientoCaja::IngresoPago, '250.00');
    $c1 = cerrarCajaEn($this->t0->addMinute(), '2026-12-10');

    CarbonImmutable::setTestNow($this->t0->addMinutes(2));
    Carbon::setTestNow($this->t0->addMinutes(2));
    $m2 = E::movimiento($this->sesion, $this->cajero, TipoMovimientoCaja::IngresoPago, '80.00');
    expect(DB::table('movimientos_caja')->where('id', $m2->id)->value('corte_id'))->toBeNull();

    $c2 = cerrarCajaEn($this->t0->addMinutes(3), '2026-12-11');

    $previos = DB::table('movimientos_caja')->where('sesion_id', $this->sesion->id)->where('id', '<>', $m2->id);
    expect(DB::table('movimientos_caja')->where('id', $m1->id)->value('corte_id'))->toBe($c1->id)
        ->and((clone $previos)->where('corte_id', '<>', $c1->id)->count())->toBe(0) // la apertura (fondo) también entra al corte 1
        ->and(DB::table('movimientos_caja')->where('id', $m2->id)->value('corte_id'))->toBe($c2->id)
        ->and($c2->resumen['movimientos']['caja.movimientos_caja'])->toBe(1);
});

it('cualquier otro cambio de un movimiento de caja sigue prohibido, incluido reasignar el corte', function () {
    $m = E::movimiento($this->sesion, $this->cajero, TipoMovimientoCaja::IngresoPago, '250.00');
    $c1 = cerrarCajaEn($this->t0->addMinute(), '2026-12-10');

    expect(E::errorBd(fn () => DB::update('UPDATE movimientos_caja SET monto = 1 WHERE id = ?', [$m->id])))->toContain('inmutable')
        ->and(E::errorBd(fn () => DB::update('UPDATE movimientos_caja SET corte_id = NULL WHERE id = ?', [$m->id])))->toContain('inmutable')
        ->and(E::errorBd(fn () => DB::update('UPDATE movimientos_caja SET corte_id = corte_id WHERE id = ?', [$m->id])))->toContain('inmutable')
        ->and(E::errorBd(fn () => DB::delete('DELETE FROM movimientos_caja WHERE id = ?', [$m->id])))->toContain('inmutable');

    $m2 = E::movimiento($this->sesion, $this->cajero, TipoMovimientoCaja::IngresoPago, '10.00');
    // Asignar corte junto con otro cambio también falla.
    expect(E::errorBd(fn () => DB::update('UPDATE movimientos_caja SET corte_id = ?, concepto = ? WHERE id = ?', [$c1->id, 'x', $m2->id])))->toContain('inmutable')
        ->and(DB::table('movimientos_caja')->where('id', $m->id)->value('corte_id'))->toBe($c1->id);
});
