<?php

use App\Dominios\Seguridad\Http\Controladores\ControladorEmpresaActiva;
use Illuminate\Support\Facades\Route;

/*
| Rutas web de Seguridad. La UI se construye después; por ahora solo el selector de empresa.
*/

Route::middleware(['auth'])->group(function () {
    Route::post('empresa-activa', [ControladorEmpresaActiva::class, 'cambiar'])->name('seguridad.empresa_activa.cambiar');
});
