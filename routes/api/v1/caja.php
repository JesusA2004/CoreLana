<?php

use App\Dominios\Caja\Http\Controladores\AsignacionesControlador;
use App\Dominios\Caja\Http\Controladores\BovedasControlador;
use App\Dominios\Caja\Http\Controladores\CajasControlador;
use App\Dominios\Caja\Http\Controladores\ComprobantesControlador;
use App\Dominios\Caja\Http\Controladores\DiferenciasControlador;
use App\Dominios\Caja\Http\Controladores\EntregasControlador;
use App\Dominios\Caja\Http\Controladores\MovimientosControlador;
use App\Dominios\Caja\Http\Controladores\SesionesControlador;
use App\Dominios\Caja\Http\Controladores\TransferenciasControlador;
use App\Dominios\Seguridad\Http\Middleware\EstablecerContextoEmpresa;
use Illuminate\Support\Facades\Route;

/*
| API v1 — Caja (/api/v1/caja/..., nombre api.v1.caja.*). Ver docs/caja.md §9.
| Cada acción verifica su permiso (Permisos.php) con Autorizador en el ámbito de la caja.
| Toda operación de dinero exige Idempotency-Key; las autorizaciones de supervisor viajan en
| X-Autorizacion-Supervisor (token del supervisor).
*/
Route::prefix('caja')->name('caja.')
    ->middleware(['auth:sanctum', EstablecerContextoEmpresa::class])
    ->group(function () {
        Route::get('cajas', [CajasControlador::class, 'index'])->name('cajas.index');
        Route::post('cajas', [CajasControlador::class, 'store'])->name('cajas.store');
        Route::get('cajas/{caja}', [CajasControlador::class, 'show'])->whereUuid('caja')->name('cajas.show');
        Route::patch('cajas/{caja}', [CajasControlador::class, 'update'])->whereUuid('caja')->name('cajas.update');
        Route::post('cajas/{caja}/estado', [CajasControlador::class, 'estado'])->whereUuid('caja')->name('cajas.estado');
        Route::put('cajas/{caja}/dispositivos', [CajasControlador::class, 'dispositivos'])->whereUuid('caja')->name('cajas.dispositivos');
        Route::post('cajas/{caja}/sesiones', [SesionesControlador::class, 'abrir'])->whereUuid('caja')->name('sesiones.abrir');

        Route::get('cajas/{caja}/coordinadoras', [EntregasControlador::class, 'coordinadoras'])->whereUuid('caja')->name('cajas.coordinadoras');
        Route::get('cajas/{caja}/asignaciones', [AsignacionesControlador::class, 'index'])->whereUuid('caja')->name('asignaciones.index');
        Route::post('cajas/{caja}/asignaciones', [AsignacionesControlador::class, 'store'])->whereUuid('caja')->name('asignaciones.store');
        Route::post('asignaciones/{asignacion}/finalizar', [AsignacionesControlador::class, 'finalizar'])->whereUuid('asignacion')->name('asignaciones.finalizar');
        Route::get('mi-caja', [AsignacionesControlador::class, 'mia'])->name('mi_caja');

        Route::get('bovedas', [BovedasControlador::class, 'index'])->name('bovedas.index');
        Route::get('bovedas/exportar', [BovedasControlador::class, 'exportar'])->name('bovedas.exportar');

        Route::get('entregas', [EntregasControlador::class, 'index'])->name('entregas.index');
        Route::get('entregas/exportar', [EntregasControlador::class, 'exportar'])->name('entregas.exportar');
        Route::get('entregas/{entrega}', [EntregasControlador::class, 'show'])->whereUuid('entrega')->name('entregas.show');
        Route::get('entregas/{entrega}/pdf', [EntregasControlador::class, 'pdf'])->whereUuid('entrega')->name('entregas.pdf');
        Route::post('entregas/{entrega}/recibir', [EntregasControlador::class, 'recibir'])->whereUuid('entrega')->name('entregas.recibir');
        Route::post('entregas/{entrega}/rechazar', [EntregasControlador::class, 'rechazar'])->whereUuid('entrega')->name('entregas.rechazar');
        Route::post('entregas/{entrega}/depositar', [EntregasControlador::class, 'depositar'])->whereUuid('entrega')->name('entregas.depositar');
        Route::post('entregas/{entrega}/trasladar', [EntregasControlador::class, 'trasladar'])->whereUuid('entrega')->name('entregas.trasladar');
        Route::post('sesiones/{sesion}/entregas', [EntregasControlador::class, 'registrar'])->whereUuid('sesion')->name('sesiones.entregas');

        Route::get('denominaciones', [CajasControlador::class, 'denominaciones'])->name('denominaciones.index');
        Route::post('denominaciones/instalar-base', [CajasControlador::class, 'instalarDenominaciones'])->name('denominaciones.instalar');
        Route::post('reglas-contables/instalar', [CajasControlador::class, 'instalarReglasContables'])->name('reglas_contables.instalar');

        Route::get('sesiones', [SesionesControlador::class, 'index'])->name('sesiones.index');
        Route::get('sesiones/{sesion}', [SesionesControlador::class, 'show'])->whereUuid('sesion')->name('sesiones.show');
        Route::get('sesiones/{sesion}/movimientos', [SesionesControlador::class, 'movimientos'])->whereUuid('sesion')->name('sesiones.movimientos');
        Route::get('sesiones/{sesion}/comprobantes', [SesionesControlador::class, 'comprobantes'])->whereUuid('sesion')->name('sesiones.comprobantes');
        Route::post('sesiones/{sesion}/ingresos', [MovimientosControlador::class, 'ingreso'])->whereUuid('sesion')->name('sesiones.ingresos');
        Route::post('sesiones/{sesion}/egresos', [MovimientosControlador::class, 'egreso'])->whereUuid('sesion')->name('sesiones.egresos');
        Route::post('sesiones/{sesion}/transferencias', [TransferenciasControlador::class, 'enviar'])->whereUuid('sesion')->name('sesiones.transferencias');
        Route::post('sesiones/{sesion}/arqueos', [SesionesControlador::class, 'arqueo'])->whereUuid('sesion')->name('sesiones.arqueos');
        Route::post('sesiones/{sesion}/cortes-parciales', [SesionesControlador::class, 'cortarParcial'])->whereUuid('sesion')->name('sesiones.cortes_parciales');
        Route::post('sesiones/{sesion}/diferencias', [DiferenciasControlador::class, 'registrar'])->whereUuid('sesion')->name('sesiones.diferencias');
        Route::post('sesiones/{sesion}/iniciar-corte', [SesionesControlador::class, 'iniciarCorte'])->whereUuid('sesion')->name('sesiones.iniciar_corte');
        Route::post('sesiones/{sesion}/reanudar', [SesionesControlador::class, 'reanudar'])->whereUuid('sesion')->name('sesiones.reanudar');
        Route::post('sesiones/{sesion}/cerrar', [SesionesControlador::class, 'cerrar'])->whereUuid('sesion')->name('sesiones.cerrar');
        Route::post('sesiones/{sesion}/cancelar', [SesionesControlador::class, 'cancelar'])->whereUuid('sesion')->name('sesiones.cancelar');

        Route::post('movimientos/{movimiento}/reversar', [MovimientosControlador::class, 'reversar'])->whereUuid('movimiento')->name('movimientos.reversar');

        Route::get('transferencias', [TransferenciasControlador::class, 'index'])->name('transferencias.index');
        Route::get('transferencias/{transferencia}', [TransferenciasControlador::class, 'show'])->whereUuid('transferencia')->name('transferencias.show');
        Route::post('transferencias/{transferencia}/recibir', [TransferenciasControlador::class, 'recibir'])->whereUuid('transferencia')->name('transferencias.recibir');
        Route::post('transferencias/{transferencia}/rechazar', [TransferenciasControlador::class, 'rechazar'])->whereUuid('transferencia')->name('transferencias.rechazar');

        Route::get('diferencias', [DiferenciasControlador::class, 'index'])->name('diferencias.index');
        Route::post('diferencias/{diferencia}/justificar', [DiferenciasControlador::class, 'justificar'])->whereUuid('diferencia')->name('diferencias.justificar');
        Route::post('diferencias/{diferencia}/autorizar', [DiferenciasControlador::class, 'autorizarDiferencia'])->whereUuid('diferencia')->name('diferencias.autorizar');

        Route::get('comprobantes/{comprobante}', [ComprobantesControlador::class, 'show'])->whereUuid('comprobante')->name('comprobantes.show');
        Route::get('comprobantes/{comprobante}/pdf', [ComprobantesControlador::class, 'pdf'])->whereUuid('comprobante')->name('comprobantes.pdf');
        Route::post('comprobantes/{comprobante}/reimprimir', [ComprobantesControlador::class, 'reimprimir'])->whereUuid('comprobante')->name('comprobantes.reimprimir');
    });
