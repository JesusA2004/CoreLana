<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API REST versionada  (/api/v1/...)
|--------------------------------------------------------------------------
| Cada dominio publica sus rutas en routes/api/v1/<dominio>.php.
| Contrato (ver docs/api.md): autenticación Sanctum por token de dispositivo,
| identificadores públicos UUID, montos como cadenas decimales, cabecera
| Idempotency-Key obligatoria en operaciones financieras, paginación por cursor.
*/

Route::prefix('v1')->name('api.v1.')->group(function () {
    foreach (glob(__DIR__.'/api/v1/*.php') ?: [] as $archivo) {
        require $archivo;
    }
});
