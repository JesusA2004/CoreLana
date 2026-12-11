<?php

use App\Dominios\Gastos\Datos\DatosGasto;
use App\Dominios\Gastos\Datos\DatosPagoGasto;
use App\Dominios\Gastos\Datos\DatosProrrateo;
use App\Dominios\Gastos\Enums\AlcanceAtribucionGasto as Alcance;
use App\Dominios\Gastos\Enums\MedioPagoGasto;
use App\Dominios\Gastos\Enums\TipoDestinoProrrateo as Destino;
use App\Dominios\Gastos\Excepciones\ErrorGasto;
use App\Dominios\Gastos\Modelos\ProrrateoGasto;
use App\Dominios\Gastos\Servicios\ConsultasGastos;
use App\Dominios\Gastos\Servicios\ServicioGastos;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Caja\Soporte\EscenarioCaja as C;
use Tests\Feature\Gastos\Soporte\EscenarioGastos as E;

/*
| Atribución de gastos para estadísticas («cuánto me cuesta este gestor»), prorrateo y consultas
| de costo. Escenario (2026-12, todos pagados por banco salvo #5), esperados calculados a mano:
|  #1 combustible  individual G1 (ruta R1)    500.00 + 80.00 = 580.00        → G1 directo 580; R1 directo 580; A
|  #2 combustible  individual G2               300.00 + 48.00, empleado 48.00 → empresa 300.00 → G2 directo 300; A
|  #3 papelería    prorrateo G1 60 % / G2 40 % de 1160.00 → G1 696.00, G2 464.00; sucursal A
|  #4 renta        prorrateo por monto A 2000.00 / B 1000.00 (A 66.666667 %, B 33.333333 %)
|  #5 viáticos     individual G1 200.00 SOLICITADO (no aplicado: no cuenta)
|  #6 mantenimiento prorrateo R1 50 % / R2 50 % de 400.00 → 200.00 c/u; R1 en A, R2 en B
|  #7 envío de utilidad a corporativo, alcance empresa, registrado en B: 5000.00 (no OPEX)
|  G1 = 580 + 696 = 1276.00; G2 = 300 + 464 = 764.00; R1 = 580 + 200 = 780.00; R2 = 200.00
|  A = 580 + 300 + 1160 + 2000 + 200 = 4240.00 (directo 880, prorrateo 3360)
|  B = 1000 + 200 + 5000 = 6200.00 (directo 5000, prorrateo 1200, alcance superior 5000, OPEX 1200)
*/

beforeEach(function () {
    $this->empresa = E::empresa();
    $this->autorizador = C::autorizador();
    $this->a = E::sucursal();
    $this->b = E::sucursal();
    $this->g1 = User::factory()->create(['name' => 'Gestor Uno']);
    $this->g2 = User::factory()->create(['name' => 'Gestor Dos']);
    asignarAmbito($this->g1, $this->empresa, $this->a);
    asignarAmbito($this->g2, $this->empresa, $this->a);
    $this->r1 = Ruta::factory()->enSucursal($this->a)->create(['clave' => 'R-UNO']);
    $this->r2 = Ruta::factory()->enSucursal($this->b)->create(['clave' => 'R-DOS']);
    $this->solicitante = User::factory()->create();
    $this->gerente = User::factory()->create();
    $this->cuenta = E::cuentaBancaria();
    $this->servicio = app(ServicioGastos::class);
    $this->desde = CarbonImmutable::parse('2026-12-01');
    $this->hasta = CarbonImmutable::parse('2026-12-31');

    $this->pagado = function ($sucursal, string $sub, string $iva, string $cat, array $extra, bool $pagar = true) {
        $g = E::gasto($this->solicitante, $sucursal, $sub, $iva, $cat, MedioPagoGasto::Transferencia, $extra + ['cuenta_bancaria' => $this->cuenta->id]);
        $this->servicio->solicitar($g, $this->solicitante);
        if (! $pagar) {
            return $g->fresh();
        }
        $this->servicio->autorizar($g, $this->gerente);

        return $this->servicio->pagar($g->fresh(), $this->gerente, new DatosPagoGasto(fechaPago: '2026-12-10'));
    };
});

function escenarioAtribucion(object $t): array
{
    return [
        ($t->pagado)($t->a, '500.00', '80.00', 'combustible', ['alcance' => Alcance::Individual, 'atribuido_usuario' => $t->g1->id, 'atribuido_ruta' => $t->r1->id]),
        ($t->pagado)($t->a, '300.00', '48.00', 'combustible', ['alcance' => Alcance::Individual, 'atribuido_usuario' => $t->g2->id, 'monto_empleado' => '48.00']),
        ($t->pagado)($t->a, '1000.00', '160.00', 'papeleria', ['prorrateo' => [new DatosProrrateo(Destino::Usuario, $t->g1->id, '60'), new DatosProrrateo(Destino::Usuario, $t->g2->id, '40')]]),
        ($t->pagado)($t->a, '3000.00', '0.00', 'renta_local', ['prorrateo' => [new DatosProrrateo(Destino::Sucursal, $t->a->id, monto: '2000.00'), new DatosProrrateo(Destino::Sucursal, $t->b->id, monto: '1000.00')]]),
        ($t->pagado)($t->a, '200.00', '0.00', 'viaticos', ['alcance' => Alcance::Individual, 'atribuido_usuario' => $t->g1->id], false),
        ($t->pagado)($t->a, '400.00', '0.00', 'mantenimiento', ['alcance' => Alcance::Ruta, 'prorrateo' => [new DatosProrrateo(Destino::Ruta, $t->r1->id, '50'), new DatosProrrateo(Destino::Ruta, $t->r2->id, '50')]]),
        ($t->pagado)($t->b, '5000.00', '0.00', 'envio_utilidad_corporativo', ['alcance' => null]),
    ];
}

it('exige colaborador en alcance individual (servicio y CHECK) y usa el alcance por omisión de la categoría', function () {
    // combustible → individual por omisión: sin colaborador se rechaza.
    expect(fn () => E::gasto($this->solicitante, $this->a, '100.00', categoria: 'combustible', extra: ['alcance' => null]))
        ->toThrow(ErrorGasto::class, 'colaborador');
    expect(fn () => E::gasto($this->solicitante, $this->a, '100.00', extra: ['alcance' => Alcance::Ruta]))->toThrow(ErrorGasto::class, 'ruta');
    // Colaborador ajeno a la empresa.
    expect(fn () => E::gasto($this->solicitante, $this->a, '100.00', extra: ['alcance' => Alcance::Individual, 'atribuido_usuario' => User::factory()->create()->id]))
        ->toThrow(ErrorGasto::class, 'no pertenece');

    $g = E::gasto($this->solicitante, $this->a, '100.00', extra: ['alcance' => null, 'atribuido_usuario' => $this->g1->id]);
    expect($g->alcance_atribucion)->toBe(Alcance::Individual)->and($g->atribuido_usuario_id)->toBe($this->g1->id);
    $renta = E::gasto($this->solicitante, $this->a, '100.00', categoria: 'renta_local', extra: ['alcance' => null]);
    expect($renta->alcance_atribucion)->toBe(Alcance::Sucursal);

    expect(E::errorBd(fn () => DB::update('UPDATE gastos SET atribuido_usuario_id = NULL WHERE id = ?', [$g->id])))->toContain('gastos_atribucion_chk');
});

it('calcula el prorrateo por porcentaje o por monto con residuo en el último renglón', function () {
    // 100.00 entre 3 colaboradores/rutas: 33.33 / 33.33 / 33.34.
    $g = E::gasto($this->solicitante, $this->a, '100.00', categoria: 'papeleria', extra: ['prorrateo' => [
        new DatosProrrateo(Destino::Usuario, $this->g1->id, '33.333333'),
        new DatosProrrateo(Destino::Usuario, $this->g2->id, '33.333333'),
        new DatosProrrateo(Destino::Ruta, $this->r1->id, '33.333334'),
    ]]);
    expect($g->prorrateado)->toBeTrue()
        ->and(ProrrateoGasto::query()->where('gasto_id', $g->id)->orderBy('id')->pluck('monto')->map(fn ($m) => (string) $m)->all())->toBe(['33.33', '33.33', '33.34']);

    // Por monto: 70.00 / 30.00 de 100.00 → 70 % / 30 %.
    $h = E::gasto($this->solicitante, $this->a, '100.00', categoria: 'papeleria', extra: ['prorrateo' => [
        new DatosProrrateo(Destino::Sucursal, $this->a->id, monto: '70.00'),
        new DatosProrrateo(Destino::Sucursal, $this->b->id, monto: '30.00'),
    ]]);
    expect(ProrrateoGasto::query()->where('gasto_id', $h->id)->orderBy('id')->pluck('porcentaje')->map(fn ($m) => (string) $m)->all())->toBe(['70.000000', '30.000000']);
});

it('obliga a que el prorrateo sume 100 % y monto_empresa (servicio y trigger diferido)', function () {
    expect(fn () => E::gasto($this->solicitante, $this->a, '100.00', categoria: 'papeleria', extra: ['prorrateo' => [
        new DatosProrrateo(Destino::Usuario, $this->g1->id, '60'), new DatosProrrateo(Destino::Usuario, $this->g2->id, '30'),
    ]]))->toThrow(ErrorGasto::class, 'deben sumar 100');
    expect(fn () => E::gasto($this->solicitante, $this->a, '100.00', categoria: 'papeleria', extra: ['prorrateo' => [
        new DatosProrrateo(Destino::Usuario, $this->g1->id, monto: '60.00'), new DatosProrrateo(Destino::Usuario, $this->g2->id, monto: '30.00'),
    ]]))->toThrow(ErrorGasto::class, 'deben sumar la parte de la empresa');
    expect(fn () => E::gasto($this->solicitante, $this->a, '100.00', categoria: 'papeleria', extra: ['atribuido_usuario' => $this->g1->id, 'alcance' => Alcance::Individual, 'prorrateo' => [
        new DatosProrrateo(Destino::Usuario, $this->g1->id, '100'),
    ]]))->toThrow(ErrorGasto::class, 'prorrateado');

    // Garantía final en PostgreSQL: un renglón directo que rompe la suma falla al verificar las restricciones.
    $g = E::gasto($this->solicitante, $this->a, '100.00', categoria: 'papeleria', extra: ['prorrateo' => [
        new DatosProrrateo(Destino::Usuario, $this->g1->id, '50'), new DatosProrrateo(Destino::Usuario, $this->g2->id, '50'),
    ]]);
    expect(E::errorBd(function () use ($g) {
        DB::update('UPDATE prorrateos_gasto SET monto = 10, porcentaje = 10 WHERE gasto_id = ? AND usuario_id = ?', [$g->id, $this->g2->id]);
        DB::statement('SET CONSTRAINTS prorrateos_gasto_suma IMMEDIATE');
    }))->toContain('no suma 100');

    // Fuera de borrador el prorrateo es inmutable.
    $this->servicio->solicitar($g, $this->solicitante);
    expect(E::errorBd(fn () => DB::delete('DELETE FROM prorrateos_gasto WHERE gasto_id = ?', [$g->id])))->toContain('borrador');
});

it('al editar el borrador reemplaza el prorrateo', function () {
    $g = E::gasto($this->solicitante, $this->a, '100.00', categoria: 'papeleria', extra: ['prorrateo' => [
        new DatosProrrateo(Destino::Usuario, $this->g1->id, '50'), new DatosProrrateo(Destino::Usuario, $this->g2->id, '50'),
    ]]);
    $this->servicio->actualizar($g, new DatosGasto(
        $this->a->id, E::categoria('papeleria')->id, 'Toner', '200.00', '0', '2026-12-10', MedioPagoGasto::Transferencia,
        cuentaBancariaId: $this->cuenta->id, alcance: Alcance::Individual, atribuidoUsuarioId: $this->g2->id,
    ), $this->solicitante);

    $g->refresh();
    expect($g->prorrateado)->toBeFalse()->and($g->atribuido_usuario_id)->toBe($this->g2->id)
        ->and(ProrrateoGasto::query()->where('gasto_id', $g->id)->count())->toBe(0);
});

it('calcula el costo por colaborador: directo + parte prorrateada', function () {
    escenarioAtribucion($this);
    $filas = iterator_to_array(app(ConsultasGastos::class)->costoPorColaborador($this->desde, $this->hasta), false);

    expect(collect($filas)->keyBy('usuario_nombre')->map(fn ($f) => [$f['gastos'], $f['directo'], $f['prorrateado'], $f['total']])->sortKeys()->all())->toBe([
        'Gestor Dos' => [2, '300.00', '464.00', '764.00'],
        'Gestor Uno' => [2, '580.00', '696.00', '1276.00'],
    ]);

    // Por categoría para G1: combustible 580.00 (directo), papelería 696.00 (prorrateo).
    $g1 = iterator_to_array(app(ConsultasGastos::class)->costoPorColaborador($this->desde, $this->hasta, ['usuarios' => [$this->g1->id], 'agrupar' => ['categoria']]), false);
    expect(collect($g1)->pluck('total', 'c_clave')->all())->toBe(['combustible' => '580.00', 'papeleria' => '696.00']);
});

it('calcula el costo por ruta y por sucursal atribuida', function () {
    escenarioAtribucion($this);
    $c = app(ConsultasGastos::class);

    $rutas = collect(iterator_to_array($c->costoPorRuta($this->desde, $this->hasta), false))->keyBy('ruta_clave');
    expect([$rutas['R-UNO']['directo'], $rutas['R-UNO']['prorrateado'], $rutas['R-UNO']['total']])->toBe(['580.00', '200.00', '780.00'])
        ->and($rutas['R-DOS']['total'])->toBe('200.00');

    $suc = collect(iterator_to_array($c->costoPorSucursal($this->desde, $this->hasta), false))->keyBy('sucursal_id');
    $a = $suc[$this->a->id];
    $b = $suc[$this->b->id];
    expect([$a['directo'], $a['prorrateado'], $a['total'], $a['alcance_superior']])->toBe(['880.00', '3360.00', '4240.00', '0.00'])
        ->and([$b['directo'], $b['prorrateado'], $b['total'], $b['alcance_superior'], $b['opex']])->toBe(['5000.00', '1200.00', '6200.00', '5000.00', '1200.00']);
});

it('entrega el detalle de gastos con atribución, prorrateo, autorizaciones y referencias', function () {
    [$g1, , $g3] = escenarioAtribucion($this);
    $filas = collect(iterator_to_array(app(ConsultasGastos::class)->gastosDetallados($this->desde, $this->hasta), false))->keyBy('folio');

    expect($filas)->toHaveCount(7);
    $f1 = $filas[$g1->folio];
    expect($f1['alcance_atribucion'])->toBe('individual')
        ->and($f1['atribuido_colaborador'])->toBe('Gestor Uno')
        ->and($f1['atribuido_ruta_clave'])->toBe('R-UNO')
        ->and($f1['cuenta_bancaria'])->toEndWith('****'.$this->cuenta->numero_cuenta_ultimos4)
        ->and($f1['autorizaciones'])->toContain('N1, aprobado')
        ->and($f1['poliza_pago'])->not->toBeNull()
        ->and($f1['tipo_kpi'])->toBe('opex')
        ->and($f1['caja_codigo'])->toBeNull();
    expect($filas[$g3->folio]['prorrateo'])->toContain('usuario:Gestor Uno 60.000000% = 696.00');
});

it('aísla por empresa las consultas de costo', function () {
    escenarioAtribucion($this);
    E::empresa();

    expect(iterator_to_array(app(ConsultasGastos::class)->costoPorColaborador($this->desde, $this->hasta), false))->toBe([])
        ->and(iterator_to_array(app(ConsultasGastos::class)->gastosDetallados($this->desde, $this->hasta), false))->toBe([]);
});
