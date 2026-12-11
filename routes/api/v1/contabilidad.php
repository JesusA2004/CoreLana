<?php

use App\Dominios\Contabilidad\Http\Controladores\CatalogoControlador;
use App\Dominios\Contabilidad\Http\Controladores\PeriodosControlador;
use App\Dominios\Contabilidad\Http\Controladores\PolizasControlador;
use App\Dominios\Contabilidad\Http\Controladores\ReportesControlador;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use Illuminate\Support\Facades\Route;

/*
| API v1 — Contabilidad (libro mayor). Prefijo /api/v1/contabilidad, nombre api.v1.contabilidad.*
| Autenticación Sanctum; la empresa la fija el middleware de contexto (Organización/Seguridad).
| Cada acción verifica su permiso con App\Nucleo\Seguridad\Autorizador (ver Permisos.php).
| Operaciones de escritura financiera exigen cabecera Idempotency-Key.
*/
Route::middleware(['auth:sanctum', EstablecerContextoEmpresa::class])
    ->prefix('contabilidad')
    ->name('contabilidad.')
    ->group(function () {
        Route::get('cuentas', [CatalogoControlador::class, 'cuentas'])->name('cuentas.index');
        Route::post('cuentas', [CatalogoControlador::class, 'crearCuenta'])->name('cuentas.store');
        Route::patch('cuentas/{cuenta}', [CatalogoControlador::class, 'actualizarCuenta'])->name('cuentas.update');
        Route::post('catalogo/instalar-base', [CatalogoControlador::class, 'instalar'])->name('catalogo.instalar');
        Route::get('reglas', [CatalogoControlador::class, 'reglas'])->name('reglas.index');

        Route::get('polizas', [PolizasControlador::class, 'index'])->name('polizas.index');
        Route::post('polizas', [PolizasControlador::class, 'store'])->name('polizas.store');
        Route::get('polizas/{poliza}', [PolizasControlador::class, 'show'])->name('polizas.show');
        Route::delete('polizas/{poliza}', [PolizasControlador::class, 'destroy'])->name('polizas.destroy');
        Route::post('polizas/{poliza}/contabilizar', [PolizasControlador::class, 'contabilizar'])->name('polizas.contabilizar');
        Route::post('polizas/{poliza}/reversar', [PolizasControlador::class, 'reversar'])->name('polizas.reversar');

        Route::get('periodos', [PeriodosControlador::class, 'index'])->name('periodos.index');
        Route::post('periodos', [PeriodosControlador::class, 'abrir'])->name('periodos.abrir');
        Route::post('periodos/{periodo}/iniciar-cierre', [PeriodosControlador::class, 'iniciarCierre'])->name('periodos.iniciar_cierre');
        Route::post('periodos/{periodo}/cancelar-cierre', [PeriodosControlador::class, 'cancelarCierre'])->name('periodos.cancelar_cierre');
        Route::post('periodos/{periodo}/cerrar', [PeriodosControlador::class, 'cerrar'])->name('periodos.cerrar');
        Route::post('periodos/{periodo}/reabrir', [PeriodosControlador::class, 'reabrir'])->name('periodos.reabrir');

        Route::get('reportes/balanza', [ReportesControlador::class, 'balanza'])->name('reportes.balanza');
        Route::get('reportes/balanza/exportar', [ReportesControlador::class, 'exportarBalanza'])->name('reportes.balanza.exportar');
        Route::get('reportes/mayor', [ReportesControlador::class, 'mayor'])->name('reportes.mayor');
        Route::get('reportes/diario', [ReportesControlador::class, 'diario'])->name('reportes.diario');
        Route::get('reportes/estado-resultados', [ReportesControlador::class, 'estadoResultados'])->name('reportes.estado_resultados');
        Route::get('reportes/balance-general', [ReportesControlador::class, 'balanceGeneral'])->name('reportes.balance_general');
        Route::get('conciliacion/saldo-auxiliar', [ReportesControlador::class, 'saldoAuxiliar'])->name('conciliacion.saldo_auxiliar');
    });
