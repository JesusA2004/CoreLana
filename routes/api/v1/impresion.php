<?php

use App\Dominios\Impresion\Http\Controladores\PlantillasTicketControlador;
use App\Dominios\Impresion\Http\Controladores\RecursosTicketControlador;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API v1 — dominio Impresión  (/api/v1/impresion/..., api.v1.impresion.*)
|--------------------------------------------------------------------------
| Plantillas de ticket (estudio), versiones, vista previa y recursos de marca.
| Solo uuid en URLs. Cada acción verifica su permiso con el Autorizador. Ver docs/impresion.md.
*/

Route::middleware(['auth:sanctum', EstablecerContextoEmpresa::class])
    ->prefix('impresion')->name('impresion.')
    ->group(function () {
        Route::get('variables', [PlantillasTicketControlador::class, 'variables'])->name('variables');
        Route::get('resolver', [PlantillasTicketControlador::class, 'resolver'])->name('resolver');
        Route::post('vista-previa', [PlantillasTicketControlador::class, 'vistaPreviaLibre'])->middleware('throttle:60,1')->name('vista_previa');

        Route::get('plantillas', [PlantillasTicketControlador::class, 'index'])->name('plantillas.index');
        Route::post('plantillas', [PlantillasTicketControlador::class, 'store'])->name('plantillas.store');
        Route::get('plantillas/{plantilla}', [PlantillasTicketControlador::class, 'show'])->whereUuid('plantilla')->name('plantillas.show');
        Route::put('plantillas/{plantilla}', [PlantillasTicketControlador::class, 'update'])->whereUuid('plantilla')->name('plantillas.update');
        Route::post('plantillas/{plantilla}/publicar', [PlantillasTicketControlador::class, 'publicar'])->whereUuid('plantilla')->name('plantillas.publicar');
        Route::post('plantillas/{plantilla}/restaurar', [PlantillasTicketControlador::class, 'restaurar'])->whereUuid('plantilla')->name('plantillas.restaurar');
        Route::post('plantillas/{plantilla}/archivar', [PlantillasTicketControlador::class, 'archivar'])->whereUuid('plantilla')->name('plantillas.archivar');
        Route::get('plantillas/{plantilla}/versiones', [PlantillasTicketControlador::class, 'versiones'])->whereUuid('plantilla')->name('plantillas.versiones');
        Route::post('plantillas/{plantilla}/vista-previa', [PlantillasTicketControlador::class, 'vistaPrevia'])->whereUuid('plantilla')->middleware('throttle:60,1')->name('plantillas.vista_previa');
        Route::get('plantillas/{plantilla}/bitacora', [PlantillasTicketControlador::class, 'bitacora'])->whereUuid('plantilla')->name('plantillas.bitacora');

        Route::get('recursos', [RecursosTicketControlador::class, 'index'])->name('recursos.index');
        Route::post('recursos', [RecursosTicketControlador::class, 'store'])->middleware('throttle:20,1')->name('recursos.store');
        Route::get('recursos/{recurso}', [RecursosTicketControlador::class, 'show'])->whereUuid('recurso')->name('recursos.show');
        Route::delete('recursos/{recurso}', [RecursosTicketControlador::class, 'destroy'])->whereUuid('recurso')->name('recursos.destroy');
    });
