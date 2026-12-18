<?php

use App\Dominios\Comunicaciones\Http\Controladores\BandejaControlador;
use App\Dominios\Comunicaciones\Http\Controladores\ConfiguracionControlador;
use App\Dominios\Comunicaciones\Http\Controladores\DispositivosPushControlador;
use App\Dominios\Comunicaciones\Http\Controladores\EnviosControlador;
use App\Dominios\Comunicaciones\Http\Controladores\PlantillasControlador;
use App\Dominios\Comunicaciones\Http\Controladores\PreferenciasControlador;
use App\Dominios\Comunicaciones\Http\Controladores\ProgramacionesControlador;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API v1 — dominio Comunicaciones  (/api/v1/comunicaciones/..., api.v1.comunicaciones.*)
|--------------------------------------------------------------------------
| Solo uuid en URLs. Cada acción verifica su permiso con el Autorizador.
*/

// Contrato de las apps móviles (gestor y cliente): registro y baja del token FCM del equipo.
Route::middleware(['auth:sanctum', EstablecerContextoEmpresa::class, 'throttle:30,1'])
    ->prefix('dispositivos/push')->name('dispositivos_push.')
    ->group(function () {
        Route::post('/', [DispositivosPushControlador::class, 'registrarApp'])->name('registrar');
        Route::delete('/', [DispositivosPushControlador::class, 'eliminarApp'])->name('eliminar');
    });

Route::middleware(['auth:sanctum', EstablecerContextoEmpresa::class])
    ->prefix('comunicaciones')->name('comunicaciones.')
    ->group(function () {
        // Propio (apps móviles y web)
        Route::post('dispositivos-push', [DispositivosPushControlador::class, 'registrar'])->middleware('throttle:30,1')->name('dispositivos_push.registrar');
        Route::delete('dispositivos-push/{dispositivoPush}', [DispositivosPushControlador::class, 'eliminar'])->whereUuid('dispositivoPush')->name('dispositivos_push.eliminar');

        Route::get('notificaciones', [BandejaControlador::class, 'index'])->name('notificaciones.index');
        Route::get('notificaciones/no-leidas', [BandejaControlador::class, 'conteo'])->name('notificaciones.conteo');
        Route::post('notificaciones/leidas', [BandejaControlador::class, 'marcarTodas'])->name('notificaciones.marcar_todas');
        Route::post('notificaciones/{notificacion}/leida', [BandejaControlador::class, 'marcarLeida'])->whereUuid('notificacion')->name('notificaciones.marcar_leida');

        Route::get('preferencias', [PreferenciasControlador::class, 'mostrar'])->name('preferencias.mostrar');
        Route::put('preferencias', [PreferenciasControlador::class, 'actualizar'])->name('preferencias.actualizar');

        // Administración
        Route::get('plantillas/marcadores', [PlantillasControlador::class, 'marcadores'])->name('plantillas.marcadores');
        Route::post('plantillas/previsualizacion', [PlantillasControlador::class, 'previsualizar'])->name('plantillas.previsualizar');
        Route::get('plantillas', [PlantillasControlador::class, 'index'])->name('plantillas.index');
        Route::post('plantillas', [PlantillasControlador::class, 'store'])->name('plantillas.store');
        Route::get('plantillas/{plantilla}', [PlantillasControlador::class, 'show'])->whereUuid('plantilla')->name('plantillas.show');
        Route::put('plantillas/{plantilla}', [PlantillasControlador::class, 'update'])->whereUuid('plantilla')->name('plantillas.update');
        Route::post('plantillas/{plantilla}/desactivar', [PlantillasControlador::class, 'desactivar'])->whereUuid('plantilla')->name('plantillas.desactivar');

        Route::get('programaciones', [ProgramacionesControlador::class, 'index'])->name('programaciones.index');
        Route::post('programaciones', [ProgramacionesControlador::class, 'store'])->name('programaciones.store');
        Route::get('programaciones/{programacion}', [ProgramacionesControlador::class, 'show'])->whereUuid('programacion')->name('programaciones.show');
        Route::put('programaciones/{programacion}', [ProgramacionesControlador::class, 'update'])->whereUuid('programacion')->name('programaciones.update');
        Route::post('programaciones/{programacion}/pausar', [ProgramacionesControlador::class, 'pausar'])->whereUuid('programacion')->name('programaciones.pausar');
        Route::post('programaciones/{programacion}/reanudar', [ProgramacionesControlador::class, 'reanudar'])->whereUuid('programacion')->name('programaciones.reanudar');
        Route::post('programaciones/{programacion}/prueba', [ProgramacionesControlador::class, 'probar'])->whereUuid('programacion')->middleware('throttle:10,1')->name('programaciones.probar');
        Route::get('programaciones/{programacion}/ejecuciones', [ProgramacionesControlador::class, 'ejecuciones'])->whereUuid('programacion')->name('programaciones.ejecuciones');

        Route::get('envios', [EnviosControlador::class, 'index'])->name('envios.index');
        Route::get('envios/{envio}', [EnviosControlador::class, 'show'])->whereUuid('envio')->name('envios.show');

        Route::get('configuracion', [ConfiguracionControlador::class, 'mostrar'])->name('configuracion.mostrar');
        Route::put('configuracion', [ConfiguracionControlador::class, 'actualizar'])->name('configuracion.actualizar');
        Route::put('configuracion/fcm', [ConfiguracionControlador::class, 'configurarFcm'])->name('configuracion.fcm');
    });
