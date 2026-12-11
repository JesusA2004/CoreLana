<?php

use App\Dominios\Creditos\Http\Controladores\CarteraControlador;
use App\Dominios\Creditos\Http\Controladores\ClienteCreditosControlador;
use App\Dominios\Creditos\Http\Controladores\CreditosControlador;
use App\Dominios\Creditos\Http\Controladores\PoliticaCarteraControlador;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use Illuminate\Support\Facades\Route;

/*
| API v1 — Créditos (/api/v1/creditos/..., nombre api.v1.creditos.*). Ver docs/creditos.md §9.
| Cada acción verifica su permiso (Permisos.php) en el ámbito de la sucursal del crédito.
| Montos como cadena decimal; solo uuid públicos. Operaciones financieras con Idempotency-Key.
*/
Route::prefix('creditos')->name('creditos.')
    ->middleware(['auth:sanctum', EstablecerContextoEmpresa::class])
    ->group(function () {
        // App cliente (solo créditos propios).
        Route::get('mis-creditos', [ClienteCreditosControlador::class, 'index'])->name('cliente.index');
        Route::get('mis-creditos/{credito}', [ClienteCreditosControlador::class, 'show'])->whereUuid('credito')->name('cliente.show');
        Route::get('mis-creditos/{credito}/calendario', [ClienteCreditosControlador::class, 'calendario'])->whereUuid('credito')->name('cliente.calendario');
        Route::get('mis-creditos/{credito}/saldo', [ClienteCreditosControlador::class, 'saldo'])->whereUuid('credito')->name('cliente.saldo');
        Route::get('mis-creditos/{credito}/cuenta-deposito', [ClienteCreditosControlador::class, 'cuentaDeposito'])->whereUuid('credito')->name('cliente.cuenta_deposito');

        // Cartera y traspasos.
        Route::get('cartera/pendiente-traspaso', [CarteraControlador::class, 'pendienteTraspaso'])->name('cartera.pendiente');
        Route::get('traspasos', [CarteraControlador::class, 'index'])->name('traspasos.index');
        Route::post('traspasos', [CarteraControlador::class, 'store'])->name('traspasos.store');
        Route::get('traspasos/{traspaso}', [CarteraControlador::class, 'show'])->whereUuid('traspaso')->name('traspasos.show');
        Route::post('traspasos/{traspaso}/validar', [CarteraControlador::class, 'validar'])->whereUuid('traspaso')->name('traspasos.validar');
        Route::post('traspasos/{traspaso}/autorizar', [CarteraControlador::class, 'autorizarTraspaso'])->whereUuid('traspaso')->name('traspasos.autorizar');
        Route::post('traspasos/{traspaso}/ejecutar', [CarteraControlador::class, 'ejecutar'])->whereUuid('traspaso')->name('traspasos.ejecutar');
        Route::post('traspasos/{traspaso}/cancelar', [CarteraControlador::class, 'cancelar'])->whereUuid('traspaso')->name('traspasos.cancelar');

        // Política de cartera (días a vencida, uso del saldo a favor, pago sostenido) por empresa o producto.
        Route::get('politica-cartera', [PoliticaCarteraControlador::class, 'show'])->name('politica_cartera.show');
        Route::put('politica-cartera', [PoliticaCarteraControlador::class, 'update'])->name('politica_cartera.update');

        // Créditos.
        Route::get('/', [CreditosControlador::class, 'index'])->name('index');
        Route::get('{credito}', [CreditosControlador::class, 'show'])->whereUuid('credito')->name('show');
        Route::get('{credito}/calendario', [CreditosControlador::class, 'calendario'])->whereUuid('credito')->name('calendario');
        Route::get('{credito}/movimientos', [CreditosControlador::class, 'movimientos'])->whereUuid('credito')->name('movimientos');
        Route::get('{credito}/estado-cuenta', [CreditosControlador::class, 'estadoCuenta'])->whereUuid('credito')->name('estado_cuenta');
        Route::get('{credito}/cotizacion-liquidacion', [CreditosControlador::class, 'cotizacion'])->whereUuid('credito')->name('cotizacion');
        Route::post('{credito}/condonaciones', [CreditosControlador::class, 'condonar'])->whereUuid('credito')->name('condonaciones.store');
        Route::post('{credito}/cargos', [CreditosControlador::class, 'cargo'])->whereUuid('credito')->name('cargos.store');
        Route::post('{credito}/saldo-a-favor/aplicar', [PoliticaCarteraControlador::class, 'aplicarSaldoAFavor'])->whereUuid('credito')->name('saldo_favor.aplicar');
    });
