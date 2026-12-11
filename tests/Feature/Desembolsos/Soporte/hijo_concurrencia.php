<?php

/*
 * Proceso hijo para ConcurrenciaDesembolsoTest (conexión PostgreSQL independiente).
 *
 *   php hijo_concurrencia.php <modo> <empresa_id> <usuario_id> <solicitud_uuid> <espera_ms>
 *
 * Ejecuta el desembolso por cheque (ServicioDesembolsos::ejecutarDocumento) con su PROPIA Idempotency-Key.
 * modo=retener : dentro de una transacción externa, imprime BLOQUEADO (ya tiene el FOR UPDATE), espera
 *                <espera_ms> y confirma. Imprime OK <desembolso_uuid>.
 * modo=carrera : espera hasta el instante <espera_ms> (epoch ms) y ejecuta. Imprime OK <desembolso_uuid>.
 * Autorizador permisivo (la autorización se prueba en otras pruebas); sin proveedores reales.
 */

use App\Dominios\Creditos\ProveedorCreditos;
use App\Dominios\Desembolsos\Modelos\SolicitudDesembolso;
use App\Dominios\Desembolsos\ProveedorDesembolsos;
use App\Dominios\Desembolsos\Servicios\ServicioDesembolsos;
use App\Models\User;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$raiz = dirname(__DIR__, 4);
require $raiz.'/vendor/autoload.php';
$app = require $raiz.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
$app->register(ProveedorCreditos::class);
$app->register(ProveedorDesembolsos::class);
$app->instance(Autorizador::class, new class implements Autorizador
{
    public function verificar(User $usuario, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): void {}

    public function puede(User $usuario, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): bool
    {
        return true;
    }

    public function verificarAprobacion(User $aprobador, int $solicitanteId, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): void {}
});

[, $modo, $empresaId, $usuarioId, $solicitudUuid, $esperaMs] = $argv;

$salida = function (string $linea): void {
    fwrite(STDOUT, $linea."\n");
    fflush(STDOUT);
};

try {
    app(ContextoEmpresa::class)->establecer((int) $empresaId);
    $ejecutar = function () use ($usuarioId, $solicitudUuid) {
        $s = SolicitudDesembolso::query()->where('uuid', $solicitudUuid)->firstOrFail();

        return app(ServicioDesembolsos::class)->ejecutarDocumento($s, User::query()->findOrFail((int) $usuarioId), (string) Str::uuid7(), 'CHQ-CONC', '2026-01-15');
    };

    if ($modo === 'retener') {
        $r = DB::transaction(function () use ($ejecutar, $salida, $esperaMs) {
            $r = $ejecutar();
            $salida('BLOQUEADO');
            usleep((int) $esperaMs * 1000);

            return $r;
        });
        $salida('OK '.$r->desembolsoUuid);
    } else {
        $objetivo = (int) $esperaMs;
        while ((int) floor(microtime(true) * 1000) < $objetivo) {
            usleep(1000);
        }
        $r = $ejecutar();
        $salida('OK '.$r->desembolsoUuid);
    }
} catch (Throwable $e) {
    $salida('ERROR '.get_class($e).': '.str_replace("\n", ' ', $e->getMessage()));
}
