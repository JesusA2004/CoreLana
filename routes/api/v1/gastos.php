<?php

use App\Dominios\Gastos\Http\Controladores\CatalogosGastoControlador;
use App\Dominios\Gastos\Http\Controladores\GastosControlador;
use App\Dominios\Gastos\Http\Controladores\ProveedoresGastoControlador;
use App\Dominios\Gastos\Http\Controladores\RecurrentesControlador;
use App\Dominios\Gastos\Http\Controladores\ReportesGastosControlador;
use Illuminate\Support\Facades\Route;

/*
| API v1 — Gastos (egresos / OPEX). Prefijo /api/v1/gastos, nombre api.v1.gastos.*
| Sanctum + contexto de empresa (Seguridad). Cada acción verifica su permiso (app/Dominios/Gastos/Permisos.php).
| pagar y reversar exigen Idempotency-Key; montos como cadena decimal; identificadores públicos uuid.
*/
Route::middleware(['auth:sanctum'])
    ->prefix('gastos')
    ->name('gastos.')
    ->group(function () {
        Route::get('clasificaciones', [CatalogosGastoControlador::class, 'clasificaciones'])->name('clasificaciones.index');
        Route::post('clasificaciones', [CatalogosGastoControlador::class, 'crearClasificacion'])->name('clasificaciones.store');
        Route::patch('clasificaciones/{clasificacion}', [CatalogosGastoControlador::class, 'actualizarClasificacion'])->name('clasificaciones.update');

        Route::get('categorias', [CatalogosGastoControlador::class, 'categorias'])->name('categorias.index');
        Route::post('categorias', [CatalogosGastoControlador::class, 'crearCategoria'])->name('categorias.store');
        Route::patch('categorias/{categoria}', [CatalogosGastoControlador::class, 'actualizarCategoria'])->name('categorias.update');
        Route::post('categorias/{categoria}/desactivar', [CatalogosGastoControlador::class, 'desactivarCategoria'])->name('categorias.desactivar');
        Route::post('catalogo/instalar-base', [CatalogosGastoControlador::class, 'instalarBase'])->name('catalogo.instalar_base');

        Route::get('proveedores', [ProveedoresGastoControlador::class, 'index'])->name('proveedores.index');
        Route::post('proveedores', [ProveedoresGastoControlador::class, 'store'])->name('proveedores.store');
        Route::get('proveedores/{proveedor}', [ProveedoresGastoControlador::class, 'show'])->name('proveedores.show');
        Route::patch('proveedores/{proveedor}', [ProveedoresGastoControlador::class, 'update'])->name('proveedores.update');
        Route::post('proveedores/{proveedor}/desactivar', [ProveedoresGastoControlador::class, 'desactivar'])->name('proveedores.desactivar');

        Route::get('recurrentes', [RecurrentesControlador::class, 'index'])->name('recurrentes.index');
        Route::post('recurrentes', [RecurrentesControlador::class, 'store'])->name('recurrentes.store');
        Route::post('recurrentes/generar', [RecurrentesControlador::class, 'generar'])->name('recurrentes.generar');
        Route::put('recurrentes/{plantilla}', [RecurrentesControlador::class, 'update'])->name('recurrentes.update');
        Route::post('recurrentes/{plantilla}/desactivar', [RecurrentesControlador::class, 'desactivar'])->name('recurrentes.desactivar');

        Route::get('reportes/resumen', [ReportesGastosControlador::class, 'resumen'])->name('reportes.resumen');
        Route::get('reportes/exportacion-lendus', [ReportesGastosControlador::class, 'exportacionLendus'])->name('reportes.exportacion_lendus');
        Route::post('reportes/relacion-pdf', [ReportesGastosControlador::class, 'relacionPdf'])->name('reportes.relacion_pdf');

        Route::get('/', [GastosControlador::class, 'index'])->name('index');
        Route::post('/', [GastosControlador::class, 'store'])->name('store');
        Route::get('{gasto}', [GastosControlador::class, 'show'])->name('show')->whereUuid('gasto');
        Route::patch('{gasto}', [GastosControlador::class, 'update'])->name('update')->whereUuid('gasto');
        Route::post('{gasto}/solicitar', [GastosControlador::class, 'solicitar'])->name('solicitar')->whereUuid('gasto');
        Route::post('{gasto}/autorizar', [GastosControlador::class, 'autorizar'])->name('autorizar')->whereUuid('gasto');
        Route::post('{gasto}/rechazar', [GastosControlador::class, 'rechazar'])->name('rechazar')->whereUuid('gasto');
        Route::post('{gasto}/pagar', [GastosControlador::class, 'pagar'])->name('pagar')->whereUuid('gasto');
        Route::post('{gasto}/comprobar', [GastosControlador::class, 'comprobar'])->name('comprobar')->whereUuid('gasto');
        Route::post('{gasto}/cancelar', [GastosControlador::class, 'cancelar'])->name('cancelar')->whereUuid('gasto');
        Route::post('{gasto}/reversar', [GastosControlador::class, 'reversar'])->name('reversar')->whereUuid('gasto');
        Route::get('{gasto}/historial', [GastosControlador::class, 'historial'])->name('historial')->whereUuid('gasto');
        Route::get('{gasto}/comprobantes', [GastosControlador::class, 'comprobantes'])->name('comprobantes.index')->whereUuid('gasto');
        Route::post('{gasto}/comprobantes', [GastosControlador::class, 'subirComprobante'])->name('comprobantes.store')->whereUuid('gasto');
        Route::get('{gasto}/comprobantes/{comprobante}', [GastosControlador::class, 'descargarComprobante'])->name('comprobantes.show')->whereUuid(['gasto', 'comprobante']);
    });
