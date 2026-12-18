<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Servicios;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Particiones mensuales de puntos_rastreo (PARTITION BY RANGE (capturado_en)).
 *
 * crear(): mes actual + N meses. Si la partición DEFAULT ya tiene filas del rango (p. ej. puntos offline
 * sincronizados antes de existir la partición), las MUEVE en la misma transacción: crea la tabla, copia
 * las filas, las borra de DEFAULT y la adjunta (ATTACH valida que DEFAULT ya no tenga filas del rango).
 *
 * depurar(): minimización de datos. Elimina (DETACH + DROP) las particiones cuyo mes terminó hace más
 * de N meses y borra de DEFAULT las filas igual de antiguas. Las alertas y visitas conservan su propia
 * copia de la ubicación (no dependen de puntos_rastreo).
 */
final class ParticionesRastreo
{
    private const PREFIJO = 'puntos_rastreo_';

    /**
     * @return list<string> particiones creadas
     */
    public function crear(int $mesesFuturos, ?CarbonImmutable $hoy = null): array
    {
        $inicio = ($hoy ?? CarbonImmutable::now())->utc()->startOfMonth();
        $creadas = [];

        for ($i = 0; $i <= $mesesFuturos; $i++) {
            $desde = $inicio->addMonths($i);
            $hasta = $desde->addMonth();
            $nombre = self::PREFIJO.$desde->format('Y_m');

            if (DB::selectOne('SELECT to_regclass(?) AS t', [$nombre])->t !== null) {
                continue;
            }

            DB::transaction(function () use ($nombre, $desde, $hasta): void {
                $a = $desde->format('Y-m-d H:i:sP');
                $b = $hasta->format('Y-m-d H:i:sP');

                DB::statement("CREATE TABLE {$nombre} (LIKE puntos_rastreo INCLUDING DEFAULTS INCLUDING CONSTRAINTS)");
                DB::statement("INSERT INTO {$nombre} SELECT * FROM puntos_rastreo_default WHERE capturado_en >= ? AND capturado_en < ?", [$a, $b]);
                DB::statement('DELETE FROM puntos_rastreo_default WHERE capturado_en >= ? AND capturado_en < ?', [$a, $b]);
                DB::statement("ALTER TABLE puntos_rastreo ATTACH PARTITION {$nombre} FOR VALUES FROM ('{$a}') TO ('{$b}')");
            });

            $creadas[] = $nombre;
        }

        return $creadas;
    }

    /**
     * @return list<string> particiones eliminadas
     */
    public function depurar(int $mesesRetencion, ?CarbonImmutable $hoy = null): array
    {
        $limite = ($hoy ?? CarbonImmutable::now())->utc()->startOfMonth()->subMonths(max(1, $mesesRetencion));
        $eliminadas = [];

        $particiones = DB::select(
            "SELECT c.relname AS nombre FROM pg_inherits i
               JOIN pg_class c ON c.oid = i.inhrelid JOIN pg_class p ON p.oid = i.inhparent
              WHERE p.relname = 'puntos_rastreo' AND c.relname ~ '^puntos_rastreo_[0-9]{4}_[0-9]{2}$' ORDER BY c.relname"
        );

        foreach ($particiones as $fila) {
            $nombre = (string) $fila->nombre;
            $mes = CarbonImmutable::createFromFormat('Y_m_d H:i:s', substr($nombre, strlen(self::PREFIJO)).'_01 00:00:00', 'UTC');

            if ($mes === null || $mes->addMonth()->greaterThan($limite)) {
                continue;
            }

            DB::transaction(function () use ($nombre): void {
                DB::statement("ALTER TABLE puntos_rastreo DETACH PARTITION {$nombre}");
                DB::statement("DROP TABLE {$nombre}");
            });
            $eliminadas[] = $nombre;
        }

        DB::delete('DELETE FROM puntos_rastreo_default WHERE capturado_en < ?', [$limite->format('Y-m-d H:i:sP')]);

        return $eliminadas;
    }

    /**
     * Retención de la última posición conocida (privacidad): se borra la de jornadas cerradas cuyo punto
     * tiene más de $dias días. Devuelve las filas eliminadas.
     */
    public function depurarUltimasPosiciones(int $dias, ?CarbonImmutable $ahora = null): int
    {
        $limite = ($ahora ?? CarbonImmutable::now())->subDays(max(1, $dias));

        return DB::delete(
            "DELETE FROM ultimas_posiciones_rastreo up USING jornadas_campo j
              WHERE j.id = up.jornada_id AND j.estado = 'cerrada' AND up.capturado_en < ?",
            [$limite->format('Y-m-d H:i:sP')]
        );
    }
}
