<?php

declare(strict_types=1);

namespace App\Nucleo\Api\Salud;

use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Throwable;

/**
 * GET /api/v1/salud — salud operativa para monitoreo (docs/operacion/observabilidad.md).
 *
 * Diferente de /up (liveness) y /listo (readiness del balanceador): aquí se mide atraso.
 *  - base_datos: SELECT 1 al primario y latencia.
 *  - colas: antigüedad del trabajo pendiente más viejo por cola (driver database) o tamaño (redis),
 *    y trabajos fallidos de las últimas 24 h.
 *  - outbox: eventos pendientes de publicar y antigüedad del más viejo.
 *  - scheduler: último latido (RegistrarLatidoScheduler escribe al arrancar cada tarea programada).
 *
 * Sin autenticación solo responde {estado}. El detalle exige un usuario Sanctum superadministrador
 * de plataforma (no se revelan colas, conteos ni versiones a terceros).
 * HTTP 503 si la base de datos falla; 200 con estado "degradado" si hay atrasos.
 */
final class ControladorSaludApi
{
    public const LLAVE_LATIDO_SCHEDULER = 'corelana:salud:scheduler_latido';

    /** Umbrales (segundos) a partir de los cuales el componente se reporta "atrasado". */
    public const UMBRAL_COLA = 300;

    public const UMBRAL_OUTBOX = 300;

    public const UMBRAL_SCHEDULER = 180;

    /** Colas a las que el código despacha hoy (onQueue en app/**; ver docker/supervisor/colas.conf). */
    private const COLAS = ['pagos', 'eventos', 'operaciones', 'devengos', 'sincronizacion', 'notificaciones', 'geolocalizacion', 'documentos', 'reportes', 'default'];

    public function __invoke(Request $request): JsonResponse
    {
        $componentes = [
            'base_datos' => $this->baseDatos(),
            'colas' => $this->colas(),
            'outbox' => $this->outbox(),
            'scheduler' => $this->scheduler(),
        ];

        $estados = array_column($componentes, 'estado');
        $estado = match (true) {
            $componentes['base_datos']['estado'] === 'falla' => 'falla',
            in_array('falla', $estados, true) || in_array('atrasado', $estados, true) => 'degradado',
            default => 'ok',
        };
        $http = $estado === 'falla' ? 503 : 200;

        $usuario = $request->user('sanctum');
        if (! $usuario instanceof User || ! $usuario->esSuperadministrador()) {
            return response()->json(['estado' => $estado], $http);
        }

        return response()->json([
            'estado' => $estado,
            'instancia' => (string) config('corelana.instancia'),
            'verificado_en' => CarbonImmutable::now()->toIso8601String(),
            'componentes' => $componentes,
        ], $http);
    }

    /**
     * @return array<string, mixed>
     */
    private function baseDatos(): array
    {
        try {
            $inicio = hrtime(true);
            DB::selectOne('SELECT 1');

            return ['estado' => 'ok', 'latencia_ms' => round((hrtime(true) - $inicio) / 1e6, 2)];
        } catch (Throwable) {
            return ['estado' => 'falla'];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function colas(): array
    {
        try {
            $conexion = (string) config('queue.default');
            $driver = (string) config("queue.connections.{$conexion}.driver");
            $detalle = ['conexion' => $conexion, 'driver' => $driver, 'colas' => []];
            $atraso = 0;

            if ($driver === 'database') {
                $tabla = (string) config("queue.connections.{$conexion}.table", 'jobs');
                $ahora = CarbonImmutable::now()->getTimestamp();
                $filas = DB::table($tabla)
                    ->selectRaw('queue, count(*) AS pendientes, min(available_at) AS mas_antiguo')
                    ->whereNull('reserved_at')
                    ->where('available_at', '<=', $ahora)
                    ->groupBy('queue')
                    ->get();
                foreach ($filas as $fila) {
                    $segundos = max(0, $ahora - (int) $fila->mas_antiguo);
                    $atraso = max($atraso, $segundos);
                    $detalle['colas'][(string) $fila->queue] = ['pendientes' => (int) $fila->pendientes, 'atraso_segundos' => $segundos];
                }
            } elseif ($driver === 'redis') {
                // Sin Horizon solo hay tamaño; con Horizon instalado usar su WaitTimeCalculator / métricas.
                foreach (self::COLAS as $cola) {
                    $detalle['colas'][$cola] = ['pendientes' => Queue::connection($conexion)->size($cola)];
                }
            }

            $detalle['fallidos_24h'] = DB::table('failed_jobs')->where('failed_at', '>=', CarbonImmutable::now()->subDay())->count();
            $detalle['atraso_maximo_segundos'] = $atraso;

            return ['estado' => $atraso > self::UMBRAL_COLA ? 'atrasado' : 'ok'] + $detalle;
        } catch (Throwable) {
            return ['estado' => 'falla'];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function outbox(): array
    {
        try {
            $pendientes = (int) DB::selectOne('SELECT count(*) AS total FROM (SELECT 1 FROM eventos_outbox WHERE publicado_en IS NULL LIMIT 100000) t')->total;
            $masAntiguo = DB::selectOne('SELECT ocurrido_en FROM eventos_outbox WHERE publicado_en IS NULL ORDER BY id LIMIT 1');
            $segundos = $masAntiguo === null ? 0 : max(0, CarbonImmutable::now()->getTimestamp() - CarbonImmutable::parse((string) $masAntiguo->ocurrido_en)->getTimestamp());

            return [
                'estado' => $segundos > self::UMBRAL_OUTBOX ? 'atrasado' : 'ok',
                'pendientes' => $pendientes,
                'atraso_segundos' => $segundos,
            ];
        } catch (Throwable) {
            return ['estado' => 'falla'];
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function scheduler(): array
    {
        try {
            $latido = Cache::get(self::LLAVE_LATIDO_SCHEDULER);
            if (! is_string($latido)) {
                return ['estado' => 'sin_datos', 'ultimo_latido' => null];
            }
            $segundos = max(0, CarbonImmutable::now()->getTimestamp() - CarbonImmutable::parse($latido)->getTimestamp());

            return [
                'estado' => $segundos > self::UMBRAL_SCHEDULER ? 'atrasado' : 'ok',
                'ultimo_latido' => $latido,
                'segundos_desde_latido' => $segundos,
            ];
        } catch (Throwable) {
            return ['estado' => 'falla'];
        }
    }
}
