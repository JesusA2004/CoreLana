<?php

use App\Dominios\Fondeo\Datos\ContextoElegibilidad;
use App\Dominios\Fondeo\Datos\ResultadoElegibilidad;
use App\Dominios\Fondeo\Enums\EstadoFuenteFondeo;
use App\Dominios\Fondeo\Enums\TipoAsignacionCartera;
use App\Dominios\Fondeo\Excepciones\ErrorFondeo;
use App\Dominios\Fondeo\Modelos\AsignacionCarteraFondeo;
use App\Dominios\Fondeo\Modelos\FuenteFondeo;
use App\Dominios\Fondeo\Modelos\LineaFondeo;
use App\Dominios\Fondeo\Servicios\AsignadorFuenteFondeo;
use App\Dominios\Fondeo\Servicios\ServicioFuentesFondeo;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Fondeo\Soporte\EscenarioFondeo as E;

require_once __DIR__.'/../Creditos/Soporte/apoyo.php';

beforeEach(function () {
    $this->empresa = E::empresa();
    $this->asignador = app(AsignadorFuenteFondeo::class);
    $this->fuentes = app(ServicioFuentesFondeo::class);
    $this->productoA = ProductoCrediticio::factory()->create();
    $this->productoB = ProductoCrediticio::factory()->create();
    $this->sucursal1 = Sucursal::factory()->create();
    $this->sucursal2 = Sucursal::factory()->create();
});

function fuenteConLinea(array $datos, ?array $productos = null, ?array $sucursales = null): FuenteFondeo
{
    $fuente = app(ServicioFuentesFondeo::class)->crear($datos + ['nombre' => 'Fuente '.$datos['clave'], 'tipo' => 'linea_bancaria', 'tasa_pasiva_anual' => '0.11'], $productos, $sucursales);
    LineaFondeo::factory()->create(['fuente_fondeo_id' => $fuente->id, 'vigente_desde' => '2026-01-01', 'vigente_hasta' => '2026-12-31']);

    return $fuente;
}

function motivosDe(array $resultados, string $clave): array
{
    return collect($resultados)->first(fn (ResultadoElegibilidad $r) => $r->fuente->clave === $clave)->motivos;
}

it('aplica criterios de producto, sucursal, monto y plazo con motivos explícitos', function () {
    fuenteConLinea(['clave' => 'FIRA', 'monto_minimo_credito' => '1000.00', 'monto_maximo_credito' => '50000.00', 'plazo_maximo_dias' => 365], [$this->productoA->id], [$this->sucursal1->id]);
    $ctx = fn (int $p, int $s, string $m, int $plazo = 180) => new ContextoElegibilidad($p, $s, $m, $plazo, 'MXN', '2026-03-01');

    expect(motivosDe($this->asignador->evaluar($ctx($this->productoA->id, $this->sucursal1->id, '20000.00')), 'FIRA'))->toBe([])
        ->and(motivosDe($this->asignador->evaluar($ctx($this->productoB->id, $this->sucursal1->id, '20000.00')), 'FIRA'))->toBe(['producto'])
        ->and(motivosDe($this->asignador->evaluar($ctx($this->productoA->id, $this->sucursal2->id, '20000.00')), 'FIRA'))->toBe(['sucursal'])
        ->and(motivosDe($this->asignador->evaluar($ctx($this->productoA->id, $this->sucursal1->id, '50000.01')), 'FIRA'))->toBe(['monto_maximo'])
        ->and(motivosDe($this->asignador->evaluar($ctx($this->productoA->id, $this->sucursal1->id, '999.99')), 'FIRA'))->toBe(['monto_minimo'])
        ->and(motivosDe($this->asignador->evaluar($ctx($this->productoA->id, $this->sucursal1->id, '20000.00', 400)), 'FIRA'))->toBe(['plazo'])
        ->and(motivosDe($this->asignador->evaluar($ctx($this->productoB->id, $this->sucursal2->id, '60000.00')), 'FIRA'))->toBe(['producto', 'sucursal', 'monto_maximo']);
});

it('una fuente con pasivo sin línea vigente no es elegible; el capital propio no requiere línea; las suspendidas no aplican', function () {
    $sinLinea = $this->fuentes->crear(['clave' => 'BANCO', 'nombre' => 'Banco', 'tipo' => 'linea_bancaria', 'prioridad' => 10]);
    $propio = $this->fuentes->crear(['clave' => 'PROPIO', 'nombre' => 'Capital propio', 'tipo' => 'capital_propio', 'prioridad' => 900]);
    $suspendida = fuenteConLinea(['clave' => 'SUSP', 'prioridad' => 5]);
    $this->fuentes->cambiarEstado($suspendida, EstadoFuenteFondeo::Suspendida, 'Incumplimiento de covenant');
    $preferida = fuenteConLinea(['clave' => 'NAFIN', 'prioridad' => 1]);

    $ctx = new ContextoElegibilidad($this->productoA->id, $this->sucursal1->id, '10000.00', null, 'MXN', '2026-03-01');
    $todas = $this->asignador->evaluar($ctx);

    expect(motivosDe($todas, 'BANCO'))->toBe(['sin_linea_vigente'])
        ->and(motivosDe($todas, 'SUSP'))->toBe(['estado'])
        ->and(collect($this->asignador->fuentesElegibles($ctx))->map(fn ($r) => $r->fuente->clave)->all())->toBe(['NAFIN', 'PROPIO'])
        ->and(motivosDe($this->asignador->evaluar(new ContextoElegibilidad(null, null, '10000.00', null, 'USD', '2026-03-01')), 'NAFIN'))->toBe(['moneda']);
});

it('calcula exposición y concentración por fuente y bloquea asignaciones que rebasan el porcentaje de cartera', function () {
    // Créditos reales: asignaciones_cartera_fondeo.credito_id tiene FK compuesta a creditos.
    [$c101, $c102, $c103, $c104] = creditosRealesEn($this, $this->empresa, 4);
    $f1 = fuenteConLinea(['clave' => 'F1', 'porcentaje_cartera_elegible' => '0.5']);
    $f2 = $this->fuentes->crear(['clave' => 'F2', 'nombre' => 'Propio', 'tipo' => 'capital_propio']);
    $ctx = fn (string $m, ?int $s = null) => new ContextoElegibilidad($this->productoA->id, $s ?? $this->sucursal1->id, $m, null, 'MXN', '2026-03-01');

    $this->asignador->asignar($c101, $f2, $ctx('50000.00'));
    $this->asignador->asignar($c102, $f1, $ctx('30000.00'));
    $this->asignador->asignar($c103, $f1, $ctx('20000.00', $this->sucursal2->id));

    $c1 = $this->asignador->concentracionDe($f1);
    expect((string) $c1->exposicion)->toBe('50000.00')
        ->and($c1->creditos)->toBe(2)
        ->and((string) $c1->participacion)->toBe('0.500000')
        ->and($c1->excedeLimite)->toBeFalse()
        ->and($c1->porSucursal)->toBe([$this->sucursal1->uuid => '0.600000', $this->sucursal2->uuid => '0.400000'])
        ->and((string) $this->asignador->carteraAsignadaTotal())->toBe('100000.00');

    // (50 000 + 10 000) / (100 000 + 10 000) = 0.5454… > 0.50
    expect(fn () => $this->asignador->asignar($c104, $f1, $ctx('10000.00')))
        ->toThrow(fn (ErrorFondeo $e) => expect($e->codigo)->toBe('fondeo.credito_no_elegible')->and($e->detalles['motivos'])->toBe(['porcentaje_cartera']));

    // Un crédito solo puede tener una asignación activa; al liberarlo puede reasignarse.
    expect(fn () => $this->asignador->asignar($c102, $f2, $ctx('30000.00')))
        ->toThrow(fn (ErrorFondeo $e) => expect($e->codigo)->toBe('fondeo.credito_ya_asignado'));
    $asignacion = AsignacionCarteraFondeo::query()->where('credito_id', $c102)->first();
    $this->asignador->liberar($asignacion, 'Crédito liquidado', null, '2026-03-02');
    $this->asignador->asignar($c102, $f2, $ctx('30000.00'));

    expect($this->asignador->fuenteDeCredito($c102)?->clave)->toBe('F2')
        ->and((string) $this->asignador->concentracionDe($f1)->exposicion)->toBe('20000.00')
        ->and(DB::table('eventos_outbox')->where('tipo', 'fondeo.cartera_asignada')->count())->toBe(4)
        ->and(DB::table('eventos_outbox')->where('tipo', 'fondeo.cartera_liberada')->count())->toBe(1);
});

it('respeta el límite de exposición y mide la cobertura de aforo con cartera en garantía', function () {
    [$c201, $c301, $c302] = creditosRealesEn($this, $this->empresa, 3);
    $f = fuenteConLinea(['clave' => 'BANCA', 'limite_exposicion' => '100000.00', 'aforo' => '1.25']);
    $ctx = fn (string $m) => new ContextoElegibilidad(null, $this->sucursal1->id, $m, null, 'MXN', '2026-03-01');

    $this->asignador->asignar($c201, $f, $ctx('100000.00'));
    expect(motivosDe($this->asignador->evaluar($ctx('0.01')), 'BANCA'))->toBe(['limite_exposicion']);

    $linea = LineaFondeo::query()->where('fuente_fondeo_id', $f->id)->firstOrFail();
    E::disponer($linea, '120000.00');
    $this->asignador->asignar($c301, $f, $ctx('100000.00'), TipoAsignacionCartera::Garantia);
    $this->asignador->asignar($c302, $f, $ctx('50000.00'), TipoAsignacionCartera::Garantia);

    $c = $this->asignador->concentracionDe($f);
    // 150 000 en garantía / 120 000 de pasivo = 1.25 ⇒ cumple el aforo de 125 %.
    expect((string) $c->pasivoVigente)->toBe('120000.00')
        ->and((string) $c->carteraEnGarantia)->toBe('150000.00')
        ->and((string) $c->coberturaAforo)->toBe('1.250000')
        ->and($c->aforoCumplido)->toBeTrue()
        ->and((string) $c->exposicion)->toBe('100000.00');
});

it('no cierra una fuente con cartera asignada y valida las transiciones de estado', function () {
    [$c401] = creditosRealesEn($this, $this->empresa, 1);
    $f = fuenteConLinea(['clave' => 'CIERRE']);
    $this->asignador->asignar($c401, $f, new ContextoElegibilidad(null, null, '1000.00', null, 'MXN', '2026-03-01'));

    expect(fn () => $this->fuentes->cambiarEstado($f, EstadoFuenteFondeo::Cerrada, 'Fin de contrato'))
        ->toThrow(fn (ErrorFondeo $e) => expect($e->codigo)->toBe('fondeo.fuente_con_saldos'));

    $vacia = fuenteConLinea(['clave' => 'VACIA']);
    $this->fuentes->cambiarEstado($vacia, EstadoFuenteFondeo::Cerrada, 'Fin de contrato');
    expect(fn () => $this->fuentes->cambiarEstado($vacia, EstadoFuenteFondeo::Activa, 'Reabrir'))
        ->toThrow(fn (ErrorFondeo $e) => expect($e->codigo)->toBe('fondeo.transicion_invalida'));
});

it('rechaza en PostgreSQL asignar un crédito inexistente o de otra empresa (FK compuesta)', function () {
    $f = fuenteConLinea(['clave' => 'FK']);
    $ctx = new ContextoElegibilidad(null, null, '1000.00', null, 'MXN', '2026-03-01');

    expect(fn () => $this->asignador->asignar(999999999, $f, $ctx))->toThrow(QueryException::class);

    $otra = E::empresa();
    [$ajeno] = creditosRealesEn($this, $otra, 1);
    app(ContextoEmpresa::class)->establecer($this->empresa->id);
    expect(fn () => $this->asignador->asignar($ajeno, $f, $ctx))->toThrow(QueryException::class);
});
