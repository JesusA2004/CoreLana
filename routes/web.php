<?php

use Illuminate\Support\Facades\Route;

// Sin página de bienvenida pública: la raíz lleva al tablero (o al acceso si no hay sesión).
Route::redirect('/', '/inicio')->name('home');
Route::middleware(['auth'])->group(function () {
    Route::redirect('dashboard', '/inicio')->name('dashboard');
});

require __DIR__.'/settings.php';

/*
| Rutas web de cada dominio: routes/dominios/<dominio>.php
*/
foreach (glob(__DIR__.'/dominios/*.php') ?: [] as $archivo) {
    require $archivo;
}
