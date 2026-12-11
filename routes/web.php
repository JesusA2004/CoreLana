<?php

use Illuminate\Support\Facades\Route;

Route::inertia('/', 'Welcome')->name('home');

Route::middleware(['auth', 'verified'])->group(function () {
    Route::inertia('dashboard', 'Dashboard')->name('dashboard');
});

require __DIR__.'/settings.php';

/*
| Rutas web de cada dominio: routes/dominios/<dominio>.php
*/
foreach (glob(__DIR__.'/dominios/*.php') ?: [] as $archivo) {
    require $archivo;
}
