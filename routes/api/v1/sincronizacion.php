<?php

use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Dominios\Sincronizacion\Http\Controladores\CampoControlador;
use App\Dominios\Sincronizacion\Http\Controladores\OperacionesControlador;
use App\Dominios\Sincronizacion\Http\Controladores\ProtocoloControlador;
use App\Dominios\Sincronizacion\Http\Controladores\RevisionesControlador;
use App\Dominios\Sincronizacion\Http\Middleware\ExigirTokenDispositivo;
use App\Dominios\Sincronizacion\Http\Middleware\RegistrarIntentoRechazado;
use Illuminate\Support\Facades\Route;

/*
| API de Sincronización móvil (/api/v1/sincronizacion/...), nombres api.v1.sincronizacion.*.
| Protocolo del dispositivo (token ligado a dispositivo obligatorio) y panel del supervisor.
| RegistrarIntentoRechazado va primero: registra los 401/403 aunque la autenticación borre el token.
| Ver docs/sincronizacion.md.
*/

Route::prefix('sincronizacion')->name('sincronizacion.')
    ->middleware([RegistrarIntentoRechazado::class, 'auth:sanctum', EstablecerContextoEmpresa::class])
    ->group(function () {
        Route::middleware(ExigirTokenDispositivo::class)->group(function () {
            Route::post('inicio', [ProtocoloControlador::class, 'inicio'])->name('inicio');
            Route::get('paquete', [ProtocoloControlador::class, 'paquete'])->name('paquete');
            Route::post('acuse', [ProtocoloControlador::class, 'acuse'])->name('acuse');

            Route::post('operaciones', [OperacionesControlador::class, 'store'])->name('operaciones.store');
            Route::get('operaciones/estado', [OperacionesControlador::class, 'estado'])->name('operaciones.estado');

            Route::get('folios/bloques', [CampoControlador::class, 'bloques'])->name('folios.bloques');
            Route::post('folios/reservar', [CampoControlador::class, 'reservar'])->name('folios.reservar');
            Route::post('folios/reportar', [CampoControlador::class, 'reportar'])->name('folios.reportar');

            Route::post('impresiones', [CampoControlador::class, 'impresiones'])->name('impresiones');
        });

        Route::get('revisiones', [RevisionesControlador::class, 'index'])->name('revisiones.index');
        Route::get('revisiones/{operacion}', [RevisionesControlador::class, 'show'])->whereUuid('operacion')->name('revisiones.show');
        Route::post('revisiones/{operacion}/resolver', [RevisionesControlador::class, 'resolver'])->whereUuid('operacion')->name('revisiones.resolver');
        Route::get('estadisticas', [RevisionesControlador::class, 'estadisticas'])->name('estadisticas');
        Route::get('configuracion', [RevisionesControlador::class, 'configuracion'])->name('configuracion');
        Route::put('configuracion', [RevisionesControlador::class, 'configurar'])->name('configuracion.editar');
    });
