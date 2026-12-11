<?php

declare(strict_types=1);

namespace App\Nucleo\Auditoria;

use App\Nucleo\Retencion\RegistrosRetencion;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;

/**
 * Retención de la bitácora de auditoría SIN borrar filas (la bitácora es inmutable).
 *
 * Por cada partición mensual más antigua que config('retencion.auditoria.meses_en_linea'):
 *  1. Exporta la partición por lotes (keyset por id) a NDJSON comprimido con gzip en
 *     `{ruta}/YYYY-MM.ndjson.gz` + manifiesto `{ruta}/YYYY-MM.manifest.json` (filas, SHA-256 del
 *     contenido y del archivo).
 *  2. Verifica: descarga el archivo del disco, lo descomprime, cuenta líneas y recalcula ambos
 *     hashes; deben coincidir con el manifiesto y con count(*) de la partición.
 *  3. Solo entonces, en una transacción con lock_timeout: bloquea la partición (SHARE, sin
 *     nuevas inserciones), re-cuenta, DETACH PARTITION y DROP TABLE. DETACH ... CONCURRENTLY no
 *     es posible porque la tabla tiene partición DEFAULT (restricción de PostgreSQL).
 *  4. Registra en registros_retencion (accion archivo_particion).
 *
 * Por defecto es simulación: solo informa qué particiones se archivarían.
 */
final class ArchivadorAuditoria
{
    public function __construct(
        private readonly ParticionesAuditoria $particiones,
        private readonly RegistrosRetencion $registros,
    ) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function ejecutar(bool $ejecutar, ?int $mesesEnLinea = null, ?CarbonImmutable $hoy = null, ?int $usuarioId = null): array
    {
        $meses = $mesesEnLinea ?? (int) config('retencion.auditoria.meses_en_linea', 24);
        $resultados = [];

        foreach ($this->particiones->archivables($meses, $hoy) as $particion) {
            $resultados[] = $this->archivar($particion['nombre'], $particion['mes'], $ejecutar, $meses, $usuarioId);
        }

        return $resultados;
    }

    /**
     * @return array<string, mixed>
     */
    public function archivar(string $nombre, CarbonImmutable $mes, bool $ejecutar, int $mesesEnLinea, ?int $usuarioId = null): array
    {
        $inicio = hrtime(true);
        $filas = (int) DB::selectOne("SELECT count(*) AS n FROM {$nombre}")->n;
        $base = rtrim((string) config('retencion.auditoria.ruta', 'plataforma/archivo/auditoria'), '/').'/'.$mes->format('Y-m');
        $archivo = $base.'.ndjson.gz';
        $manifiesto = $base.'.manifest.json';
        $resumen = [
            'particion' => $nombre, 'filas' => $filas, 'archivo' => $archivo,
            'modo' => $ejecutar ? 'ejecucion' : 'simulacion', 'resultado' => 'exito', 'hash_sha256' => null, 'error' => null,
        ];

        if ($ejecutar) {
            try {
                $disco = Storage::disk((string) config('retencion.auditoria.disco', 'local'));
                $hashes = $this->exportar($nombre, $disco, $archivo, $filas);
                $datosManifiesto = [
                    'tabla' => ParticionesAuditoria::TABLA,
                    'particion' => $nombre,
                    'desde' => $mes->toIso8601String(),
                    'hasta' => $mes->addMonth()->toIso8601String(),
                    'filas' => $filas,
                    'formato' => 'ndjson+gzip (una fila JSON por línea, orden por id)',
                    'sha256_contenido' => $hashes['contenido'],
                    'sha256_archivo' => $hashes['archivo'],
                    'generado_en' => CarbonImmutable::now()->toIso8601String(),
                ];
                $disco->put($manifiesto, json_encode($datosManifiesto, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));

                $this->verificar($disco, $archivo, $manifiesto, $filas);
                $this->separarYEliminar($nombre, $filas);
                $resumen['hash_sha256'] = $hashes['archivo'];
            } catch (Throwable $e) {
                $resumen['resultado'] = 'error';
                $resumen['error'] = $e->getMessage();
            }
        }

        $this->registros->registrar([
            'tabla' => ParticionesAuditoria::TABLA,
            'politica' => 'auditoria_archivo_particiones',
            'accion' => 'archivo_particion',
            'modo' => $resumen['modo'],
            'resultado' => $resumen['resultado'],
            'filas_candidatas' => $filas,
            'filas_archivadas' => $ejecutar && $resumen['resultado'] === 'exito' ? $filas : 0,
            'lotes' => 1,
            'desde' => $mes->toIso8601String(),
            'hasta' => $mes->addMonth()->toIso8601String(),
            'duracion_ms' => (int) round((hrtime(true) - $inicio) / 1_000_000),
            'archivo' => $ejecutar ? $archivo : null,
            'hash_sha256' => $resumen['hash_sha256'],
            'error' => $resumen['error'],
            'metadatos' => ['particion' => $nombre, 'meses_en_linea' => $mesesEnLinea, 'manifiesto' => $manifiesto],
            'ejecutado_por' => $usuarioId,
        ]);

        return $resumen;
    }

    /**
     * @return array{contenido: string, archivo: string}
     */
    private function exportar(string $particion, Filesystem $disco, string $archivo, int $esperadas): array
    {
        $temporal = tempnam(sys_get_temp_dir(), 'audarch');
        if ($temporal === false) {
            throw new RuntimeException('No se pudo crear el archivo temporal de exportación.');
        }

        try {
            $gz = gzopen($temporal, 'wb6');
            if ($gz === false) {
                throw new RuntimeException('No se pudo abrir el archivo comprimido.');
            }
            $hash = hash_init('sha256');
            $lote = max(100, (int) config('retencion.auditoria.lote_exportacion', 5000));
            $ultimo = 0;
            $escritas = 0;

            do {
                $filas = DB::select(
                    "SELECT t.id, row_to_json(t)::text AS j FROM {$particion} t WHERE t.id > ? ORDER BY t.id LIMIT {$lote}",
                    [$ultimo]
                );
                foreach ($filas as $fila) {
                    $linea = $fila->j."\n";
                    gzwrite($gz, $linea);
                    hash_update($hash, $linea);
                    $ultimo = (int) $fila->id;
                    $escritas++;
                }
            } while (count($filas) === $lote);
            gzclose($gz);

            if ($escritas !== $esperadas) {
                throw new RuntimeException("Exportación incompleta de {$particion}: {$escritas} de {$esperadas} filas.");
            }

            $flujo = fopen($temporal, 'rb');
            if ($flujo === false || ! $disco->writeStream($archivo, $flujo)) {
                throw new RuntimeException("No se pudo escribir {$archivo} en el almacenamiento.");
            }
            if (is_resource($flujo)) {
                fclose($flujo);
            }

            return ['contenido' => hash_final($hash), 'archivo' => (string) hash_file('sha256', $temporal)];
        } finally {
            @unlink($temporal);
        }
    }

    /** Relee el archivo DESDE el almacenamiento y lo contrasta con el manifiesto. */
    public function verificar(Filesystem $disco, string $archivo, string $manifiesto, int $esperadas): void
    {
        /** @var array{filas: int, sha256_contenido: string, sha256_archivo: string} $datos */
        $datos = json_decode((string) $disco->get($manifiesto), true, 512, JSON_THROW_ON_ERROR);
        $temporal = tempnam(sys_get_temp_dir(), 'audver');
        if ($temporal === false) {
            throw new RuntimeException('No se pudo crear el archivo temporal de verificación.');
        }

        try {
            $origen = $disco->readStream($archivo);
            if (! is_resource($origen)) {
                throw new RuntimeException("No se pudo leer {$archivo} del almacenamiento.");
            }
            $destino = fopen($temporal, 'wb');
            if ($destino === false) {
                throw new RuntimeException('No se pudo abrir el temporal de verificación.');
            }
            stream_copy_to_stream($origen, $destino);
            fclose($destino);
            fclose($origen);

            if (! hash_equals($datos['sha256_archivo'], (string) hash_file('sha256', $temporal))) {
                throw new RuntimeException("El hash del archivo {$archivo} no coincide con el manifiesto.");
            }

            $gz = gzopen($temporal, 'rb');
            if ($gz === false) {
                throw new RuntimeException("No se pudo descomprimir {$archivo}.");
            }
            $hash = hash_init('sha256');
            $lineas = 0;
            while (! gzeof($gz)) {
                $linea = gzgets($gz);
                if ($linea === false || $linea === '') {
                    break;
                }
                hash_update($hash, $linea);
                $lineas++;
            }
            gzclose($gz);

            if ($lineas !== $esperadas || $lineas !== (int) $datos['filas']) {
                throw new RuntimeException("El archivo {$archivo} tiene {$lineas} filas; se esperaban {$esperadas}.");
            }
            if (! hash_equals($datos['sha256_contenido'], hash_final($hash))) {
                throw new RuntimeException("El hash del contenido de {$archivo} no coincide con el manifiesto.");
            }
        } finally {
            @unlink($temporal);
        }
    }

    private function separarYEliminar(string $particion, int $exportadas): void
    {
        DB::transaction(function () use ($particion, $exportadas): void {
            DB::select("SELECT set_config('lock_timeout', '5000', true)");
            DB::statement("LOCK TABLE {$particion} IN SHARE MODE");
            $actuales = (int) DB::selectOne("SELECT count(*) AS n FROM {$particion}")->n;
            if ($actuales !== $exportadas) {
                throw new RuntimeException("La partición {$particion} cambió durante el archivo ({$actuales} ≠ {$exportadas}); no se elimina.");
            }
            DB::statement(sprintf('ALTER TABLE %s DETACH PARTITION %s', ParticionesAuditoria::TABLA, $particion));
            DB::statement("DROP TABLE {$particion}");
        });
    }
}
