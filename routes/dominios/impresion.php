<?php

use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Http\Controllers\Web\ControladorPagina;
use Illuminate\Support\Facades\Route;

/*
| Rutas web (Inertia) de Impresión: plantillas de ticket y estudio visual (docs/impresion.md).
| Datos y operaciones vía /api/v1/impresion; cada acción vuelve a autorizar con su permiso.
*/
Route::middleware(['auth', EstablecerContextoEmpresa::class])->prefix('impresion')->name('web.impresion.')->group(function () {
    Route::get('plantillas', ControladorPagina::class)->name('plantillas')
        ->defaults('componente', 'impresion/Plantillas')->defaults('permiso', 'impresion.plantilla.ver');
    Route::get('plantillas/{plantilla}', ControladorPagina::class)->whereUuid('plantilla')->name('estudio')
        ->defaults('componente', 'impresion/Estudio')->defaults('permiso', 'impresion.plantilla.ver');
});
