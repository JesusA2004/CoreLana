<?php

use App\Dominios\Pagos\Http\Controladores\ClienteControlador;
use App\Dominios\Pagos\Http\Controladores\DocumentosControlador;
use App\Dominios\Pagos\Http\Controladores\ImportacionesControlador;
use App\Dominios\Pagos\Http\Controladores\MediosControlador;
use App\Dominios\Pagos\Http\Controladores\PagosControlador;
use App\Dominios\Pagos\Http\Controladores\RecibosControlador;
use App\Dominios\Pagos\Http\Controladores\ReversosControlador;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use Illuminate\Support\Facades\Route;

/*
| API v1 — Pagos (/api/v1/pagos/..., nombre api.v1.pagos.*). Ver docs/pagos.md.
| Cada acción verifica su permiso (app/Dominios/Pagos/Permisos.php). Toda operación de dinero exige
| Idempotency-Key. La validación del QR del recibo es pública pero con URL firmada.
*/
Route::prefix('pagos')->name('pagos.')->group(function () {
    Route::get('validar-recibo/{empresa}/{recibo}', [RecibosControlador::class, 'validar'])
        ->whereUuid(['empresa', 'recibo'])->middleware(['signed', 'throttle:30,1'])->name('recibos.validar');

    Route::middleware(['auth:sanctum', EstablecerContextoEmpresa::class])->group(function () {
        Route::get('/', [PagosControlador::class, 'index'])->name('index');
        Route::post('caja', [PagosControlador::class, 'registrarCaja'])->name('caja');
        Route::post('campo', [PagosControlador::class, 'registrarCampo'])->name('campo');
        Route::post('bancarios', [PagosControlador::class, 'registrarBancario'])->name('bancarios');
        Route::post('simular', [PagosControlador::class, 'simular'])->name('simular');

        Route::get('medios', [MediosControlador::class, 'index'])->name('medios.index');
        Route::post('medios', [MediosControlador::class, 'store'])->name('medios.store');
        Route::patch('medios/{medio}', [MediosControlador::class, 'update'])->whereUuid('medio')->name('medios.update');

        Route::get('reversos', [ReversosControlador::class, 'index'])->name('reversos.index');
        Route::post('reversos/{reverso}/autorizar', [ReversosControlador::class, 'autorizarReverso'])->whereUuid('reverso')->name('reversos.autorizar');
        Route::post('reversos/{reverso}/rechazar', [ReversosControlador::class, 'rechazar'])->whereUuid('reverso')->name('reversos.rechazar');

        Route::get('recibos/{recibo}', [RecibosControlador::class, 'show'])->whereUuid('recibo')->name('recibos.show');
        Route::get('recibos/{recibo}/pdf', [RecibosControlador::class, 'pdf'])->whereUuid('recibo')->name('recibos.pdf');
        Route::post('recibos/{recibo}/reimpresiones', [RecibosControlador::class, 'reimprimir'])->whereUuid('recibo')->name('recibos.reimprimir');

        Route::get('creditos/{credito}/estado-cuenta', [DocumentosControlador::class, 'estadoCuenta'])->whereUuid('credito')->name('estado_cuenta');
        Route::get('creditos/{credito}/historial', [DocumentosControlador::class, 'historial'])->whereUuid('credito')->name('historial');
        Route::post('documentos/lotes', [DocumentosControlador::class, 'crearLote'])->name('lotes.store');
        Route::get('documentos/lotes/{lote}', [DocumentosControlador::class, 'verLote'])->whereUuid('lote')->name('lotes.show');
        Route::get('documentos/lotes/{lote}/descargar', [DocumentosControlador::class, 'descargarLote'])->whereUuid('lote')->name('lotes.descargar');

        Route::post('importaciones', [ImportacionesControlador::class, 'store'])->name('importaciones.store');
        Route::get('importaciones/{importacion}', [ImportacionesControlador::class, 'show'])->whereUuid('importacion')->name('importaciones.show');
        Route::post('importaciones/{importacion}/confirmar', [ImportacionesControlador::class, 'confirmar'])->whereUuid('importacion')->name('importaciones.confirmar');

        Route::prefix('cliente')->name('cliente.')->group(function () {
            Route::get('pagos', [ClienteControlador::class, 'pagos'])->name('pagos');
            Route::get('recibos/{recibo}', [ClienteControlador::class, 'recibo'])->whereUuid('recibo')->name('recibo');
            Route::get('recibos/{recibo}/pdf', [ClienteControlador::class, 'reciboPdf'])->whereUuid('recibo')->name('recibo_pdf');
            Route::get('creditos/{credito}/estado-cuenta', [ClienteControlador::class, 'estadoCuenta'])->whereUuid('credito')->name('estado_cuenta');
            Route::get('creditos/{credito}/historial', [ClienteControlador::class, 'historial'])->whereUuid('credito')->name('historial');
        });

        Route::get('{pago}', [PagosControlador::class, 'show'])->whereUuid('pago')->name('show');
        Route::get('{pago}/comprobante', [PagosControlador::class, 'comprobante'])->whereUuid('pago')->name('comprobante');
        Route::post('{pago}/aplicar', [PagosControlador::class, 'aplicarRevision'])->whereUuid('pago')->name('aplicar');
        Route::post('{pago}/reversos', [ReversosControlador::class, 'solicitar'])->whereUuid('pago')->name('reversos.solicitar');
    });
});
