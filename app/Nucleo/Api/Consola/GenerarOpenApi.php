<?php

declare(strict_types=1);

namespace App\Nucleo\Api\Consola;

use App\Nucleo\Api\OpenApi\GeneradorOpenApi;
use Illuminate\Console\Command;

/**
 * php artisan corelana:api:openapi            escribe docs/api/openapi.json
 * php artisan corelana:api:openapi --verificar falla (código 1) si el archivo no está al día (CI)
 */
final class GenerarOpenApi extends Command
{
    protected $signature = 'corelana:api:openapi
        {--salida= : Ruta del archivo (por defecto docs/api/openapi.json)}
        {--verificar : No escribe; falla si el archivo difiere de lo generado}';

    protected $description = 'Genera la especificación OpenAPI 3.1 de /api/v1 desde las rutas registradas';

    public function handle(GeneradorOpenApi $generador): int
    {
        // El análisis estático (AST de todos los controladores) supera el memory_limit de 128M
        // por omisión del CLI. Herramienta de desarrollo/CI: se eleva solo para este comando.
        if ($this->bytes((string) ini_get('memory_limit')) < 1024 * 1024 * 1024) {
            ini_set('memory_limit', '1024M');
        }

        $documento = $generador->generar();
        $json = json_encode($documento, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)."\n";
        $salida = (string) ($this->option('salida') ?: base_path('docs/api/openapi.json'));

        $operaciones = 0;
        $conPermiso = 0;
        $idempotentes = 0;
        foreach ($documento['paths'] as $metodos) {
            foreach ($metodos as $operacion) {
                $operaciones++;
                $conPermiso += isset($operacion['x-permiso']) ? 1 : 0;
                $idempotentes += isset($operacion['x-idempotente']) ? 1 : 0;
            }
        }

        unset($documento);

        if ($this->option('verificar')) {
            $actual = is_file($salida) ? (string) file_get_contents($salida) : '';
            if (str_replace("\r\n", "\n", $actual) !== $json) {
                $this->error("{$salida} no está al día. Ejecute: php artisan corelana:api:openapi");

                return self::FAILURE;
            }
            $this->info('OpenAPI al día.');

            return self::SUCCESS;
        }

        if (! is_dir(dirname($salida))) {
            mkdir(dirname($salida), 0775, true);
        }
        file_put_contents($salida, $json);

        $this->info("OpenAPI escrito en {$salida}");
        $this->line("Operaciones: {$operaciones} · con permiso: {$conPermiso} · idempotentes: {$idempotentes}");

        return self::SUCCESS;
    }

    private function bytes(string $valor): int
    {
        if ($valor === '-1') {
            return PHP_INT_MAX;
        }
        $numero = (int) $valor;

        return match (strtolower(substr($valor, -1))) {
            'g' => $numero * 1024 * 1024 * 1024,
            'm' => $numero * 1024 * 1024,
            'k' => $numero * 1024,
            default => $numero,
        };
    }
}
