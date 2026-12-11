<?php

use App\Dominios\Gastos\Datos\DatosPagoGasto;
use App\Dominios\Gastos\Enums\MedioPagoGasto;
use App\Dominios\Gastos\Servicios\ServicioGastos;
use App\Dominios\Reportes\Enums\TipoCorte;
use App\Dominios\Reportes\Modelos\Corte;
use App\Dominios\Reportes\Servicios\ServicioCortes;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Caja\Soporte\EscenarioCaja as C;
use Tests\Feature\Gastos\Soporte\EscenarioGastos as E;

/*
| Corte CONTABLE (ADR 0005) sobre gastos aplicados: al cerrar se asigna corte_id a los gastos pagados
| (pagado_en <= instante de cierre); un gasto pagado después va al siguiente corte y los no aplicados
| (borrador/autorizado) nunca reciben corte. El trigger gastos_validar solo permite corte_id NULL → valor.
*/

beforeEach(function () {
    $this->empresa = E::empresa();
    C::autorizador();
    $this->sucursal = E::sucursal();
    $caja = C::caja(['fondo_fijo' => '5000.00', 'limite_efectivo' => '10000.00'], $this->sucursal);
    $this->cajero = User::factory()->create();
    $this->solicitante = User::factory()->create();
    $this->gerente = User::factory()->create();
    C::abrir($caja, $this->cajero, '5000.00');
    $this->servicio = app(ServicioGastos::class);
    $this->autorizado = function (string $subtotal = '100.00') {
        $g = E::gasto($this->solicitante, $this->sucursal, $subtotal, '16.00', medio: MedioPagoGasto::EfectivoCaja);
        $this->servicio->solicitar($g, $this->solicitante);
        $this->servicio->autorizar($g, $this->gerente);

        return $g->fresh();
    };
    $this->t0 = CarbonImmutable::now();
});

afterEach(function () {
    CarbonImmutable::setTestNow();
    Carbon::setTestNow();
});

function cerrarContableEn(CarbonImmutable $instante, string $fecha): Corte
{
    CarbonImmutable::setTestNow($instante);
    Carbon::setTestNow($instante);

    return app(ServicioCortes::class)->cerrar(TipoCorte::Contable, CarbonImmutable::parse($fecha));
}

it('asigna corte solo a gastos aplicados antes del cierre; el pagado después va al siguiente corte', function () {
    $pagado = $this->servicio->pagar(($this->autorizado)(), $this->cajero, new DatosPagoGasto);
    $pendiente = ($this->autorizado)('200.00');
    $c1 = cerrarContableEn($this->t0->addMinute(), '2026-12-10');

    expect(DB::table('gastos')->where('id', $pagado->id)->value('corte_id'))->toBe($c1->id)
        ->and(DB::table('gastos')->where('id', $pendiente->id)->value('corte_id'))->toBeNull()
        ->and($c1->resumen['movimientos']['gastos.gastos'])->toBe(1);

    CarbonImmutable::setTestNow($this->t0->addMinutes(2));
    Carbon::setTestNow($this->t0->addMinutes(2));
    $tarde = $this->servicio->pagar($pendiente, $this->cajero, new DatosPagoGasto);
    $c2 = cerrarContableEn($this->t0->addMinutes(3), '2026-12-11');

    expect(DB::table('gastos')->where('id', $tarde->id)->value('corte_id'))->toBe($c2->id)
        ->and(DB::table('gastos')->where('id', $pagado->id)->value('corte_id'))->toBe($c1->id);
});

it('el corte del gasto no cambia ni se asigna junto con otro cambio, y los no aplicados no lo reciben', function () {
    $pagado = $this->servicio->pagar(($this->autorizado)(), $this->cajero, new DatosPagoGasto);
    $autorizado = ($this->autorizado)('50.00');
    $c1 = cerrarContableEn($this->t0->addMinute(), '2026-12-10');

    expect(C::errorBd(fn () => DB::update('UPDATE gastos SET corte_id = NULL WHERE id = ?', [$pagado->id])))->toContain('corte_id')
        ->and(C::errorBd(fn () => DB::update('UPDATE gastos SET corte_id = ? WHERE id = ?', [$c1->id, $autorizado->id])))->toContain('corte_id')
        ->and(C::errorBd(fn () => DB::update('UPDATE gastos SET total = 1, subtotal = 1, iva = 0, monto_empresa = 1 WHERE id = ?', [$pagado->id])))->toContain('gastos');

    $otro = $this->servicio->pagar(($this->autorizado)('70.00'), $this->cajero, new DatosPagoGasto);
    expect(C::errorBd(fn () => DB::update('UPDATE gastos SET corte_id = ?, observacion = ? WHERE id = ?', [$c1->id, 'x', $otro->id])))->toContain('corte_id')
        ->and(DB::table('gastos')->where('id', $pagado->id)->value('corte_id'))->toBe($c1->id);
});
