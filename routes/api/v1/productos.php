<?php

use App\Dominios\Productos\Http\Controladores\CalendariosOperativosControlador;
use App\Dominios\Productos\Http\Controladores\ConceptosProductoControlador;
use App\Dominios\Productos\Http\Controladores\ProductosControlador;
use App\Dominios\Productos\Http\Controladores\ReglasTasaControlador;
use App\Dominios\Productos\Http\Controladores\VersionesProductoControlador;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use Illuminate\Support\Facades\Route;

/*
| API v1 — Productos crediticios (prefijo /api/v1, nombre api.v1.productos.*).
| Identificadores públicos UUID; decimales como cadena; paginación por cursor (?cursor=, ?por_pagina=).
| La empresa en contexto la fija EstablecerContextoEmpresa (Seguridad) a partir del token.
*/

Route::middleware(['auth:sanctum', EstablecerContextoEmpresa::class])->name('productos.')->group(function () {
    // Productos
    Route::get('productos', [ProductosControlador::class, 'index'])->name('index');
    Route::post('productos', [ProductosControlador::class, 'store'])->name('store');
    Route::get('productos/{producto}', [ProductosControlador::class, 'show'])->name('show');
    Route::patch('productos/{producto}', [ProductosControlador::class, 'update'])->name('update');
    Route::post('productos/{producto}/suspender', [ProductosControlador::class, 'suspender'])->name('suspender');
    Route::post('productos/{producto}/reactivar', [ProductosControlador::class, 'reactivar'])->name('reactivar');
    Route::post('productos/{producto}/retirar', [ProductosControlador::class, 'retirar'])->name('retirar');
    Route::post('productos/{producto}/simular', [ProductosControlador::class, 'simular'])->name('simular');

    // Versiones
    Route::get('productos/{producto}/versiones', [VersionesProductoControlador::class, 'index'])->name('versiones.index');
    Route::post('productos/{producto}/versiones', [VersionesProductoControlador::class, 'store'])->name('versiones.store');
    Route::get('versiones-producto/{version}', [VersionesProductoControlador::class, 'show'])->name('versiones.show');
    Route::patch('versiones-producto/{version}', [VersionesProductoControlador::class, 'update'])->name('versiones.update');
    Route::delete('versiones-producto/{version}', [VersionesProductoControlador::class, 'destroy'])->name('versiones.destroy');
    Route::post('versiones-producto/{version}/validar', [VersionesProductoControlador::class, 'validar'])->name('versiones.validar');
    Route::post('versiones-producto/{version}/solicitar-publicacion', [VersionesProductoControlador::class, 'solicitarPublicacion'])->name('versiones.solicitar_publicacion');
    Route::post('versiones-producto/{version}/publicar', [VersionesProductoControlador::class, 'publicar'])->name('versiones.publicar');
    Route::post('versiones-producto/{version}/retirar', [VersionesProductoControlador::class, 'retirar'])->name('versiones.retirar');
    Route::post('versiones-producto/{version}/clonar', [VersionesProductoControlador::class, 'clonar'])->name('versiones.clonar');
    Route::get('versiones-producto/{version}/exportar', [VersionesProductoControlador::class, 'exportar'])->name('versiones.exportar');

    // Reglas de tasa
    Route::get('versiones-producto/{version}/reglas-tasa', [ReglasTasaControlador::class, 'index'])->name('reglas_tasa.index');
    Route::post('versiones-producto/{version}/reglas-tasa', [ReglasTasaControlador::class, 'store'])->name('reglas_tasa.store');
    Route::patch('reglas-tasa/{regla}', [ReglasTasaControlador::class, 'update'])->name('reglas_tasa.update');
    Route::delete('reglas-tasa/{regla}', [ReglasTasaControlador::class, 'destroy'])->name('reglas_tasa.destroy');

    // Cargos y seguros
    Route::get('versiones-producto/{version}/cargos', [ConceptosProductoControlador::class, 'indexCargos'])->name('cargos.index');
    Route::post('versiones-producto/{version}/cargos', [ConceptosProductoControlador::class, 'storeCargo'])->name('cargos.store');
    Route::patch('cargos-producto/{cargo}', [ConceptosProductoControlador::class, 'updateCargo'])->name('cargos.update');
    Route::delete('cargos-producto/{cargo}', [ConceptosProductoControlador::class, 'destroyCargo'])->name('cargos.destroy');
    Route::get('versiones-producto/{version}/seguros', [ConceptosProductoControlador::class, 'indexSeguros'])->name('seguros.index');
    Route::post('versiones-producto/{version}/seguros', [ConceptosProductoControlador::class, 'storeSeguro'])->name('seguros.store');
    Route::patch('seguros-producto/{seguro}', [ConceptosProductoControlador::class, 'updateSeguro'])->name('seguros.update');
    Route::delete('seguros-producto/{seguro}', [ConceptosProductoControlador::class, 'destroySeguro'])->name('seguros.destroy');

    // Calendarios operativos y días inhábiles
    Route::get('calendarios-operativos', [CalendariosOperativosControlador::class, 'index'])->name('calendarios.index');
    Route::post('calendarios-operativos', [CalendariosOperativosControlador::class, 'store'])->name('calendarios.store');
    Route::get('calendarios-operativos/{calendario}', [CalendariosOperativosControlador::class, 'show'])->name('calendarios.show');
    Route::patch('calendarios-operativos/{calendario}', [CalendariosOperativosControlador::class, 'update'])->name('calendarios.update');
    Route::get('calendarios-operativos/{calendario}/dias-inhabiles', [CalendariosOperativosControlador::class, 'indexDias'])->name('dias_inhabiles.index');
    Route::post('calendarios-operativos/{calendario}/dias-inhabiles', [CalendariosOperativosControlador::class, 'storeDia'])->name('dias_inhabiles.store');
    Route::delete('dias-inhabiles/{dia}', [CalendariosOperativosControlador::class, 'destroyDia'])->name('dias_inhabiles.destroy');
});
