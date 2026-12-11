<?php

use App\Dominios\Cobranza\Http\Controladores\CatalogosControlador;
use App\Dominios\Cobranza\Http\Controladores\ColaControlador;
use App\Dominios\Cobranza\Http\Controladores\ConveniosControlador;
use App\Dominios\Cobranza\Http\Controladores\GestionesControlador;
use App\Dominios\Cobranza\Http\Controladores\MetasControlador;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use Illuminate\Support\Facades\Route;

/*
| API v1 — Cobranza (/api/v1/cobranza/..., nombre api.v1.cobranza.*). Ver docs/cobranza.md §8.
| Cada acción verifica su permiso (app/Dominios/Cobranza/Permisos.php). Montos como cadena decimal; solo uuid.
| La app offline registra gestiones y promesas por /api/v1/sincronizacion/operaciones (tipos gestion, promesa_pago).
*/
Route::prefix('cobranza')->name('cobranza.')
    ->middleware(['auth:sanctum', EstablecerContextoEmpresa::class])
    ->group(function () {
        Route::get('gestiones', [GestionesControlador::class, 'index'])->name('gestiones.index');
        Route::post('gestiones', [GestionesControlador::class, 'store'])->name('gestiones.store');
        Route::get('gestiones/{gestion}', [GestionesControlador::class, 'show'])->whereUuid('gestion')->name('gestiones.show');

        Route::get('promesas', [GestionesControlador::class, 'promesas'])->name('promesas.index');
        Route::post('promesas', [GestionesControlador::class, 'registrarPromesa'])->name('promesas.store');
        Route::post('promesas/{promesa}/cancelar', [GestionesControlador::class, 'cancelarPromesa'])->whereUuid('promesa')->name('promesas.cancelar');

        Route::get('convenios', [ConveniosControlador::class, 'index'])->name('convenios.index');
        Route::post('convenios', [ConveniosControlador::class, 'store'])->name('convenios.store');
        Route::get('convenios/{convenio}', [ConveniosControlador::class, 'show'])->whereUuid('convenio')->name('convenios.show');
        Route::post('convenios/{convenio}/autorizar', [ConveniosControlador::class, 'autorizarConvenio'])->whereUuid('convenio')->name('convenios.autorizar');
        Route::get('convenios/{convenio}/pdf', [ConveniosControlador::class, 'pdf'])->whereUuid('convenio')->name('convenios.pdf');
        Route::post('convenios/{convenio}/cancelar', [ConveniosControlador::class, 'cancelar'])->whereUuid('convenio')->name('convenios.cancelar');
        Route::post('convenios/{convenio}/escalar', [ConveniosControlador::class, 'escalar'])->whereUuid('convenio')->name('convenios.escalar');

        Route::get('cola', [ColaControlador::class, 'propia'])->name('cola.propia');
        Route::get('cola/gestores/{gestor}', [ColaControlador::class, 'equipo'])->whereUuid('gestor')->name('cola.equipo');
        Route::get('tareas-volante', [ColaControlador::class, 'tareas'])->name('tareas.index');
        Route::post('tareas-volante', [ColaControlador::class, 'asignarTareas'])->name('tareas.store');
        Route::post('tareas-volante/{tarea}/revocar', [ColaControlador::class, 'revocarTarea'])->whereUuid('tarea')->name('tareas.revocar');

        Route::get('periodos', [MetasControlador::class, 'index'])->name('periodos.index');
        Route::post('periodos', [MetasControlador::class, 'store'])->name('periodos.store');
        Route::get('periodos/{periodo}', [MetasControlador::class, 'show'])->whereUuid('periodo')->name('periodos.show');
        Route::post('periodos/{periodo}/cerrar', [MetasControlador::class, 'cerrar'])->whereUuid('periodo')->name('periodos.cerrar');
        Route::get('periodos/{periodo}/efectividad', [MetasControlador::class, 'efectividad'])->whereUuid('periodo')->name('periodos.efectividad');
        Route::get('periodos/{periodo}/mi-efectividad', [MetasControlador::class, 'miEfectividad'])->whereUuid('periodo')->name('periodos.mi_efectividad');

        Route::get('resultados-gestion', [CatalogosControlador::class, 'resultados'])->name('resultados.index');
        Route::post('resultados-gestion', [CatalogosControlador::class, 'guardarResultado'])->name('resultados.store');
        Route::patch('resultados-gestion/{resultado}', [CatalogosControlador::class, 'guardarResultado'])->whereUuid('resultado')->name('resultados.update');
        Route::get('alertas', [CatalogosControlador::class, 'alertas'])->name('alertas.index');
        Route::get('configuracion', [CatalogosControlador::class, 'configuracion'])->name('configuracion.show');
        Route::put('configuracion', [CatalogosControlador::class, 'guardarConfiguracion'])->name('configuracion.update');
    });
