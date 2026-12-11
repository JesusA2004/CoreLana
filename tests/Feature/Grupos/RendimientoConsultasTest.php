<?php

use App\Dominios\Grupos\Modelos\GrupoSolidario;
use App\Dominios\Grupos\Permisos;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\PermissionRegistrar;
use Tests\Feature\Grupos\Soporte\EscenarioGrupos as E;

/*
| Rendimiento (docs/rendimiento.md): el listado de grupos precarga en lote uuid de referencias,
| conteos por sexo y ubicaciones; el número de consultas no depende del tamaño de la página.
*/

beforeEach(function () {
    $this->empresa = E::empresa();
    $this->sucursal = Sucursal::factory()->create();
    $usuario = usuarioConPermisos($this->empresa, array_keys(Permisos::definiciones()), $this->sucursal);
    $this->withoutMiddleware(EstablecerContextoEmpresa::class);
    app(PermissionRegistrar::class)->setPermissionsTeamId($this->empresa->id);
    $this->actingAs($usuario, 'sanctum');
});

it('el listado de grupos usa un número constante de consultas (sin N+1)', function () {
    $medir = function (int $total): array {
        while (GrupoSolidario::query()->count() < $total) {
            E::formar($this->sucursal, ['nombre' => 'Grupo '.GrupoSolidario::query()->count()]);
        }
        $n = 0;
        DB::listen(function () use (&$n) {
            $n++;
        });
        $datos = $this->getJson('/api/v1/grupos?por_pagina=100&sucursal_uuid='.$this->sucursal->uuid)->assertOk()->json('data');
        DB::flushQueryLog();

        return [$n, count($datos), $datos];
    };

    [$con3, $filas3] = $medir(3);
    [$con30, $filas30, $datos] = $medir(30);

    expect($filas3)->toBe(3)->and($filas30)->toBe(30)
        ->and($con30)->toBeLessThanOrEqual($con3) // la 1.ª solicitud además carga la caché de permisos
        ->and($con30)->toBeLessThanOrEqual(15)
        ->and($datos[0]['sucursal_uuid'])->toBe($this->sucursal->uuid)
        ->and($datos[0]['integrantes'])->toBeArray();
});
