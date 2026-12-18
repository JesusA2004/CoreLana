<?php

use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Http\Controllers\Web\ControladorPagina;
use Illuminate\Support\Facades\Route;

/*
| Rutas web (Inertia) de Personas: búsqueda y alta de personas, ficha integral (roles, bloqueos,
| documentos, créditos y rechazos) y colaboradores. Datos vía /api/v1 (personas, colaboradores...).
*/
Route::middleware(['auth', EstablecerContextoEmpresa::class])->prefix('personas')->name('web.personas.')->group(function () {
    Route::get('/', ControladorPagina::class)->name('indice')
        ->defaults('componente', 'personas/Indice')->defaults('permiso', 'personas.persona.buscar');
    Route::get('colaboradores', ControladorPagina::class)->name('colaboradores')
        ->defaults('componente', 'personas/Colaboradores')->defaults('permiso', 'personas.colaborador.ver');
    Route::get('{persona}', ControladorPagina::class)->whereUuid('persona')->name('mostrar')
        ->defaults('componente', 'personas/Mostrar')->defaults('permiso', 'personas.persona.ver');
});
