<?php

use App\Dominios\Organizacion\Acciones\GuardarGeocerca;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Modelos\Geocerca;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Organizacion\Servicios\ServicioGeocercas;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;

/*
 * Valores esperados calculados a mano (no con PostGIS):
 *  1° de latitud a ~19.4° N ≈ 110 590 m (arco meridiano, WGS84).
 *  Δlat 0.00045° ≈ 49.8 m;  Δlat 0.00135° ≈ 149.3 m  → a 49.3 m fuera de un círculo de 100 m.
 */
const LAT = 19.4326;
const LNG = -99.1332;

beforeEach(function () {
    $this->empresa = Empresa::factory()->create();
    app(ContextoEmpresa::class)->establecer($this->empresa->id);
    $this->geo = app(ServicioGeocercas::class);

    $this->circulo = app(GuardarGeocerca::class)->ejecutar(null, [
        'nombre' => 'Mercado', 'tipo' => 'circulo', 'latitud' => LAT, 'longitud' => LNG, 'radio_metros' => 100,
    ]);

    // Cuadrado de ~0.002° (≈ 221 m × 210 m) con esquina inferior izquierda en (19.43, -99.14).
    $this->poligono = app(GuardarGeocerca::class)->ejecutar(null, [
        'nombre' => 'Colonia', 'tipo' => 'poligono',
        'geometria' => ['type' => 'Polygon', 'coordinates' => [[[-99.14, 19.43], [-99.138, 19.43], [-99.138, 19.432], [-99.14, 19.432], [-99.14, 19.43]]]],
    ]);
});

it('guarda el círculo como multipolígono geography SRID 4326 conservando centro y radio', function () {
    $fila = DB::selectOne('SELECT GeometryType(geometria::geometry) t, ST_SRID(geometria::geometry) srid, ST_Area(geometria) area,
        ST_Y(centro::geometry) lat FROM geocercas WHERE id = ?', [$this->circulo->id]);

    // Área esperada π·100² = 31 415.9 m². ST_Buffer sobre geography se calcula en una proyección
    // local y el área se mide sobre el elipsoide: se acepta ±0.2 %.
    expect($fila->t)->toBe('MULTIPOLYGON')
        ->and($fila->srid)->toBe(4326)
        ->and((float) $fila->area)->toBeGreaterThan(31_353.0)->toBeLessThan(31_479.0)
        ->and((float) $fila->lat)->toBe(LAT)
        ->and($this->circulo->radio_metros)->toBe('100.00');
});

it('punto dentro / fuera de un círculo', function () {
    expect($this->geo->puntoDentro($this->circulo, LAT, LNG))->toBeTrue()
        ->and($this->geo->puntoDentro($this->circulo, LAT + 0.00045, LNG))->toBeTrue()
        ->and($this->geo->puntoDentro($this->circulo, LAT + 0.00135, LNG))->toBeFalse();
});

it('aplica la tolerancia por precisión GPS', function () {
    $fuera = LAT + 0.00135; // ≈ 49.3 m fuera del borde

    expect($this->geo->distanciaMetros($this->circulo, $fuera, LNG))->toBeGreaterThan(48.0)->toBeLessThan(51.0)
        ->and($this->geo->puntoDentro($this->circulo, $fuera, LNG, 40))->toBeFalse()
        ->and($this->geo->puntoDentro($this->circulo, $fuera, LNG, 60))->toBeTrue();

    // La tolerancia se acota a 500 m: un punto a ~1.1 km no "entra" con precisión 5 km.
    expect($this->geo->puntoDentro($this->circulo, LAT + 0.0109, LNG, 5000))->toBeFalse();
});

it('punto dentro / fuera / en el borde de un polígono', function () {
    expect($this->geo->puntoDentro($this->poligono, 19.431, -99.139))->toBeTrue()
        ->and($this->geo->puntoDentro($this->poligono, 19.433, -99.139))->toBeFalse()
        // Borde sobre un meridiano (geodésica exacta): ST_Covers lo incluye. Ojo: en geography los lados
        // "horizontales" son geodésicas (se curvan hacia el polo), no paralelos de latitud constante.
        ->and($this->geo->puntoDentro($this->poligono, 19.431, -99.14))->toBeTrue()
        ->and($this->geo->distanciaMetros($this->poligono, 19.431, -99.139))->toBe(0.0);
});

it('lista geocercas cercanas ordenadas por distancia y solo de la empresa', function () {
    $otra = Empresa::factory()->create();
    app(ContextoEmpresa::class)->ejecutarEn($otra->id, fn () => app(GuardarGeocerca::class)->ejecutar(null, [
        'nombre' => 'Ajena', 'tipo' => 'circulo', 'latitud' => LAT, 'longitud' => LNG, 'radio_metros' => 100,
    ]));

    $cercanas = $this->geo->cercanos(LAT, LNG, 1000);

    expect($cercanas->pluck('nombre')->all())->toBe(['Mercado', 'Colonia'])
        ->and($this->geo->cercanos(LAT + 0.1, LNG, 1000))->toHaveCount(0);
});

it('rechaza polígonos inválidos y círculos sin radio', function () {
    expect(fn () => app(GuardarGeocerca::class)->ejecutar(null, ['nombre' => 'Moño', 'tipo' => 'poligono',
        'geometria' => ['type' => 'Polygon', 'coordinates' => [[[0, 0], [1, 1], [1, 0], [0, 1], [0, 0]]]]]))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn () => app(GuardarGeocerca::class)->ejecutar(null, ['nombre' => 'X', 'tipo' => 'circulo', 'latitud' => LAT, 'longitud' => LNG]))
        ->toThrow(InvalidArgumentException::class);
});

it('API: crea geocerca vinculada a sucursal, la evalúa y respeta ámbito', function () {
    sincronizarPermisos();
    $s1 = Sucursal::factory()->create();
    $s2 = Sucursal::factory()->create();
    $admin = usuarioConPermisos($this->empresa, ['organizacion.geocerca.crear', 'organizacion.geocerca.ver']);

    $r = $this->withHeaders(encabezadosApi($admin, $this->empresa))->postJson('/api/v1/organizacion/geocercas', [
        'nombre' => 'Cobertura S1', 'tipo' => 'circulo', 'latitud' => LAT, 'longitud' => LNG, 'radio_metros' => 100,
        'vinculo' => ['tipo' => 'sucursal', 'uuid' => $s1->uuid],
    ])->assertCreated()->assertJsonPath('data.vinculo.uuid', $s1->uuid)->assertJsonPath('data.geometria.type', 'MultiPolygon');
    $uuid = $r->json('data.uuid');

    $this->postJson("/api/v1/organizacion/geocercas/{$uuid}/evaluar", ['latitud' => LAT + 0.00135, 'longitud' => LNG, 'precision_metros' => 60])
        ->assertOk()->assertJsonPath('data.dentro', true);
    $this->postJson("/api/v1/organizacion/geocercas/{$uuid}/evaluar", ['latitud' => LAT + 0.00135, 'longitud' => LNG])
        ->assertOk()->assertJsonPath('data.dentro', false);

    $ajeno = usuarioConPermisos($this->empresa, ['organizacion.geocerca.ver'], $s2);
    olvidarAutenticacion();
    $this->withHeaders(encabezadosApi($ajeno, $this->empresa))->getJson("/api/v1/organizacion/geocercas/{$uuid}")->assertForbidden();
    $lista = $this->getJson('/api/v1/organizacion/geocercas')->assertOk()->json('data.*.uuid');
    expect($lista)->not->toContain($uuid)->toContain($this->circulo->uuid);

    $this->postJson('/api/v1/organizacion/geocercas', ['nombre' => 'Inválida', 'tipo' => 'poligono',
        'geometria' => ['type' => 'Polygon', 'coordinates' => [[[0, 0], [1, 1], [1, 0], [0, 1], [0, 0]]]]])->assertForbidden();

    olvidarAutenticacion();
    $this->withHeaders(encabezadosApi($admin, $this->empresa))->postJson('/api/v1/organizacion/geocercas', ['nombre' => 'Inválida', 'tipo' => 'poligono',
        'geometria' => ['type' => 'Polygon', 'coordinates' => [[[0, 0], [1, 1], [1, 0], [0, 1], [0, 0]]]]])->assertStatus(422);

    expect(Geocerca::query()->count())->toBe(3);
});
