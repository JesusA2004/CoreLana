<?php

use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Personas\Acciones\GestionarRoles;
use App\Dominios\Personas\Integraciones\People\ClientePeople;
use App\Dominios\Personas\Integraciones\People\ErrorPeople;
use App\Dominios\Personas\Integraciones\People\SincronizadorColaboradores;
use App\Dominios\Personas\Modelos\Colaborador;
use App\Dominios\Personas\Modelos\IntegracionPeople;
use App\Dominios\Personas\Modelos\Persona;
use GuzzleHttp\Psr7\Response as Psr7Response;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

require_once __DIR__.'/Soporte/ayudantes.php';

function empleadoPeople(array $extra = []): array
{
    return array_replace_recursive([
        'id' => 501, 'numero_empleado' => 'MRL-501', 'nombres' => 'María', 'apellidos' => 'García Soto',
        'estatus' => ['valor' => 'activo', 'etiqueta' => 'Activo'], 'activo' => true,
        'fecha_ingreso' => '2024-03-01', 'fecha_baja' => null,
        'puesto' => ['id' => 7, 'nombre' => 'Gestor de cobranza'], 'sucursal' => ['id' => 3, 'clave' => 'CEN', 'nombre' => 'Centro'],
        'identificacion' => ['curp' => 'GASM900101MDFRTR05', 'rfc' => null, 'nss' => null],
        'actualizado_en' => '2026-12-10T10:00:00-06:00',
    ], $extra);
}

function paginaPeople(array $data, ?string $cursor = null): array
{
    return ['contrato' => 'people-integracion/1', 'data' => $data,
        'meta' => ['siguiente_cursor' => $cursor, 'hay_mas' => $cursor !== null, 'por_pagina' => 200, 'server_time' => '2026-12-11T12:00:00-06:00']];
}

beforeEach(function () {
    $this->empresa = personasEnEmpresa();
    IntegracionPeople::create(['people_empresa_id' => 2]);
    config(['services.people.token' => 'ppl_int_prueba', 'services.people.base_url' => 'https://people.test/api/integracion/v1']);
    Http::preventStrayRequests();
    Sleep::fake();
    // Catálogos y movimientos vacíos por defecto (se registran primero: ganan sobre 'people.test/*').
    Http::fake([
        'people.test/api/integracion/v1/sucursales*' => Http::response(paginaPeople([])),
        'people.test/api/integracion/v1/puestos*' => Http::response(paginaPeople([])),
        'people.test/api/integracion/v1/departamentos*' => Http::response(paginaPeople([])),
        'people.test/api/integracion/v1/movimientos/*' => Http::response(['contrato' => 'people-integracion/1', 'data' => [], 'meta' => []]),
    ]);
    $this->sync = app(SincronizadorColaboradores::class);
});

it('da de alta colaboradores con token Bearer, paginando por cursor', function () {
    Http::fake([
        'people.test/api/integracion/v1/colaboradores*' => Http::sequence()
            ->push(paginaPeople([empleadoPeople()], 'c2'))
            ->push(paginaPeople([empleadoPeople(['id' => 502, 'numero_empleado' => 'MRL-502', 'nombres' => 'Luis', 'identificacion' => ['curp' => 'LULU800101HDFRRR01']])])),
    ]);

    $r = $this->sync->sincronizar($this->empresa->id);

    expect($r['altas'])->toBe(2)
        ->and(Colaborador::where('origen', 'people')->count())->toBe(2)
        ->and(Colaborador::where('people_id', 501)->first()->puesto->nombre)->toBe('Gestor de cobranza');
    Http::assertSent(fn (Request $req) => $req->hasHeader('Authorization', 'Bearer ppl_int_prueba')
        && str_contains($req->url(), 'empresa_id=2') && str_contains($req->url(), 'incluir=identificacion'));
    Http::assertSent(fn (Request $req) => str_contains($req->url(), 'cursor=c2'));
});

it('liga al colaborador con la persona existente por CURP (cliente que entra a trabajar) sin duplicarla', function () {
    $persona = registrarFisica(['nombres' => 'María', 'primer_apellido' => 'García', 'curp' => 'GASM900101MDFRTR05']);
    app(GestionarRoles::class)->altaCliente($persona);
    Http::fake(['people.test/api/integracion/v1/colaboradores*' => Http::response(paginaPeople([empleadoPeople()]))]);

    $this->sync->sincronizar($this->empresa->id);

    expect(Persona::count())->toBe(1)
        ->and(Colaborador::first()->persona_id)->toBe($persona->id);
});

it('aplica cambios, bajas (con evento outbox) y es incremental por server_time', function () {
    Http::fake(['people.test/api/integracion/v1/colaboradores*' => Http::sequence()
        ->push(paginaPeople([empleadoPeople()]))
        ->push(paginaPeople([empleadoPeople()]))
        ->push(paginaPeople([empleadoPeople(['puesto' => ['id' => 8, 'nombre' => 'Supervisor']])]))
        ->push(paginaPeople([empleadoPeople(['activo' => false, 'fecha_baja' => '2026-12-09', 'estatus' => ['valor' => 'inactivo', 'etiqueta' => 'Inactivo']])])),
    ]);

    expect($this->sync->sincronizar($this->empresa->id)['altas'])->toBe(1)
        ->and($this->sync->sincronizar($this->empresa->id)['sin_cambios'])->toBe(1)
        ->and($this->sync->sincronizar($this->empresa->id)['cambios'])->toBe(1)
        ->and(Colaborador::first()->puesto->nombre)->toBe('Supervisor')
        ->and($this->sync->sincronizar($this->empresa->id)['bajas'])->toBe(1);

    $c = Colaborador::first();
    expect($c->estado->value)->toBe('baja')
        ->and($c->fecha_baja->toDateString())->toBe('2026-12-09')
        ->and(DB::table('eventos_outbox')->where('tipo', 'personas.colaborador_dado_de_baja')->count())->toBe(1);
    Http::assertSent(fn (Request $req) => str_contains(urldecode($req->url()), 'actualizado_desde=2026-12-11'));
});

it('omite empleados que llegan ya dados de baja y no existen en CoreLana', function () {
    Http::fake(['people.test/api/integracion/v1/colaboradores*' => Http::response(paginaPeople([empleadoPeople(['activo' => false, 'fecha_baja' => '2025-01-01'])]))]);

    expect($this->sync->sincronizar($this->empresa->id)['omitidos'])->toBe(1)
        ->and(Persona::count())->toBe(0);
});

it('reintenta ante 503 y un error de un empleado no detiene el lote', function () {
    Http::fake(['people.test/api/integracion/v1/colaboradores*' => Http::sequence()
        ->push('caído', 503)
        ->push(paginaPeople([['sin_id' => true], empleadoPeople()]))]);

    $r = $this->sync->sincronizar($this->empresa->id);

    expect($r['errores'])->toBe(1)->and($r['altas'])->toBe(1);
});

it('el comando sincroniza por clave de empresa', function () {
    Http::fake(['people.test/api/integracion/v1/colaboradores*' => Http::response(paginaPeople([empleadoPeople()]))]);

    $this->artisan('corelana:people:sincronizar', ['empresa' => $this->empresa->clave])->assertSuccessful();

    expect(Colaborador::count())->toBe(1);
});

/** Quita los catálogos vacíos por defecto (Http::fake evalúa TODOS los stubs, gana el primero). */
function peopleSinStubs(): void
{
    Http::swap(new HttpFactory);
    Http::preventStrayRequests();
}

describe('conector People (catálogos, ETag, movimientos, 429, cursor)', function () {
    it('sincroniza catálogos con ETag/If-None-Match (304 = sin cambios) y mapea la sucursal de People a la de CoreLana', function () {
        peopleSinStubs();
        $sucursal = Sucursal::factory()->create();
        Http::fake([
            'people.test/api/integracion/v1/sucursales*' => Http::sequence()
                ->push(paginaPeople([['id' => 3, 'clave' => 'CEN', 'nombre' => 'Centro', 'nombre_normalizado' => 'CENTRO', 'empresa' => ['id' => 2], 'activo' => true, 'eliminado' => false]]), 200, ['ETag' => 'W/"suc-1"'])
                ->push('', 304),
            'people.test/api/integracion/v1/puestos*' => Http::response(paginaPeople([['id' => 7, 'nombre' => 'Gestor de cobranza', 'activo' => true]]), 200, ['ETag' => '"pue-1"']),
            'people.test/api/integracion/v1/departamentos*' => Http::response(paginaPeople([['id' => 4, 'nombre' => 'Cobranza', 'activo' => true, 'eliminado' => false]])),
            'people.test/api/integracion/v1/movimientos/*' => Http::response(['data' => [], 'meta' => []]),
            'people.test/api/integracion/v1/colaboradores*' => Http::sequence()->push(paginaPeople([]))->push(paginaPeople([empleadoPeople([
                'clave_noi' => 'NOI-501', 'tipo_contratacion' => ['valor' => 'planta', 'etiqueta' => 'Planta'],
                'empresa' => ['id' => 2, 'nombre' => 'Mr Lana'], 'departamento' => ['id' => 4, 'nombre' => 'Cobranza'],
            ])])),
        ]);

        $primera = $this->sync->sincronizar($this->empresa->id);
        expect($primera['catalogo_sucursales'])->toBe(1)->and($primera['catalogo_puestos'])->toBe(1)->and($primera['catalogo_departamentos'])->toBe(1)
            ->and(DB::table('sucursales_people')->where('people_id', 3)->value('nombre'))->toBe('Centro')
            ->and(DB::table('departamentos_people')->where('people_id', 4)->exists())->toBeTrue();

        // Mapeo configurable (API) y después la segunda corrida ya asigna la sucursal de CoreLana.
        actuarComoUsuarioPersonas($this, empresa: $this->empresa);
        $this->putJson('/api/v1/integraciones/people/sucursales/3', ['sucursal_uuid' => $sucursal->uuid])->assertOk();
        $this->putJson('/api/v1/integraciones/people/sucursales/99', ['sucursal_uuid' => $sucursal->uuid])->assertNotFound();
        $this->getJson('/api/v1/integraciones/people/sucursales')->assertOk()->assertJsonPath('data.0.sucursal.uuid', $sucursal->uuid);

        $segunda = $this->sync->sincronizar($this->empresa->id);
        expect($segunda['catalogo_sucursales'])->toBe('sin_cambios')->and($segunda['altas'])->toBe(1);
        Http::assertSent(fn (Request $r) => str_contains($r->url(), '/sucursales') && $r->header('If-None-Match') === ['W/"suc-1"']);

        $c = Colaborador::query()->where('people_id', 501)->firstOrFail();
        $laboral = DB::table('colaboradores_people')->where('colaborador_id', $c->id)->first();
        expect($c->sucursal_id)->toBe($sucursal->id)
            ->and($laboral->clave_noi)->toBe('NOI-501')->and($laboral->tipo_contratacion)->toBe('planta')
            ->and($laboral->departamento_nombre)->toBe('Cobranza')->and((int) $laboral->people_sucursal_id)->toBe(3)
            ->and((int) $laboral->people_empresa_id)->toBe(2);
    });

    it('guarda el server_time de la PRIMERA página y sigue el cursor con los mismos filtros', function () {
        Http::fake(['people.test/api/integracion/v1/colaboradores*' => Http::sequence()
            ->push(paginaPeople([empleadoPeople()], 'c2'))
            ->push(['data' => [], 'meta' => ['siguiente_cursor' => null, 'hay_mas' => false, 'server_time' => '2026-12-11T12:05:00-06:00']])]);

        $this->sync->sincronizar($this->empresa->id);

        expect(IntegracionPeople::query()->first()->ultimo_server_time->toIso8601String())->toBe('2026-12-11T18:00:00+00:00');
        $paginas = collect(Http::recorded())->map(fn ($par) => $par[0])->filter(fn (Request $r) => str_contains($r->url(), '/colaboradores'))->values();
        $sinCursor = fn (Request $r) => collect($r->data())->except('cursor')->all();
        expect($paginas)->toHaveCount(2)->and($sinCursor($paginas[1]))->toBe($sinCursor($paginas[0]))->and($paginas[1]->data()['cursor'])->toBe('c2');
    });

    it('un 422 a media paginación no avanza la marca y deja el error legible', function () {
        Http::fake(['people.test/api/integracion/v1/colaboradores*' => Http::sequence()
            ->push(paginaPeople([empleadoPeople()], 'c2'))
            ->push(['message' => 'Los datos no son válidos.', 'codigo' => 'parametros_invalidos', 'errors' => ['cursor' => ['El cursor no corresponde a esta consulta.']]], 422)]);

        expect(fn () => $this->sync->sincronizar($this->empresa->id))->toThrow(ErrorPeople::class, 'filtros cambiados a media paginación');

        $i = IntegracionPeople::query()->first();
        expect($i->ultimo_server_time)->toBeNull()->and($i->ultimo_error)->toContain('People rechazó los filtros')
            ->and($i->ultimo_error)->not->toContain('ppl_int_prueba');
    });

    it('respeta Retry-After en un 429 y reintenta', function () {
        Http::fake(['people.test/api/integracion/v1/colaboradores*' => Http::sequence()
            ->push(['message' => 'Demasiadas solicitudes.', 'codigo' => 'limite_excedido'], 429, ['Retry-After' => '7'])
            ->push(paginaPeople([empleadoPeople()]))]);

        expect($this->sync->sincronizar($this->empresa->id)['altas'])->toBe(1);
        Sleep::assertSequence([Sleep::for(7)->seconds()]);

        config(['services.people.espera_maxima_429' => 30]);
        expect(ClientePeople::esperaRetryAfter(new Response(new Psr7Response(429, ['Retry-After' => '3600']))))->toBe(30);
    });

    it('aplica bajas incrementales desde /movimientos/bajas con forma de salida y causal', function () {
        peopleSinStubs();
        Http::fake([
            'people.test/api/integracion/v1/sucursales*' => Http::response(paginaPeople([])),
            'people.test/api/integracion/v1/puestos*' => Http::response(paginaPeople([])),
            'people.test/api/integracion/v1/departamentos*' => Http::response(paginaPeople([])),
            'people.test/api/integracion/v1/movimientos/altas*' => Http::response(['data' => [], 'meta' => []]),
            'people.test/api/integracion/v1/movimientos/bajas*' => Http::sequence()->push(['data' => [], 'meta' => []])->push(['data' => [[
                'tipo' => 'baja', 'colaborador_id' => 501, 'numero_empleado' => 'MRL-501', 'fecha' => '2026-12-09', 'fecha_baja' => '2026-12-09',
                'forma_salida' => ['valor' => 'RV', 'etiqueta' => 'Renuncia voluntaria'], 'clasificacion' => ['valor' => 'voluntaria'], 'causal' => ['etiqueta' => 'Mejor oferta'],
            ]], 'meta' => []]),
            'people.test/api/integracion/v1/colaboradores/501*' => Http::response(['data' => empleadoPeople(['activo' => false, 'fecha_baja' => '2026-12-09', 'estatus' => ['valor' => 'inactivo', 'etiqueta' => 'Inactivo']])]),
            'people.test/api/integracion/v1/colaboradores?*' => Http::sequence()->push(paginaPeople([empleadoPeople()]))->push(paginaPeople([])),
        ]);

        $this->sync->sincronizar($this->empresa->id);
        $r = $this->sync->sincronizar($this->empresa->id);

        $c = Colaborador::query()->where('people_id', 501)->firstOrFail();
        expect($r['bajas'])->toBe(1)->and($r['movimientos_bajas'])->toBe(1)
            ->and($c->estado->value)->toBe('baja')->and($c->motivo_baja)->toBe('Baja en People: Renuncia voluntaria')
            ->and(DB::table('colaboradores_people')->where('colaborador_id', $c->id)->value('forma_salida'))->toBe('RV')
            ->and(DB::table('colaboradores_people')->where('colaborador_id', $c->id)->value('causal'))->toBe('Mejor oferta')
            ->and(IntegracionPeople::query()->first()->getAttribute('movimientos_hasta'))->not->toBeNull();
        Http::assertSent(fn (Request $q) => str_contains($q->url(), '/movimientos/bajas') && isset($q->data()['desde'], $q->data()['hasta']) && $q->data()['empresa_id'] === 2);
    });

    it('sin la habilidad catalogos:leer omite catálogos y sigue con colaboradores', function () {
        peopleSinStubs();
        $prohibido = Http::response(['message' => 'Este token no tiene la habilidad requerida.', 'codigo' => 'sin_permiso', 'habilidad_requerida' => 'catalogos:leer'], 403);
        Http::fake([
            'people.test/api/integracion/v1/sucursales*' => $prohibido,
            'people.test/api/integracion/v1/puestos*' => $prohibido,
            'people.test/api/integracion/v1/departamentos*' => $prohibido,
            'people.test/api/integracion/v1/colaboradores*' => Http::response(paginaPeople([empleadoPeople()])),
        ]);

        $r = $this->sync->sincronizar($this->empresa->id, completa: true);

        expect($r['catalogo_sucursales'])->toBe('sin_permiso')->and($r['altas'])->toBe(1);
    });
});
