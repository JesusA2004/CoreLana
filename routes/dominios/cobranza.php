<?php

use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Http\Controllers\Web\ControladorPagina;
use Illuminate\Support\Facades\Route;

/*
| Rutas web (Inertia) de Cobranza: cola del día (vista de supervisor), promesas, convenios,
| efectividad y traspasos de cartera. Datos vía /api/v1/cobranza y /api/v1/creditos/traspasos.
*/
Route::middleware(['auth', EstablecerContextoEmpresa::class])->prefix('cobranza')->name('web.cobranza.')->group(function () {
    Route::get('cola', ControladorPagina::class)->name('cola')
        ->defaults('componente', 'cobranza/Cola')->defaults('alguno', ['cobranza.cola.ver_equipo', 'cobranza.cola.ver_propia']);
    Route::get('promesas', ControladorPagina::class)->name('promesas')
        ->defaults('componente', 'cobranza/Promesas')->defaults('permiso', 'cobranza.promesa.ver');
    Route::get('convenios', ControladorPagina::class)->name('convenios')
        ->defaults('componente', 'cobranza/Convenios')->defaults('permiso', 'cobranza.convenio.ver');
    Route::get('efectividad', ControladorPagina::class)->name('efectividad')
        ->defaults('componente', 'cobranza/Efectividad')->defaults('permiso', ['cobranza.meta.ver', 'cobranza.efectividad.ver_equipo']);
    Route::get('traspasos', ControladorPagina::class)->name('traspasos')
        ->defaults('componente', 'cobranza/Traspasos')->defaults('permiso', 'creditos.traspaso.ver');
});
