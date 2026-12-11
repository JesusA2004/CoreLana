<?php

declare(strict_types=1);

namespace App\Dominios\Auditoria\Consola;

use App\Nucleo\Auditoria\ArchivadorAuditoria;
use Illuminate\Console\Command;

/**
 * Archiva (exporta + verifica + DETACH + DROP) las particiones de bitacoras_auditoria más antiguas
 * que la retención en línea. Simulación por defecto. Nunca borra filas individuales.
 */
final class ArchivarAuditoria extends Command
{
    protected $signature = 'corelana:auditoria:archivar
        {--meses= : Meses en línea (por defecto retencion.auditoria.meses_en_linea = 24)}
        {--ejecutar : Archiva y elimina de verdad (sin esta opción solo simula)}';

    protected $description = 'Archiva en almacenamiento las particiones antiguas de la bitácora de auditoría y las separa de la tabla';

    public function handle(ArchivadorAuditoria $archivador): int
    {
        $ejecutar = (bool) $this->option('ejecutar');
        $meses = $this->option('meses') !== null ? max(1, (int) $this->option('meses')) : null;

        $resultados = $archivador->ejecutar($ejecutar, $meses);

        if (! $ejecutar) {
            $this->warn('SIMULACIÓN: no se archivó ni eliminó nada. Use --ejecutar.');
        }
        if ($resultados === []) {
            $this->info('No hay particiones de auditoría fuera de la retención en línea.');

            return self::SUCCESS;
        }

        $this->table(
            ['Partición', 'Filas', 'Archivo', 'Resultado', 'Error'],
            array_map(fn (array $r) => [$r['particion'], $r['filas'], $r['archivo'], $r['resultado'], $r['error'] ?? ''], $resultados),
        );

        return collect($resultados)->contains(fn (array $r) => $r['resultado'] !== 'exito') ? self::FAILURE : self::SUCCESS;
    }
}
