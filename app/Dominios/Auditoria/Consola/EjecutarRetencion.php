<?php

declare(strict_types=1);

namespace App\Dominios\Auditoria\Consola;

use App\Nucleo\Retencion\EjecutorRetencion;
use Illuminate\Console\Command;
use InvalidArgumentException;

/**
 * Aplica las políticas de config/retencion.php. Simulación por defecto; borra solo con --ejecutar.
 * Programado a diario en horario de bajo tráfico (routes/console.php).
 */
final class EjecutarRetencion extends Command
{
    protected $signature = 'corelana:retencion:ejecutar
        {--tabla= : Solo la tabla (o nombre de política) indicada}
        {--ejecutar : Borra de verdad (sin esta opción solo simula)}';

    protected $description = 'Depura por lotes las tablas operativas según config/retencion.php (simulación por defecto)';

    public function handle(EjecutorRetencion $ejecutor): int
    {
        $ejecutar = (bool) $this->option('ejecutar');
        $tabla = $this->option('tabla');

        try {
            $resultados = $ejecutor->ejecutarTodas(is_string($tabla) && $tabla !== '' ? $tabla : null, $ejecutar);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::INVALID;
        }

        if (! $ejecutar) {
            $this->warn('SIMULACIÓN: no se eliminó nada. Use --ejecutar para depurar.');
        }

        $this->table(
            ['Política', 'Tabla', 'Resultado', 'Candidatas', 'Eliminadas', 'Lotes', 'Hasta', 'ms'],
            array_map(fn ($r) => [$r->politica, $r->tabla, $r->resultado, $r->candidatas, $r->eliminadas, $r->lotes, $r->hasta, $r->duracionMs], $resultados),
        );

        $fallidas = array_filter($resultados, fn ($r) => in_array($r->resultado, ['error', 'rechazada'], true));
        foreach ($fallidas as $r) {
            $this->error("{$r->politica}: {$r->error}");
        }

        return $fallidas === [] ? self::SUCCESS : self::FAILURE;
    }
}
