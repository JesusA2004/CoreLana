<?php

use App\Dominios\Rutas\Http\Controladores\AlertasControlador;
use App\Dominios\Rutas\Http\Controladores\CoberturasControlador;
use App\Dominios\Rutas\Http\Controladores\JornadasControlador;
use App\Dominios\Rutas\Http\Controladores\RotacionesControlador;
use App\Dominios\Rutas\Http\Controladores\RutasControlador;
use App\Dominios\Rutas\Http\Controladores\VisitasControlador;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use Illuminate\Support\Facades\Route;

/*
| API de Rutas y campo (/api/v1/rutas/...): rutas (/api/v1/rutas, /api/v1/rutas/{uuid}), coberturas,
| rotaciones, jornadas, rastreo, alertas, visitas y evidencias. Nombres api.v1.rutas.*.
| Todo autorizado con Autorizador + ámbito; recursos por uuid (whereUuid: no-uuid responde 404).
| Ver docs/rutas.md.
*/

Route::prefix('rutas')->name('rutas.')
    ->middleware(['auth:sanctum', EstablecerContextoEmpresa::class])
    ->group(function () {
        Route::get('/', [RutasControlador::class, 'index'])->name('index');
        Route::post('/', [RutasControlador::class, 'store'])->name('store');
        Route::get('mias', [RutasControlador::class, 'mias'])->name('mias');
        Route::get('{ruta}', [RutasControlador::class, 'show'])->whereUuid('ruta')->name('show');
        Route::patch('{ruta}', [RutasControlador::class, 'update'])->whereUuid('ruta')->name('update');
        Route::post('{ruta}/gestores', [RutasControlador::class, 'gestores'])->whereUuid('ruta')->name('gestores');
        Route::put('{ruta}/puntos', [RutasControlador::class, 'puntos'])->whereUuid('ruta')->name('puntos');
        Route::get('{ruta}/historial', [RutasControlador::class, 'historial'])->whereUuid('ruta')->name('historial');
        Route::get('{ruta}/gestor-vigente', [RutasControlador::class, 'gestorVigente'])->whereUuid('ruta')->name('gestor-vigente');
        Route::get('{ruta}/cobertura', [RutasControlador::class, 'cobertura'])->whereUuid('ruta')->name('cobertura');

        Route::get('coberturas', [CoberturasControlador::class, 'index'])->name('coberturas.index');
        Route::post('coberturas', [CoberturasControlador::class, 'store'])->name('coberturas.store');
        Route::get('coberturas/{cobertura}', [CoberturasControlador::class, 'show'])->whereUuid('cobertura')->name('coberturas.show');
        Route::post('coberturas/{cobertura}/autorizar', [CoberturasControlador::class, 'autorizarCobertura'])->whereUuid('cobertura')->name('coberturas.autorizar');
        Route::post('coberturas/{cobertura}/finalizar', [CoberturasControlador::class, 'finalizar'])->whereUuid('cobertura')->name('coberturas.finalizar');

        Route::get('rotaciones', [RotacionesControlador::class, 'index'])->name('rotaciones.index');
        Route::post('rotaciones', [RotacionesControlador::class, 'store'])->name('rotaciones.store');
        Route::get('rotaciones/{plan}', [RotacionesControlador::class, 'show'])->whereUuid('plan')->name('rotaciones.show');
        Route::post('rotaciones/{plan}/validar', [RotacionesControlador::class, 'validar'])->whereUuid('plan')->name('rotaciones.validar');
        Route::post('rotaciones/{plan}/autorizar', [RotacionesControlador::class, 'autorizarPlan'])->whereUuid('plan')->name('rotaciones.autorizar');
        Route::post('rotaciones/{plan}/cancelar', [RotacionesControlador::class, 'cancelar'])->whereUuid('plan')->name('rotaciones.cancelar');
        Route::post('rotaciones/{plan}/ejecutar', [RotacionesControlador::class, 'ejecutar'])->whereUuid('plan')->name('rotaciones.ejecutar');
        Route::get('rotaciones/{plan}/progreso', [RotacionesControlador::class, 'progreso'])->whereUuid('plan')->name('rotaciones.progreso');
        Route::get('colaboradores/historial-rutas', [RotacionesControlador::class, 'historialColaborador'])->name('colaboradores.historial-rutas');

        Route::get('jornadas', [JornadasControlador::class, 'index'])->name('jornadas.index');
        Route::post('jornadas', [JornadasControlador::class, 'iniciar'])->name('jornadas.iniciar');
        Route::get('jornadas/actual', [JornadasControlador::class, 'actual'])->name('jornadas.actual');
        Route::get('jornadas/en-vivo', [JornadasControlador::class, 'enVivo'])->name('jornadas.en-vivo');
        Route::get('jornadas/{jornada}', [JornadasControlador::class, 'show'])->whereUuid('jornada')->name('jornadas.show');
        Route::post('jornadas/{jornada}/cerrar', [JornadasControlador::class, 'cerrar'])->whereUuid('jornada')->name('jornadas.cerrar');
        Route::post('jornadas/{jornada}/puntos', [JornadasControlador::class, 'puntos'])->whereUuid('jornada')->middleware('throttle:30,1')->name('jornadas.puntos');
        Route::get('jornadas/{jornada}/recorrido', [JornadasControlador::class, 'recorrido'])->whereUuid('jornada')->name('jornadas.recorrido');

        Route::get('rastreo/estado', [JornadasControlador::class, 'estadoRastreo'])->name('rastreo.estado');
        Route::get('rastreo/aviso', [JornadasControlador::class, 'aviso'])->name('rastreo.aviso');
        Route::post('rastreo/aviso/aceptar', [JornadasControlador::class, 'aceptarAviso'])->middleware('throttle:20,1')->name('rastreo.aviso.aceptar');
        Route::post('rastreo/avisos', [JornadasControlador::class, 'publicarAviso'])->name('rastreo.avisos.publicar');

        Route::get('alertas', [AlertasControlador::class, 'index'])->name('alertas.index');
        Route::get('alertas/{alerta}', [AlertasControlador::class, 'show'])->whereUuid('alerta')->name('alertas.show');
        Route::post('alertas/{alerta}/atender', [AlertasControlador::class, 'atender'])->whereUuid('alerta')->name('alertas.atender');

        Route::get('visitas', [VisitasControlador::class, 'index'])->name('visitas.index');
        Route::post('visitas', [VisitasControlador::class, 'store'])->name('visitas.store');
        Route::post('visitas/planeadas', [VisitasControlador::class, 'planear'])->name('visitas.planear');
        Route::get('visitas/{visita}', [VisitasControlador::class, 'show'])->whereUuid('visita')->name('visitas.show');
        Route::post('visitas/{visita}/evidencias', [VisitasControlador::class, 'evidencia'])->whereUuid('visita')->name('visitas.evidencias');
        Route::get('evidencias/{evidencia}/url', [VisitasControlador::class, 'urlEvidencia'])->whereUuid('evidencia')->name('evidencias.url');
    });
