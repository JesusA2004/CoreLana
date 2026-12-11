<?php

/*
 * Proceso hijo para ConcurrenciaCajaTest (conexión PostgreSQL independiente).
 *
 *   php hijo_concurrencia.php <modo> <empresa_id> <sesion_uuid> <usuario_id> <monto> <espera_ms>
 *
 * modo=retener : registra un ingreso_pago dentro de una transacción, imprime BLOQUEADO
 *                (ya tiene el FOR UPDATE de la sesión), espera <espera_ms> y confirma.
 * modo=intentar: espera <espera_ms>, intenta registrar e imprime OK/RECHAZADO y lo que esperó el lock.
 * modo=abrir   : <sesion_uuid> es el uuid de la CAJA; espera hasta el instante <espera_ms> (epoch ms)
 *                y abre una sesión con fondo 0. Imprime OK <uuid> o RECHAZADO <codigo>.
 * modo=cerrar  : espera hasta el instante <espera_ms> (epoch ms) y cierra la sesión con conteo 0.
 */

use App\Dominios\Caja\Datos\ConteoEfectivo;
use App\Dominios\Caja\Datos\DatosAperturaSesion;
use App\Dominios\Caja\Datos\DatosCierreSesion;
use App\Dominios\Caja\Datos\RegistroMovimientoCaja;
use App\Dominios\Caja\Enums\MedioCaja;
use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Servicios\ServicioCaja;
use App\Dominios\Caja\Servicios\ServicioSesionesCaja;
use App\Models\User;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Caja\Soporte\AutorizadorFalsoCaja;

$raiz = dirname(__DIR__, 4);
require $raiz.'/vendor/autoload.php';
$app = require $raiz.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

[, $modo, $empresaId, $sesionUuid, $usuarioId, $monto, $esperaMs] = $argv;

$salida = function (string $linea): void {
    fwrite(STDOUT, $linea."\n");
    fflush(STDOUT);
};

try {
    app()->instance(Autorizador::class, new AutorizadorFalsoCaja);
    app(ContextoEmpresa::class)->establecer((int) $empresaId);
    $usuario = User::query()->findOrFail((int) $usuarioId);
    $registro = fn () => app(ServicioCaja::class)->registrarMovimiento(new RegistroMovimientoCaja(
        $sesionUuid, TipoMovimientoCaja::IngresoPago, $monto, MedioCaja::Efectivo, $usuario,
        origenTipo: 'pago', origenUuid: (string) Str::uuid7(),
    ));

    if ($modo === 'abrir' || $modo === 'cerrar') {
        $objetivo = (int) $esperaMs;
        while ((int) floor(microtime(true) * 1000) < $objetivo) {
            usleep(1000);
        }
        try {
            $resultado = $modo === 'abrir'
                ? app(ServicioSesionesCaja::class)->abrir(new DatosAperturaSesion($sesionUuid, $usuario, ConteoEfectivo::vacio()))->uuid
                : app(ServicioSesionesCaja::class)->cerrar($sesionUuid, new DatosCierreSesion($usuario, ConteoEfectivo::vacio()))->uuid;
            $salida('OK '.$resultado);
        } catch (Throwable $e) {
            $salida('RECHAZADO '.(property_exists($e, 'codigo') ? $e->codigo : get_class($e).':'.$e->getMessage()));
        }
    } elseif ($modo === 'retener') {
        $movimiento = DB::transaction(function () use ($registro, $salida, $esperaMs) {
            $m = $registro();
            $salida('BLOQUEADO');
            usleep((int) $esperaMs * 1000);

            return $m;
        });
        $salida('OK '.$movimiento->uuid);
    } else {
        usleep((int) $esperaMs * 1000);
        $salida('INTENTANDO');
        $inicio = hrtime(true);
        try {
            $movimiento = DB::transaction($registro);
            $salida('OK '.$movimiento->uuid.' '.intdiv(hrtime(true) - $inicio, 1_000_000));
        } catch (Throwable $e) {
            $codigo = property_exists($e, 'codigo') ? $e->codigo : get_class($e);
            $salida('RECHAZADO '.$codigo.' '.intdiv(hrtime(true) - $inicio, 1_000_000));
        }
    }
} catch (Throwable $e) {
    $salida('ERROR '.get_class($e).': '.$e->getMessage());
    exit(1);
}
