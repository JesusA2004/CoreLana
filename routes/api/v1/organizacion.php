<?php

use App\Dominios\Organizacion\Http\Controladores\ControladorDispositivos;
use App\Dominios\Organizacion\Http\Controladores\ControladorGeocercas;
use App\Dominios\Organizacion\Http\Controladores\ControladorHorarios;
use App\Dominios\Organizacion\Http\Controladores\ControladorNodos;
use App\Dominios\Organizacion\Http\Controladores\ControladorRegiones;
use App\Dominios\Organizacion\Http\Controladores\ControladorSucursales;
use App\Dominios\Organizacion\Http\Controladores\ControladorTemporadas;
use App\Dominios\Organizacion\Http\Controladores\ControladorTiposNodo;
use App\Dominios\Organizacion\Http\Controladores\ControladorZonas;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use Illuminate\Support\Facades\Route;

/*
| API de Organización (/api/v1/organizacion/...). Todo autorizado con Autorizador + ámbito.
| Los recursos se identifican por uuid (whereUuid: un valor no-uuid responde 404).
*/

Route::prefix('organizacion')->name('organizacion.')
    ->middleware(['auth:sanctum', EstablecerContextoEmpresa::class])
    ->group(function () {
        $crud = function (string $ruta, string $parametro, string $controlador, bool $estado = true): void {
            Route::get($ruta, [$controlador, 'index'])->name("{$ruta}.index");
            Route::post($ruta, [$controlador, 'store'])->name("{$ruta}.store");
            Route::get("{$ruta}/{{$parametro}}", [$controlador, 'show'])->whereUuid($parametro)->name("{$ruta}.show");
            Route::patch("{$ruta}/{{$parametro}}", [$controlador, 'update'])->whereUuid($parametro)->name("{$ruta}.update");

            if ($estado) {
                Route::post("{$ruta}/{{$parametro}}/estado", [$controlador, 'estado'])->whereUuid($parametro)->name("{$ruta}.estado");
            }
        };

        $crud('regiones', 'region', ControladorRegiones::class);
        $crud('zonas', 'zona', ControladorZonas::class);
        Route::get('sucursales/cercanas', [ControladorSucursales::class, 'cercanas'])->name('sucursales.cercanas');
        $crud('sucursales', 'sucursal', ControladorSucursales::class);

        Route::get('tipos-nodo', [ControladorTiposNodo::class, 'index'])->name('tipos-nodo.index');
        Route::post('tipos-nodo', [ControladorTiposNodo::class, 'store'])->name('tipos-nodo.store');
        Route::patch('tipos-nodo/{tipoNodo}', [ControladorTiposNodo::class, 'update'])->whereUuid('tipoNodo')->name('tipos-nodo.update');

        $crud('nodos', 'nodo', ControladorNodos::class);
        Route::post('nodos/{nodo}/responsable', [ControladorNodos::class, 'responsable'])->whereUuid('nodo')->name('nodos.responsable');

        Route::get('geocercas/cercanas', [ControladorGeocercas::class, 'cercanas'])->name('geocercas.cercanas');
        $crud('geocercas', 'geocerca', ControladorGeocercas::class, false);
        Route::post('geocercas/{geocerca}/evaluar', [ControladorGeocercas::class, 'evaluar'])->whereUuid('geocerca')->name('geocercas.evaluar');

        Route::get('horarios', [ControladorHorarios::class, 'index'])->name('horarios.index');
        Route::post('horarios', [ControladorHorarios::class, 'store'])->name('horarios.store');
        Route::patch('horarios/{horario}', [ControladorHorarios::class, 'update'])->whereUuid('horario')->name('horarios.update');
        Route::delete('horarios/{horario}', [ControladorHorarios::class, 'destroy'])->whereUuid('horario')->name('horarios.destroy');

        Route::get('temporadas', [ControladorTemporadas::class, 'show'])->name('temporadas.show');
        Route::put('temporadas', [ControladorTemporadas::class, 'update'])->name('temporadas.update');

        Route::get('dispositivos', [ControladorDispositivos::class, 'index'])->name('dispositivos.index');
        Route::get('dispositivos/{dispositivo}', [ControladorDispositivos::class, 'show'])->whereUuid('dispositivo')->name('dispositivos.show');
        Route::post('dispositivos/{dispositivo}/autorizar', [ControladorDispositivos::class, 'autorizarDispositivo'])->whereUuid('dispositivo')->name('dispositivos.autorizar');
        Route::post('dispositivos/{dispositivo}/bloquear', [ControladorDispositivos::class, 'bloquear'])->whereUuid('dispositivo')->name('dispositivos.bloquear');
        Route::post('dispositivos/{dispositivo}/revocar', [ControladorDispositivos::class, 'revocar'])->whereUuid('dispositivo')->name('dispositivos.revocar');
        Route::post('dispositivos/{dispositivo}/asignar', [ControladorDispositivos::class, 'asignar'])->whereUuid('dispositivo')->name('dispositivos.asignar');
    });
