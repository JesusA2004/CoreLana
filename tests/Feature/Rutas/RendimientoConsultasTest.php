<?php

use App\Dominios\Rutas\Modelos\Ruta;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Soporte/escenario.php';

/*
| Rendimiento (docs/rendimiento.md): los listados no hacen N+1. El número de consultas de una página
| no depende del número de filas (los uuid de referencias se precargan en lote por tabla).
*/

if (! function_exists('contarConsultas')) {
    function contarConsultas(Closure $bloque): int
    {
        $n = 0;
        DB::listen(function () use (&$n) {
            $n++;
        });
        $bloque();

        return $n;
    }
}

beforeEach(function () {
    ['empresa' => $this->empresa, 'sucursal' => $this->sucursal, 'gestor' => $this->gestor] = terEscenario();
    $this->supervisor = usuarioConPermisos($this->empresa, terPermisosSupervisor(), $this->sucursal);
    $this->withoutMiddleware(EstablecerContextoEmpresa::class);
    $this->actingAs($this->supervisor, 'sanctum');
});

it('el listado de rutas usa un número constante de consultas (sin N+1)', function () {
    $consultas = function (int $total) {
        enEmpresa($this->empresa, function () use ($total) {
            while (Ruta::query()->count() < $total) {
                terRutaConCorredor($this->sucursal, $this->gestor);
            }
        });

        $n = 0;
        $filas = 0;
        $n = contarConsultas(function () use (&$filas) {
            $filas = count($this->getJson('/api/v1/rutas?por_pagina=100')->assertOk()->json('data'));
        });

        return [$n, $filas];
    };

    [$con5, $filas5] = $consultas(5);
    [$con40, $filas40] = $consultas(40);

    expect($filas5)->toBe(5)->and($filas40)->toBe(40)
        ->and($con40)->toBe($con5)
        ->and($con40)->toBeLessThanOrEqual(25);
});
