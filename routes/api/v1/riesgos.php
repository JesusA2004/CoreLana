<?php

use App\Dominios\Riesgos\Http\Controladores\AlertasRiesgoControlador;
use App\Dominios\Riesgos\Http\Controladores\CoincidenciasControlador;
use App\Dominios\Riesgos\Http\Controladores\ConsultasBuroControlador;
use App\Dominios\Riesgos\Http\Controladores\EvaluacionesRiesgoControlador;
use App\Dominios\Riesgos\Http\Controladores\ListasControlControlador;
use App\Dominios\Riesgos\Http\Controladores\PoliticasRiesgoControlador;
use App\Dominios\Riesgos\Http\Controladores\ProveedoresBuroControlador;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use Illuminate\Support\Facades\Route;

/*
| API v1 — Riesgos y buró. Prefijo /api/v1/riesgos, nombre api.v1.riesgos.*.
| Cada acción verifica su permiso con Autorizador (App\Dominios\Riesgos\Permisos).
| La consulta a buró exige Idempotency-Key y consentimiento consulta_buro vigente.
*/
Route::middleware(['auth:sanctum', EstablecerContextoEmpresa::class])
    ->prefix('riesgos')
    ->name('riesgos.')
    ->group(function () {
        Route::get('proveedores-buro', [ProveedoresBuroControlador::class, 'proveedores'])->name('proveedores.index');
        Route::get('configuraciones-buro', [ProveedoresBuroControlador::class, 'index'])->name('configuraciones.index');
        Route::post('configuraciones-buro', [ProveedoresBuroControlador::class, 'store'])->name('configuraciones.store');
        Route::get('configuraciones-buro/{configuracion}', [ProveedoresBuroControlador::class, 'show'])->name('configuraciones.show');
        Route::patch('configuraciones-buro/{configuracion}', [ProveedoresBuroControlador::class, 'update'])->name('configuraciones.update');

        Route::get('consultas-buro', [ConsultasBuroControlador::class, 'index'])->name('consultas.index');
        Route::post('consultas-buro', [ConsultasBuroControlador::class, 'store'])->name('consultas.store');
        Route::get('consultas-buro/{consulta}', [ConsultasBuroControlador::class, 'show'])->name('consultas.show');
        Route::get('consultas-buro/{consulta}/reporte', [ConsultasBuroControlador::class, 'reporte'])->name('consultas.reporte');

        Route::get('politicas', [PoliticasRiesgoControlador::class, 'index'])->name('politicas.index');
        Route::post('politicas', [PoliticasRiesgoControlador::class, 'store'])->name('politicas.store');
        Route::get('politicas/{politica}', [PoliticasRiesgoControlador::class, 'show'])->name('politicas.show');
        Route::patch('politicas/{politica}', [PoliticasRiesgoControlador::class, 'update'])->name('politicas.update');
        Route::post('politicas/{politica}/publicar', [PoliticasRiesgoControlador::class, 'publicar'])->name('politicas.publicar');
        Route::post('politicas/{politica}/retirar', [PoliticasRiesgoControlador::class, 'retirar'])->name('politicas.retirar');
        Route::post('politicas/{politica}/nueva-version', [PoliticasRiesgoControlador::class, 'nuevaVersion'])->name('politicas.nueva_version');

        Route::post('evaluaciones', [EvaluacionesRiesgoControlador::class, 'store'])->name('evaluaciones.store');
        Route::get('evaluaciones/{evaluacion}', [EvaluacionesRiesgoControlador::class, 'show'])->name('evaluaciones.show');

        Route::get('alertas', [AlertasRiesgoControlador::class, 'index'])->name('alertas.index');
        Route::post('alertas/{alerta}/atender', [AlertasRiesgoControlador::class, 'atender'])->name('alertas.atender');

        Route::get('listas-control', [ListasControlControlador::class, 'index'])->name('listas.index');
        Route::post('listas-control', [ListasControlControlador::class, 'store'])->name('listas.store');
        Route::get('listas-control/{lista}', [ListasControlControlador::class, 'show'])->name('listas.show');
        Route::post('personas/{persona}/cribado', [ListasControlControlador::class, 'cribarPersona'])->name('listas.cribar_persona');

        Route::get('coincidencias', [CoincidenciasControlador::class, 'index'])->name('coincidencias.index');
        Route::get('coincidencias/{coincidencia}', [CoincidenciasControlador::class, 'show'])->name('coincidencias.show');
        Route::post('coincidencias/{coincidencia}/revisar', [CoincidenciasControlador::class, 'revisar'])->name('coincidencias.revisar');
    });
