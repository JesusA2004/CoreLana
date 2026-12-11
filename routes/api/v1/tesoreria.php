<?php

use App\Dominios\Tesoreria\Http\Controladores\BancosControlador;
use App\Dominios\Tesoreria\Http\Controladores\ConciliacionControlador;
use App\Dominios\Tesoreria\Http\Controladores\ConfiguracionControlador;
use App\Dominios\Tesoreria\Http\Controladores\CuentasBancariasControlador;
use App\Dominios\Tesoreria\Http\Controladores\CuentasDepositoControlador;
use App\Dominios\Tesoreria\Http\Controladores\EstadosCuentaControlador;
use App\Dominios\Tesoreria\Http\Controladores\FondeosControlador;
use App\Dominios\Tesoreria\Http\Controladores\LayoutsControlador;
use App\Dominios\Tesoreria\Http\Controladores\MovimientosControlador;
use App\Dominios\Tesoreria\Http\Controladores\PosicionControlador;
use App\Dominios\Tesoreria\Http\Controladores\ReferenciasPagoControlador;
use App\Dominios\Tesoreria\Http\Controladores\RemesasControlador;
use Illuminate\Support\Facades\Route;

/*
| API v1 — Tesorería. Prefijo /api/v1/tesoreria, nombre api.v1.tesoreria.*
| Autenticación Sanctum; la empresa la fija el middleware de contexto (Seguridad).
| Cada acción verifica su permiso con App\Nucleo\Seguridad\Autorizador (ver Permisos.php).
| Operaciones financieras (importación, movimientos, conciliación manual, fondeos, remesas)
| exigen la cabecera Idempotency-Key. Identificadores públicos: uuid. Montos: cadenas decimales.
*/
Route::middleware(['auth:sanctum'])
    ->prefix('tesoreria')
    ->name('tesoreria.')
    ->group(function () {
        Route::get('configuracion', [ConfiguracionControlador::class, 'show'])->name('configuracion.show');
        Route::patch('configuracion', [ConfiguracionControlador::class, 'update'])->name('configuracion.update');

        Route::get('bancos', [BancosControlador::class, 'index'])->name('bancos.index');
        Route::post('bancos', [BancosControlador::class, 'store'])->name('bancos.store');
        Route::post('bancos/instalar-catalogo', [BancosControlador::class, 'instalarCatalogo'])->name('bancos.instalar_catalogo');
        Route::patch('bancos/{banco}', [BancosControlador::class, 'update'])->name('bancos.update');

        Route::get('cuentas-bancarias', [CuentasBancariasControlador::class, 'index'])->name('cuentas.index');
        Route::post('cuentas-bancarias', [CuentasBancariasControlador::class, 'store'])->name('cuentas.store');
        Route::get('cuentas-bancarias/{cuenta}', [CuentasBancariasControlador::class, 'show'])->name('cuentas.show');
        Route::patch('cuentas-bancarias/{cuenta}', [CuentasBancariasControlador::class, 'update'])->name('cuentas.update');
        Route::put('cuentas-bancarias/{cuenta}/integracion', [CuentasBancariasControlador::class, 'integracion'])->name('cuentas.integracion');
        Route::get('cuentas-bancarias/{cuenta}/saldo', [CuentasBancariasControlador::class, 'saldo'])->name('cuentas.saldo');

        Route::get('layouts', [LayoutsControlador::class, 'index'])->name('layouts.index');
        Route::post('layouts', [LayoutsControlador::class, 'store'])->name('layouts.store');
        Route::patch('layouts/{layout}', [LayoutsControlador::class, 'update'])->name('layouts.update');

        Route::get('estados-cuenta', [EstadosCuentaControlador::class, 'index'])->name('estados_cuenta.index');
        Route::post('estados-cuenta', [EstadosCuentaControlador::class, 'importar'])->name('estados_cuenta.importar');
        Route::get('estados-cuenta/{estadoCuenta}', [EstadosCuentaControlador::class, 'show'])->name('estados_cuenta.show');

        Route::get('movimientos', [MovimientosControlador::class, 'index'])->name('movimientos.index');
        Route::post('movimientos', [MovimientosControlador::class, 'store'])->name('movimientos.store');
        Route::get('movimientos/{movimiento}', [MovimientosControlador::class, 'show'])->name('movimientos.show');
        Route::post('movimientos/{movimiento}/reversar', [MovimientosControlador::class, 'reversar'])->name('movimientos.reversar');

        Route::get('conciliaciones', [ConciliacionControlador::class, 'index'])->name('conciliaciones.index');
        Route::get('conciliaciones/pendientes', [ConciliacionControlador::class, 'pendientes'])->name('conciliaciones.pendientes');
        Route::get('conciliaciones/excepciones', [ConciliacionControlador::class, 'excepciones'])->name('conciliaciones.excepciones');
        Route::post('conciliaciones/automatica', [ConciliacionControlador::class, 'ejecutar'])->name('conciliaciones.automatica');
        Route::post('conciliaciones/manual', [ConciliacionControlador::class, 'manual'])->name('conciliaciones.manual');
        Route::post('conciliaciones/{conciliacion}/deshacer', [ConciliacionControlador::class, 'deshacer'])->name('conciliaciones.deshacer');

        foreach (['fondeos' => FondeosControlador::class, 'remesas' => RemesasControlador::class] as $recurso => $controlador) {
            Route::get($recurso, [$controlador, 'index'])->name("{$recurso}.index");
            Route::post($recurso, [$controlador, 'store'])->name("{$recurso}.store");
            Route::get("{$recurso}/{traslado}", [$controlador, 'show'])->name("{$recurso}.show");
            Route::post("{$recurso}/{traslado}/autorizar", [$controlador, 'autorizarTraslado'])->name("{$recurso}.autorizar");
            Route::post("{$recurso}/{traslado}/enviar", [$controlador, 'enviar'])->name("{$recurso}.enviar");
            Route::post("{$recurso}/{traslado}/confirmar-recepcion", [$controlador, 'confirmarRecepcion'])->name("{$recurso}.confirmar_recepcion");
            Route::post("{$recurso}/{traslado}/rechazar", [$controlador, 'rechazar'])->name("{$recurso}.rechazar");
            Route::post("{$recurso}/{traslado}/cancelar", [$controlador, 'cancelar'])->name("{$recurso}.cancelar");
        }

        Route::get('cuentas-deposito', [CuentasDepositoControlador::class, 'index'])->name('cuentas_deposito.index');
        Route::post('cuentas-deposito', [CuentasDepositoControlador::class, 'store'])->name('cuentas_deposito.store');
        Route::post('cuentas-deposito/{configuracion}/cerrar', [CuentasDepositoControlador::class, 'cerrar'])->name('cuentas_deposito.cerrar');
        Route::get('cuenta-deposito', [CuentasDepositoControlador::class, 'resolver'])->name('cuenta_deposito.resolver');

        Route::post('referencias-pago/validar', [ReferenciasPagoControlador::class, 'validar'])->name('referencias.validar');

        Route::get('posicion', [PosicionControlador::class, 'posicion'])->name('posicion');
        Route::get('flujo', [PosicionControlador::class, 'flujo'])->name('flujo');
    });
