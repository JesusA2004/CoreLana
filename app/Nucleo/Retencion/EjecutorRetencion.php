<?php

declare(strict_types=1);

namespace App\Nucleo\Retencion;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Aplica las políticas de config/retencion.php por lotes pequeños.
 *
 *  - Simulación por defecto: cuenta candidatas y registra, no borra nada.
 *  - Ejecución: DELETE por lotes de N filas seleccionadas por ctid (sirve para tablas sin `id`),
 *    cada lote en su propia transacción corta con statement_timeout y lock_timeout, pausa entre
 *    lotes y tope de lotes por corrida. El predicado se re-evalúa en el DELETE (seguro ante
 *    actualizaciones concurrentes).
 *  - Antes de tocar la tabla, GuardiaInmutabilidad rechaza tablas inmutables/prohibidas.
 *  - Cada política deja una fila en registros_retencion (también las rechazadas y fallidas).
 */
final class EjecutorRetencion
{
    public function __construct(
        private readonly GuardiaInmutabilidad $guardia,
        private readonly RegistrosRetencion $registros,
    ) {}

    /**
     * @return array<string, PoliticaRetencion>
     */
    public function politicas(): array
    {
        $politicas = [];
        foreach ((array) config('retencion.politicas', []) as $nombre => $config) {
            $politicas[(string) $nombre] = PoliticaRetencion::desdeConfig((string) $nombre, $config);
        }

        return $politicas;
    }

    /**
     * @return list<PoliticaRetencion>
     */
    public function politicasDeTabla(?string $tabla): array
    {
        $todas = array_values(array_filter($this->politicas(), fn (PoliticaRetencion $p) => $p->activa));
        if ($tabla === null) {
            return $todas;
        }

        $filtradas = array_values(array_filter($todas, fn (PoliticaRetencion $p) => $p->tabla === $tabla || $p->nombre === $tabla));
        if ($filtradas === []) {
            throw new InvalidArgumentException("No hay política de retención activa para {$tabla}.");
        }

        return $filtradas;
    }

    /**
     * @return list<ResultadoRetencion>
     */
    public function ejecutarTodas(?string $tabla, bool $ejecutar, ?int $usuarioId = null, ?CarbonImmutable $ahora = null): array
    {
        return array_map(
            fn (PoliticaRetencion $p) => $this->ejecutar($p, $ejecutar, $usuarioId, $ahora),
            $this->politicasDeTabla($tabla),
        );
    }

    public function ejecutar(PoliticaRetencion $politica, bool $ejecutar, ?int $usuarioId = null, ?CarbonImmutable $ahora = null): ResultadoRetencion
    {
        $inicio = hrtime(true);
        $limite = $politica->limite($ahora);
        $hasta = $limite->utc()->toIso8601String();
        $candidatas = 0;
        $eliminadas = 0;
        $lotes = 0;
        $desde = null;
        $error = null;

        try {
            $this->guardia->verificar($politica->tabla);
        } catch (RetencionRechazada $e) {
            return $this->cerrar($politica, $ejecutar, 'rechazada', 0, 0, 0, null, $hasta, $inicio, $e->getMessage(), $usuarioId);
        }

        [$predicado, $parametros] = $politica->predicado($limite);
        $tabla = '"'.$politica->tabla.'"';
        $columna = '"'.$politica->columna.'"';

        try {
            $minimo = $politica->tipoColumna === 'epoch' ? "to_timestamp(min({$columna}))" : "min({$columna})";
            $resumen = DB::selectOne("SELECT count(*) AS total, {$minimo} AS desde FROM {$tabla} WHERE {$predicado}", $parametros);
            $candidatas = (int) $resumen->total;
            $desde = $resumen->desde !== null ? CarbonImmutable::parse((string) $resumen->desde)->utc()->toIso8601String() : null;

            if ($ejecutar && $candidatas > 0) {
                $tamano = max(1, (int) config('retencion.lote', 5000));
                $maxLotes = max(1, (int) config('retencion.max_lotes', 400));
                $pausa = max(0, (int) config('retencion.pausa_ms', 200));
                $sql = "DELETE FROM {$tabla} WHERE ctid = ANY (ARRAY(SELECT ctid FROM {$tabla} WHERE {$predicado} LIMIT {$tamano})) AND {$predicado}";

                do {
                    $borradas = DB::transaction(function () use ($sql, $parametros): int {
                        DB::select('SELECT set_config(?, ?, true), set_config(?, ?, true)', [
                            'statement_timeout', (string) (int) config('retencion.statement_timeout_ms', 15000),
                            'lock_timeout', (string) (int) config('retencion.lock_timeout_ms', 2000),
                        ]);

                        return DB::delete($sql, [...$parametros, ...$parametros]);
                    });
                    $eliminadas += $borradas;
                    $lotes++;

                    if ($borradas >= $tamano && $lotes < $maxLotes && $pausa > 0) {
                        usleep($pausa * 1000);
                    }
                } while ($borradas >= $tamano && $lotes < $maxLotes);
            }
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }

        $resultado = match (true) {
            $error !== null => $eliminadas > 0 ? 'parcial' : 'error',
            $ejecutar && $eliminadas < $candidatas => 'parcial',
            default => 'exito',
        };

        return $this->cerrar($politica, $ejecutar, $resultado, $candidatas, $eliminadas, $lotes, $desde, $hasta, $inicio, $error, $usuarioId);
    }

    private function cerrar(PoliticaRetencion $politica, bool $ejecutar, string $resultado, int $candidatas, int $eliminadas, int $lotes, ?string $desde, string $hasta, int|float $inicio, ?string $error, ?int $usuarioId): ResultadoRetencion
    {
        $duracion = (int) round((hrtime(true) - $inicio) / 1_000_000);

        $uuid = $this->registros->registrar([
            'tabla' => $politica->tabla,
            'politica' => $politica->nombre,
            'accion' => 'eliminacion_lotes',
            'modo' => $ejecutar ? 'ejecucion' : 'simulacion',
            'resultado' => $resultado,
            'filas_candidatas' => $candidatas,
            'filas_eliminadas' => $eliminadas,
            'lotes' => $lotes,
            'desde' => $desde,
            'hasta' => $hasta,
            'duracion_ms' => $duracion,
            'error' => $error,
            'metadatos' => ['dias' => $politica->dias, 'columna' => $politica->columna, 'condicion' => $politica->condicion],
            'ejecutado_por' => $usuarioId,
        ]);

        return new ResultadoRetencion($politica->nombre, $politica->tabla, $ejecutar, $resultado, $candidatas, $eliminadas, $lotes, $desde, $hasta, $duracion, $error, $uuid);
    }
}
