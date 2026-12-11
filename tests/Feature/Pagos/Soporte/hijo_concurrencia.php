<?php

/*
 * Proceso hijo para ConcurrenciaPagosTest (conexión PostgreSQL independiente).
 *
 *   php hijo_concurrencia.php <empresa_id> <credito_uuid> <monto> <origen_uuid> <instante_ms>
 *
 * Espera hasta el instante (epoch ms) y registra un pago de nómina (sin caja) con el origen dado.
 * Imprime OK <pago_uuid> <estado> <repetido 0|1> o ERROR <mensaje>.
 */

use App\Dominios\Creditos\ProveedorCreditos;
use App\Dominios\Pagos\Datos\SolicitudPago;
use App\Dominios\Pagos\Enums\CanalPago;
use App\Dominios\Pagos\Servicios\ServicioPagos;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Contracts\Console\Kernel;

$raiz = dirname(__DIR__, 4);
require $raiz.'/vendor/autoload.php';
$app = require $raiz.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$app->register(ProveedorCreditos::class);

[, $empresaId, $creditoUuid, $monto, $origen, $instante] = $argv;

$salida = function (string $linea): void {
    fwrite(STDOUT, $linea."\n");
    fflush(STDOUT);
};

try {
    app(ContextoEmpresa::class)->establecer((int) $empresaId);
    while ((int) floor(microtime(true) * 1000) < (int) $instante) {
        usleep(500);
    }
    $r = app(ServicioPagos::class)->registrar(new SolicitudPago(
        canal: CanalPago::Nomina, monto: $monto, fechaValor: '2026-02-15', medioCodigo: 'descuento_nomina', operador: null,
        creditoUuid: $creditoUuid, origenOfflineUuid: $origen,
    ));
    $salida('OK '.$r->pago->uuid.' '.$r->estado.' '.($r->repetido ? '1' : '0'));
} catch (Throwable $e) {
    $salida('ERROR '.get_class($e).': '.str_replace("\n", ' ', $e->getMessage()));
}
