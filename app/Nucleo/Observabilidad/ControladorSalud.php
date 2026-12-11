<?php

namespace App\Nucleo\Observabilidad;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Throwable;

/**
 * Readiness check (/listo) usado por el balanceador y el script de despliegue.
 *
 * /up (Laravel) = el proceso vive (liveness).
 * /listo        = la instancia puede atender tráfico: PostgreSQL primario, caché y cola responden.
 * No expone detalles internos más allá del estado por componente.
 */
final class ControladorSalud
{
    public function __invoke(): JsonResponse
    {
        $componentes = [
            'base_datos' => $this->comprobar(function () {
                DB::connection()->getPdo();
                DB::selectOne('SELECT 1');
            }),
            'cache' => $this->comprobar(function () {
                $clave = 'salud:'.Str::random(8);
                Cache::put($clave, '1', 10);
                if (Cache::pull($clave) !== '1') {
                    throw new \RuntimeException('caché sin lectura');
                }
            }),
            'cola' => $this->comprobar(fn () => Queue::size('default')),
        ];

        $listo = ! in_array(false, $componentes, true);

        return response()->json([
            'estado' => $listo ? 'listo' : 'degradado',
            'instancia' => (string) config('corelana.instancia'),
            'componentes' => array_map(fn (bool $ok) => $ok ? 'ok' : 'falla', $componentes),
        ], $listo ? 200 : 503);
    }

    private function comprobar(callable $prueba): bool
    {
        try {
            $prueba();

            return true;
        } catch (Throwable) {
            return false;
        }
    }
}
