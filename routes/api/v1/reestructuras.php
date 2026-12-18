<?php

use App\Dominios\Reestructuras\Http\Controladores\ReestructurasControlador as C;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use Illuminate\Support\Facades\Route;

/*
| API v1 — Reestructuras (/api/v1/reestructuras/..., nombre api.v1.reestructuras.*). Ver docs/reestructuras.md §8.
| Cada acción verifica su permiso (Permisos.php). Montos como cadena decimal; solo uuid públicos.
| Alta y aplicación con Idempotency-Key.
*/
Route::prefix('reestructuras')->name('reestructuras.')
    ->middleware(['auth:sanctum', EstablecerContextoEmpresa::class])
    ->group(function () {
        Route::get('politica', [C::class, 'politica'])->name('politica.show');
        Route::put('politica', [C::class, 'configurarPolitica'])->name('politica.update');
        Route::get('recuperacion-castigada', [C::class, 'recuperacion'])->name('recuperacion');
        Route::get('creditos/{credito}/arbol', [C::class, 'arbol'])->whereUuid('credito')->name('creditos.arbol');
        Route::get('creditos/{credito}/registros', [C::class, 'registros'])->whereUuid('credito')->name('creditos.registros');

        Route::get('solicitudes', [C::class, 'index'])->name('solicitudes.index');
        Route::post('solicitudes', [C::class, 'store'])->name('solicitudes.store');
        Route::get('solicitudes/{solicitud}', [C::class, 'show'])->whereUuid('solicitud')->name('solicitudes.show');
        Route::post('solicitudes/{solicitud}/simular', [C::class, 'simular'])->whereUuid('solicitud')->name('solicitudes.simular');
        Route::get('solicitudes/{solicitud}/simulaciones', [C::class, 'simulaciones'])->whereUuid('solicitud')->name('solicitudes.simulaciones');
        Route::post('solicitudes/{solicitud}/simulaciones/{simulacion}/pdf', [C::class, 'simulacionPdf'])->whereUuid(['solicitud', 'simulacion'])->name('solicitudes.simulacion_pdf');
        Route::post('solicitudes/{solicitud}/enviar-autorizacion', [C::class, 'enviar'])->whereUuid('solicitud')->name('solicitudes.enviar');
        Route::post('solicitudes/{solicitud}/autorizar', [C::class, 'autorizar'])->whereUuid('solicitud')->name('solicitudes.autorizar');
        Route::post('solicitudes/{solicitud}/rechazar', [C::class, 'rechazar'])->whereUuid('solicitud')->name('solicitudes.rechazar');
        Route::post('solicitudes/{solicitud}/cancelar', [C::class, 'cancelar'])->whereUuid('solicitud')->name('solicitudes.cancelar');
        Route::post('solicitudes/{solicitud}/aplicar', [C::class, 'aplicar'])->whereUuid('solicitud')->name('solicitudes.aplicar');
        Route::get('solicitudes/{solicitud}/liquidacion', [C::class, 'liquidacion'])->whereUuid('solicitud')->name('solicitudes.liquidacion');
        Route::post('solicitudes/{solicitud}/convenio', [C::class, 'convenio'])->whereUuid('solicitud')->name('solicitudes.convenio');
    });

// Alias en el recurso del crédito (lo consume la ficha del crédito en la UI): mismo árbol de
// renovaciones/reestructuras (relaciones_creditos, propiedad de Reestructuras), permiso
// reestructuras.relacion.ver en el ámbito del crédito.
Route::middleware(['auth:sanctum', EstablecerContextoEmpresa::class])
    ->get('creditos/{credito}/relaciones', [C::class, 'arbol'])->whereUuid('credito')->name('creditos.relaciones');
