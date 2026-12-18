<?php

use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Http\Controllers\Web\ControladorPagina;
use Illuminate\Support\Facades\Route;

/*
| Rutas web (Inertia) de Originación: prospectos, tablero de solicitudes, ficha de la solicitud y
| mesa de control. Solo verifican el permiso de la pantalla; datos y operaciones viajan por
| /api/v1/originacion, donde cada acción vuelve a autorizar.
*/
Route::middleware(['auth', EstablecerContextoEmpresa::class])->prefix('originacion')->name('web.originacion.')->group(function () {
    Route::get('prospectos', ControladorPagina::class)->name('prospectos')
        ->defaults('componente', 'originacion/Prospectos')->defaults('permiso', 'originacion.prospecto.ver');
    Route::get('solicitudes', ControladorPagina::class)->name('solicitudes')
        ->defaults('componente', 'originacion/Solicitudes')->defaults('permiso', 'originacion.solicitud.ver');
    Route::get('solicitudes/{solicitud}', ControladorPagina::class)->whereUuid('solicitud')->name('solicitud')
        ->defaults('componente', 'originacion/Solicitud')->defaults('permiso', 'originacion.solicitud.ver');
    Route::get('mesa-control', ControladorPagina::class)->name('mesa_control')
        ->defaults('componente', 'originacion/MesaControl')->defaults('permiso', ['originacion.solicitud.ver', 'originacion.solicitud.validar_mesa']);
});
