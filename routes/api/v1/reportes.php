<?php

use App\Dominios\Reportes\Http\Controladores\CalendariosControlador;
use App\Dominios\Reportes\Http\Controladores\CortesControlador;
use App\Dominios\Reportes\Http\Controladores\DescargasControlador;
use App\Dominios\Reportes\Http\Controladores\EquivalenciasControlador;
use App\Dominios\Reportes\Http\Controladores\KpiControlador;
use App\Dominios\Reportes\Http\Controladores\SolicitudesControlador;
use App\Dominios\Reportes\Http\Controladores\TableroControlador;
use App\Dominios\Reportes\Http\Controladores\TiposControlador;
use App\Dominios\Reportes\Http\Controladores\VistasControlador;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use Illuminate\Support\Facades\Route;

/*
| API v1 — Cortes y reportes (/api/v1/reportes/..., nombre api.v1.reportes.*). Ver docs/reportes.md y docs/cortes.md.
| Toda acción verifica su permiso (Permisos.php). Los reportes se generan en cola: POST solicitudes → 202.
*/
Route::prefix('reportes')->name('reportes.')->group(function () {
    // Descarga con URL firmada temporal (sin sesión: la firma es la autorización, emitida tras verificar permiso).
    Route::get('descargas/{solicitud}', [DescargasControlador::class, 'archivo'])
        ->whereUuid('solicitud')->middleware(['signed', 'throttle:30,1'])->name('descargas.archivo');

    Route::middleware(['auth:sanctum', EstablecerContextoEmpresa::class])->group(function () {
        Route::get('calendarios', [CalendariosControlador::class, 'index'])->name('calendarios.index');
        Route::post('calendarios', [CalendariosControlador::class, 'store'])->name('calendarios.store');
        Route::post('calendarios/vista-previa', [CalendariosControlador::class, 'vistaPrevia'])->name('calendarios.vista_previa');
        Route::patch('calendarios/{calendario}', [CalendariosControlador::class, 'update'])->whereUuid('calendario')->name('calendarios.update');
        Route::post('calendarios/{calendario}/generar', [CalendariosControlador::class, 'generar'])->whereUuid('calendario')->name('calendarios.generar');
        Route::get('calendarios/{calendario}/periodos', [CalendariosControlador::class, 'periodos'])->whereUuid('calendario')->name('calendarios.periodos');
        Route::post('calendarios/{calendario}/periodos/{clave}/cerrar', [CalendariosControlador::class, 'cerrarPeriodo'])->whereUuid('calendario')->name('calendarios.cerrar_periodo');

        // Tablero de inicio: indicadores en vivo por ámbito (caché corta por empresa + ámbito).
        Route::get('tablero', [TableroControlador::class, 'indicadores'])->middleware('throttle:60,1')->name('tablero');

        Route::get('cortes', [CortesControlador::class, 'index'])->name('cortes.index');
        Route::post('cortes/cerrar', [CortesControlador::class, 'cerrar'])->name('cortes.cerrar');
        Route::get('cortes/{corte}', [CortesControlador::class, 'show'])->whereUuid('corte')->name('cortes.show');
        Route::get('cortes/{corte}/agregados', [CortesControlador::class, 'agregados'])->whereUuid('corte')->name('cortes.agregados');

        Route::get('kpi', [KpiControlador::class, 'index'])->name('kpi.index');
        Route::post('kpi', [KpiControlador::class, 'store'])->name('kpi.store');
        Route::post('kpi/instalar-base', [KpiControlador::class, 'instalarBase'])->name('kpi.instalar_base');
        Route::get('kpi/{kpi}', [KpiControlador::class, 'show'])->whereUuid('kpi')->name('kpi.show');
        Route::patch('kpi/{kpi}', [KpiControlador::class, 'update'])->whereUuid('kpi')->name('kpi.update');
        Route::post('kpi/{kpi}/publicar', [KpiControlador::class, 'publicar'])->whereUuid('kpi')->name('kpi.publicar');
        Route::post('kpi/{kpi}/retirar', [KpiControlador::class, 'retirar'])->whereUuid('kpi')->name('kpi.retirar');

        Route::get('equivalencias', [EquivalenciasControlador::class, 'index'])->name('equivalencias.index');
        Route::post('equivalencias', [EquivalenciasControlador::class, 'store'])->name('equivalencias.store');
        Route::patch('equivalencias/{equivalencia}', [EquivalenciasControlador::class, 'update'])->whereUuid('equivalencia')->name('equivalencias.update');

        Route::get('tipos', [TiposControlador::class, 'index'])->name('tipos.index');
        Route::get('tipos/{tipo}', [TiposControlador::class, 'show'])->name('tipos.show');

        Route::get('vistas', [VistasControlador::class, 'index'])->name('vistas.index');
        Route::post('vistas', [VistasControlador::class, 'store'])->name('vistas.store');
        Route::get('vistas/{vista}', [VistasControlador::class, 'show'])->whereUuid('vista')->name('vistas.show');
        Route::patch('vistas/{vista}', [VistasControlador::class, 'update'])->whereUuid('vista')->name('vistas.update');

        Route::get('solicitudes', [SolicitudesControlador::class, 'index'])->name('solicitudes.index');
        Route::post('solicitudes', [SolicitudesControlador::class, 'store'])->middleware('throttle:20,1')->name('solicitudes.store');
        Route::get('solicitudes/{solicitud}', [SolicitudesControlador::class, 'show'])->whereUuid('solicitud')->name('solicitudes.show');
        Route::get('solicitudes/{solicitud}/progreso', [SolicitudesControlador::class, 'progreso'])->whereUuid('solicitud')->name('solicitudes.progreso');
        Route::post('solicitudes/{solicitud}/cancelar', [SolicitudesControlador::class, 'cancelar'])->whereUuid('solicitud')->name('solicitudes.cancelar');
        Route::post('solicitudes/{solicitud}/enlace', [SolicitudesControlador::class, 'enlace'])->whereUuid('solicitud')->name('solicitudes.enlace');
    });
});

// Búsqueda global (paleta de comandos): /api/v1/busqueda?q=, nombre api.v1.busqueda.
Route::middleware(['auth:sanctum', EstablecerContextoEmpresa::class, 'throttle:120,1'])
    ->get('busqueda', [TableroControlador::class, 'buscar'])->name('busqueda');
