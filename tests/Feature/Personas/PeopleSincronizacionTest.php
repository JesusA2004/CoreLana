<?php

use App\Dominios\Personas\Acciones\GestionarRoles;
use App\Dominios\Personas\Integraciones\People\SincronizadorColaboradores;
use App\Dominios\Personas\Modelos\Colaborador;
use App\Dominios\Personas\Modelos\IntegracionPeople;
use App\Dominios\Personas\Modelos\Persona;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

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
    $this->sync = app(SincronizadorColaboradores::class);
});

it('da de alta colaboradores con token Bearer, paginando por cursor', function () {
    Http::fake([
        'people.test/*' => Http::sequence()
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
    Http::fake(['people.test/*' => Http::response(paginaPeople([empleadoPeople()]))]);

    $this->sync->sincronizar($this->empresa->id);

    expect(Persona::count())->toBe(1)
        ->and(Colaborador::first()->persona_id)->toBe($persona->id);
});

it('aplica cambios, bajas (con evento outbox) y es incremental por server_time', function () {
    Http::fake(['people.test/*' => Http::sequence()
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
    Http::fake(['people.test/*' => Http::response(paginaPeople([empleadoPeople(['activo' => false, 'fecha_baja' => '2025-01-01'])]))]);

    expect($this->sync->sincronizar($this->empresa->id)['omitidos'])->toBe(1)
        ->and(Persona::count())->toBe(0);
});

it('reintenta ante 503 y un error de un empleado no detiene el lote', function () {
    Http::fake(['people.test/*' => Http::sequence()
        ->push('caído', 503)
        ->push(paginaPeople([['sin_id' => true], empleadoPeople()]))]);

    $r = $this->sync->sincronizar($this->empresa->id);

    expect($r['errores'])->toBe(1)->and($r['altas'])->toBe(1);
});

it('el comando sincroniza por clave de empresa', function () {
    Http::fake(['people.test/*' => Http::response(paginaPeople([empleadoPeople()]))]);

    $this->artisan('corelana:people:sincronizar', ['empresa' => $this->empresa->clave])->assertSuccessful();

    expect(Colaborador::count())->toBe(1);
});
