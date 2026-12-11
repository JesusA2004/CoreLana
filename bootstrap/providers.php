<?php

use App\Dominios\Creditos\ProveedorCreditos;
use App\Dominios\Desembolsos\ProveedorDesembolsos;
use App\Dominios\Seguridad\ProveedorSeguridad;
use App\Providers\AppServiceProvider;
use App\Providers\FortifyServiceProvider;

return [
    AppServiceProvider::class,
    FortifyServiceProvider::class,
    ProveedorSeguridad::class,
    ProveedorCreditos::class,
    ProveedorDesembolsos::class,
];
