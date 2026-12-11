<?php

use App\Dominios\Fondeo\Http\Controladores\AsignacionesControlador;
use App\Dominios\Fondeo\Http\Controladores\DisposicionesControlador;
use App\Dominios\Fondeo\Http\Controladores\FuentesFondeoControlador;
use App\Dominios\Fondeo\Http\Controladores\LineasFondeoControlador;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use Illuminate\Support\Facades\Route;

/*
| API v1 — Fondeo (fuentes de fondeo de la cartera y pasivo con fondeadores).
| Prefijo /api/v1/fondeo, nombre api.v1.fondeo.*. No confundir con los fondeos de Tesorería
| (traslados de efectivo a sucursales: /api/v1/tesoreria/...).
| Cada acción verifica su permiso con Autorizador (ver App\Dominios\Fondeo\Permisos).
| Altas, disposiciones y pagos exigen Idempotency-Key. Montos y tasas como cadenas decimales.
*/
Route::middleware(['auth:sanctum', EstablecerContextoEmpresa::class])
    ->prefix('fondeo')
    ->name('fondeo.')
    ->group(function () {
        Route::get('fuentes', [FuentesFondeoControlador::class, 'index'])->name('fuentes.index');
        Route::post('fuentes', [FuentesFondeoControlador::class, 'store'])->name('fuentes.store');
        Route::get('fuentes/{fuente}', [FuentesFondeoControlador::class, 'show'])->name('fuentes.show');
        Route::patch('fuentes/{fuente}', [FuentesFondeoControlador::class, 'update'])->name('fuentes.update');
        Route::post('fuentes/{fuente}/estado', [FuentesFondeoControlador::class, 'estado'])->name('fuentes.estado');
        Route::get('fuentes/{fuente}/exposicion', [FuentesFondeoControlador::class, 'exposicionFuente'])->name('fuentes.exposicion');
        Route::post('fuentes/{fuente}/lineas', [LineasFondeoControlador::class, 'store'])->name('lineas.store');

        Route::post('elegibilidad', [FuentesFondeoControlador::class, 'elegibilidad'])->name('elegibilidad');
        Route::get('exposicion', [FuentesFondeoControlador::class, 'exposicion'])->name('exposicion');
        Route::post('reglas-contables/instalar', [FuentesFondeoControlador::class, 'instalarReglas'])->name('reglas.instalar');

        Route::get('lineas', [LineasFondeoControlador::class, 'index'])->name('lineas.index');
        Route::get('lineas/{linea}', [LineasFondeoControlador::class, 'show'])->name('lineas.show');
        Route::post('lineas/{linea}/estado', [LineasFondeoControlador::class, 'estado'])->name('lineas.estado');
        Route::post('lineas/{linea}/disposiciones', [DisposicionesControlador::class, 'store'])->name('disposiciones.store');

        Route::post('disposiciones/simular', [DisposicionesControlador::class, 'simular'])->name('disposiciones.simular');
        Route::get('disposiciones', [DisposicionesControlador::class, 'index'])->name('disposiciones.index');
        Route::get('disposiciones/{disposicion}', [DisposicionesControlador::class, 'show'])->name('disposiciones.show');
        Route::get('disposiciones/{disposicion}/pagos', [DisposicionesControlador::class, 'pagos'])->name('pagos.index');
        Route::post('disposiciones/{disposicion}/pagos', [DisposicionesControlador::class, 'pagar'])->name('pagos.store');
        Route::post('devengos', [DisposicionesControlador::class, 'devengar'])->name('devengos.store');

        Route::get('asignaciones', [AsignacionesControlador::class, 'index'])->name('asignaciones.index');
        Route::post('asignaciones/{asignacion}/liberar', [AsignacionesControlador::class, 'liberar'])->name('asignaciones.liberar');
    });
