<?php

use App\Nucleo\Api\Salud\ControladorSaludApi;
use Illuminate\Support\Facades\Route;

/*
| API v1 — Salud operativa (/api/v1/salud, nombre api.v1.salud). Ver docs/operacion/observabilidad.md.
| Pública solo con {estado}; el detalle (colas, outbox, scheduler) exige superadministrador (Sanctum).
*/
Route::get('salud', ControladorSaludApi::class)->middleware('throttle:60,1')->name('salud');
