<?php

use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use App\Http\Controllers\Web\ControladorPagina;
use Illuminate\Support\Facades\Route;

/*
| Rutas web (Inertia) de Pagos: mesa de cobro en caja. Datos y cobro vía /api/v1/pagos.
*/
Route::middleware(['auth', EstablecerContextoEmpresa::class])->prefix('pagos')->name('web.pagos.')->group(function () {
    Route::get('mesa-cobro', ControladorPagina::class)->name('mesa_cobro')
        ->defaults('componente', 'pagos/MesaCobro')->defaults('permiso', 'pagos.pago.registrar_caja');
});
