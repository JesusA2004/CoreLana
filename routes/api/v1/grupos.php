<?php

use App\Dominios\Grupos\Http\Controladores\GruposControlador;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use Illuminate\Support\Facades\Route;

/*
| API v1 — Grupos solidarios. Prefijo /api/v1/grupos, nombre api.v1.grupos.*
| Cada acción verifica su permiso con Autorizador en el ámbito del grupo (ver App\Dominios\Grupos\Permisos).
| Formar grupo, agregar integrante e iniciar ciclo exigen Idempotency-Key.
*/
Route::middleware(['auth:sanctum', EstablecerContextoEmpresa::class])
    ->prefix('grupos')
    ->name('grupos.')
    ->group(function () {
        Route::get('politicas', [GruposControlador::class, 'politicas'])->name('politicas.index');
        Route::put('politicas', [GruposControlador::class, 'guardarPolitica'])->name('politicas.guardar');

        Route::get('/', [GruposControlador::class, 'index'])->name('index');
        Route::post('/', [GruposControlador::class, 'store'])->name('store');
        Route::get('{grupo}', [GruposControlador::class, 'show'])->name('show');
        Route::patch('{grupo}', [GruposControlador::class, 'update'])->name('update');
        Route::post('{grupo}/estado', [GruposControlador::class, 'estado'])->name('estado');
        Route::get('{grupo}/elegibilidad', [GruposControlador::class, 'elegibilidad'])->name('elegibilidad');

        Route::get('{grupo}/integrantes', [GruposControlador::class, 'integrantes'])->name('integrantes.index');
        Route::post('{grupo}/integrantes', [GruposControlador::class, 'agregarIntegrante'])->name('integrantes.store');
        Route::post('{grupo}/integrantes/{integrante}/baja', [GruposControlador::class, 'quitarIntegrante'])->name('integrantes.baja');
        Route::post('{grupo}/integrantes/{integrante}/cargo', [GruposControlador::class, 'cambiarCargo'])->name('integrantes.cargo');

        Route::get('{grupo}/ciclos', [GruposControlador::class, 'ciclos'])->name('ciclos.index');
        Route::post('{grupo}/ciclos', [GruposControlador::class, 'iniciarCiclo'])->name('ciclos.store');
        Route::post('{grupo}/ciclos/{ciclo}/cerrar', [GruposControlador::class, 'cerrarCiclo'])->name('ciclos.cerrar');
    });
