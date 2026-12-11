<?php

use App\Dominios\Desembolsos\Http\Controladores\DesembolsosControlador;
use App\Dominios\Desembolsos\Http\Controladores\DispersionControlador;
use App\Dominios\Desembolsos\Http\Controladores\SolicitudesDesembolsoControlador;
use Illuminate\Support\Facades\Route;

/*
| API v1 — Desembolsos. Prefijo /api/v1/desembolsos, nombre api.v1.desembolsos.*
| Sanctum + contexto de empresa (Seguridad). Cada acción verifica su permiso (app/Dominios/Desembolsos/Permisos.php)
| en el backend. Ejecuciones, layout e importación exigen Idempotency-Key; montos como cadena; solo uuid públicos.
*/
Route::middleware(['auth:sanctum'])
    ->prefix('desembolsos')
    ->name('desembolsos.')
    ->group(function () {
        Route::get('solicitudes', [SolicitudesDesembolsoControlador::class, 'index'])->name('solicitudes.index');
        Route::post('solicitudes', [SolicitudesDesembolsoControlador::class, 'store'])->name('solicitudes.store');
        Route::get('solicitudes/{solicitud}', [SolicitudesDesembolsoControlador::class, 'show'])->whereUuid('solicitud')->name('solicitudes.show');
        Route::patch('solicitudes/{solicitud}/entrega', [SolicitudesDesembolsoControlador::class, 'entrega'])->whereUuid('solicitud')->name('solicitudes.entrega');
        Route::post('solicitudes/{solicitud}/descuentos', [SolicitudesDesembolsoControlador::class, 'agregarDescuento'])->whereUuid('solicitud')->name('solicitudes.descuentos.store');
        Route::delete('solicitudes/{solicitud}/descuentos/{descuento}', [SolicitudesDesembolsoControlador::class, 'quitarDescuento'])->whereUuid(['solicitud', 'descuento'])->name('solicitudes.descuentos.destroy');
        Route::post('solicitudes/{solicitud}/autorizar', [SolicitudesDesembolsoControlador::class, 'autorizar'])->whereUuid('solicitud')->name('solicitudes.autorizar');
        Route::post('solicitudes/{solicitud}/recotizar', [SolicitudesDesembolsoControlador::class, 'recotizar'])->whereUuid('solicitud')->name('solicitudes.recotizar');
        Route::post('solicitudes/{solicitud}/cancelar', [SolicitudesDesembolsoControlador::class, 'cancelar'])->whereUuid('solicitud')->name('solicitudes.cancelar');
        Route::post('solicitudes/{solicitud}/ejecutar-efectivo', [SolicitudesDesembolsoControlador::class, 'ejecutarEfectivo'])->whereUuid('solicitud')->name('solicitudes.ejecutar_efectivo');
        Route::post('solicitudes/{solicitud}/ejecutar-spei', [SolicitudesDesembolsoControlador::class, 'ejecutarSpei'])->whereUuid('solicitud')->name('solicitudes.ejecutar_spei');
        Route::post('solicitudes/{solicitud}/ejecutar-documento', [SolicitudesDesembolsoControlador::class, 'ejecutarDocumento'])->whereUuid('solicitud')->name('solicitudes.ejecutar_documento');
        Route::post('solicitudes/{solicitud}/reintentar', [SolicitudesDesembolsoControlador::class, 'reintentar'])->whereUuid('solicitud')->name('solicitudes.reintentar');
        Route::post('solicitudes/{solicitud}/reaplicar', [SolicitudesDesembolsoControlador::class, 'reaplicar'])->whereUuid('solicitud')->name('solicitudes.reaplicar');

        Route::post('intentos/{intento}/confirmar', [DispersionControlador::class, 'confirmar'])->whereUuid('intento')->name('intentos.confirmar');
        Route::post('intentos/{intento}/consultar', [DispersionControlador::class, 'consultar'])->whereUuid('intento')->name('intentos.consultar');
        Route::post('layouts', [DispersionControlador::class, 'exportarLayout'])->name('layouts.store');
        Route::get('layouts/{lote}/descargar', [DispersionControlador::class, 'descargarLayout'])->whereUuid('lote')->name('layouts.descargar');
        Route::post('confirmaciones', [DispersionControlador::class, 'importarConfirmacion'])->name('confirmaciones.store');

        Route::get('campo', [DesembolsosControlador::class, 'campo'])->name('campo.index');
        Route::post('campo', [DesembolsosControlador::class, 'registrarCampo'])->name('campo.store');
        Route::post('colocacion/exportar', [DesembolsosControlador::class, 'exportarColocacion'])->name('colocacion.exportar');
        Route::post('reglas-contables/instalar', [DesembolsosControlador::class, 'instalarReglas'])->name('reglas_contables.instalar');

        Route::get('{desembolso}', [DesembolsosControlador::class, 'show'])->whereUuid('desembolso')->name('show');
        Route::get('{desembolso}/comprobante', [DesembolsosControlador::class, 'comprobante'])->whereUuid('desembolso')->name('comprobante');
        Route::get('{desembolso}/comprobante.pdf', [DesembolsosControlador::class, 'comprobantePdf'])->whereUuid('desembolso')->name('comprobante.pdf');
        Route::get('{desembolso}/tabla-amortizacion.pdf', [DesembolsosControlador::class, 'tablaAmortizacionPdf'])->whereUuid('desembolso')->name('tabla_amortizacion.pdf');
    });
