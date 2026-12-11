<?php

use App\Dominios\Auditoria\Http\Controladores\BitacoraControlador;
use App\Dominios\Auditoria\Http\Controladores\RetencionControlador;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use Illuminate\Support\Facades\Route;

/*
| API v1 — Auditoría (consulta de bitácora) y retención de datos de plataforma.
| Prefijo /api/v1/auditoria, nombre api.v1.auditoria.*. Solo lectura (la simulación de retención
| únicamente escribe su propio registro). Ver docs/auditoria.md y docs/retencion-datos.md.
*/
Route::middleware(['auth:sanctum', EstablecerContextoEmpresa::class])
    ->prefix('auditoria')
    ->name('auditoria.')
    ->group(function () {
        Route::get('bitacora', [BitacoraControlador::class, 'index'])->name('bitacora.index');
        Route::get('bitacora/{referencia}', [BitacoraControlador::class, 'show'])->name('bitacora.show');
        Route::get('entidades/{tipo}/{uuid}', [BitacoraControlador::class, 'entidad'])->name('entidades.historial');

        Route::get('retencion/registros', [RetencionControlador::class, 'registros'])->name('retencion.registros');
        Route::get('retencion/politicas', [RetencionControlador::class, 'politicas'])->name('retencion.politicas');
        Route::post('retencion/simular', [RetencionControlador::class, 'simular'])->name('retencion.simular');
    });
