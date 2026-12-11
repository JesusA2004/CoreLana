<?php

/*
 * Proceso hijo para ConcurrenciaCreditoTest (conexión PostgreSQL independiente).
 *
 *   php hijo_concurrencia.php <modo> <empresa_id> <credito_uuid> <monto> <fecha_valor> <espera_ms>
 *
 * modo=retener : aplica el pago dentro de una transacción, imprime BLOQUEADO (ya tiene el FOR UPDATE
 *                del crédito), espera <espera_ms> y confirma. Imprime OK <movimiento_uuid>.
 * modo=carrera : espera hasta el instante <espera_ms> (epoch ms) y aplica el pago.
 *                Imprime OK <movimiento_uuid> <ms_esperados> o ERROR <mensaje>.
 */

use App\Dominios\Creditos\Datos\DatosAplicacionPago;
use App\Dominios\Creditos\ProveedorCreditos;
use App\Dominios\Creditos\Servicios\ServicioCredito;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$raiz = dirname(__DIR__, 4);
require $raiz.'/vendor/autoload.php';
$app = require $raiz.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$app->register(ProveedorCreditos::class);

[, $modo, $empresaId, $creditoUuid, $monto, $fecha, $esperaMs] = $argv;

$salida = function (string $linea): void {
    fwrite(STDOUT, $linea."\n");
    fflush(STDOUT);
};

try {
    app(ContextoEmpresa::class)->establecer((int) $empresaId);
    $pagar = fn () => app(ServicioCredito::class)->aplicarPago(new DatosAplicacionPago($creditoUuid, $monto, $fecha, (string) Str::uuid7()));

    if ($modo === 'retener') {
        $r = DB::transaction(function () use ($pagar, $salida, $esperaMs) {
            $r = $pagar();
            $salida('BLOQUEADO');
            usleep((int) $esperaMs * 1000);

            return $r;
        });
        $salida('OK '.$r->movimientoUuid);
    } else {
        $objetivo = (int) $esperaMs;
        while ((int) floor(microtime(true) * 1000) < $objetivo) {
            usleep(1000);
        }
        $inicio = hrtime(true);
        $r = $pagar();
        $salida('OK '.$r->movimientoUuid.' '.intdiv(hrtime(true) - $inicio, 1_000_000));
    }
} catch (Throwable $e) {
    $salida('ERROR '.get_class($e).': '.str_replace("\n", ' ', $e->getMessage()));
}
