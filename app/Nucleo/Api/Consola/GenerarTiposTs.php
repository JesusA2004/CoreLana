<?php

declare(strict_types=1);

namespace App\Nucleo\Api\Consola;

use App\Nucleo\Api\OpenApi\GeneradorTiposTs;
use Illuminate\Console\Command;

/**
 * php artisan corelana:api:tipos             escribe resources/js/types/api.generated.ts desde docs/api/openapi.json
 * php artisan corelana:api:tipos --verificar falla (código 1) si el archivo no está al día (CI)
 */
final class GenerarTiposTs extends Command
{
    protected $signature = 'corelana:api:tipos
        {--entrada= : OpenAPI de origen (por defecto docs/api/openapi.json)}
        {--salida= : Archivo TypeScript (por defecto resources/js/types/api.generated.ts)}
        {--verificar : No escribe; falla si el archivo difiere de lo generado}';

    protected $description = 'Genera los tipos TypeScript de la API v1 a partir del contrato OpenAPI';

    public function handle(GeneradorTiposTs $generador): int
    {
        $entrada = (string) ($this->option('entrada') ?: base_path('docs/api/openapi.json'));
        $salida = (string) ($this->option('salida') ?: resource_path('js/types/api.generated.ts'));
        if (! is_file($entrada)) {
            $this->error("No existe {$entrada}. Ejecute primero: php artisan corelana:api:openapi");

            return self::FAILURE;
        }
        $documento = json_decode((string) file_get_contents($entrada), true);
        if (! is_array($documento) || ! isset($documento['paths'])) {
            $this->error("{$entrada} no es un documento OpenAPI válido.");

            return self::FAILURE;
        }

        $ts = $generador->generar($documento);

        if ($this->option('verificar')) {
            $actual = is_file($salida) ? str_replace("\r\n", "\n", (string) file_get_contents($salida)) : '';
            if ($actual !== $ts) {
                $this->error("{$salida} no está al día. Ejecute: php artisan corelana:api:tipos");

                return self::FAILURE;
            }
            $this->info('Tipos TypeScript al día.');

            return self::SUCCESS;
        }

        if (! is_dir(dirname($salida))) {
            mkdir(dirname($salida), 0775, true);
        }
        file_put_contents($salida, $ts);
        $this->info("Tipos escritos en {$salida}");

        return self::SUCCESS;
    }
}
