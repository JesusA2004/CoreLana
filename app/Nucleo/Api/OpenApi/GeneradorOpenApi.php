<?php

declare(strict_types=1);

namespace App\Nucleo\Api\OpenApi;

use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Support\Str;

/**
 * Genera el documento OpenAPI 3.1 de la API v1 a partir de las rutas registradas (/api/v1/*).
 *
 * Fuente de verdad = el código: rutas, reglas de validación, permisos (`Permisos::*`) y uso de
 * Idempotency-Key se extraen por análisis estático (AnalizadorControlador). La salida es
 * determinista (sin fechas ni hosts del entorno) para que el diff en git muestre solo cambios
 * reales del contrato. Ver docs/api/README.md.
 *
 * Extensiones propias:
 *   x-permiso        permiso principal que verifica la acción en backend
 *   x-permisos       todos los permisos referenciados (aprobaciones, variantes por ámbito)
 *   x-idempotente    la operación exige Idempotency-Key
 *   x-controlador    Clase@metodo (trazabilidad)
 */
final class GeneradorOpenApi
{
    private const PATRON_UUID = '[\da-fA-F]{8}-[\da-fA-F]{4}-[\da-fA-F]{4}-[\da-fA-F]{4}-[\da-fA-F]{12}';

    public function __construct(
        private readonly Router $router,
        private readonly AnalizadorControlador $analizador,
        private readonly TraductorReglas $traductor,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function generar(string $prefijo = 'api/v1'): array
    {
        $rutas = [];
        foreach ($this->router->getRoutes()->getRoutes() as $ruta) {
            if (str_starts_with($ruta->uri(), $prefijo.'/') || $ruta->uri() === $prefijo) {
                $rutas[] = $ruta;
            }
        }
        usort($rutas, fn (Route $a, Route $b) => [$a->uri(), implode('|', $a->methods())] <=> [$b->uri(), implode('|', $b->methods())]);

        $paths = [];
        $tags = [];
        $idsOperacion = [];
        foreach ($rutas as $ruta) {
            $path = '/'.preg_replace('/\{(\w+)\?\}/', '{$1}', $ruta->uri());
            foreach ($ruta->methods() as $verbo) {
                if ($verbo === 'HEAD' || $verbo === 'OPTIONS') {
                    continue;
                }
                $operacion = $this->operacion($ruta, $verbo, $idsOperacion);
                $tags[$operacion['tags'][0]] = true;
                $paths[$path][strtolower($verbo)] = $operacion;
            }
        }
        ksort($tags);

        return [
            'openapi' => '3.1.0',
            'jsonSchemaDialect' => 'https://spec.openapis.org/oas/3.1/dialect/base',
            'info' => [
                'title' => 'CoreLana API',
                'version' => '1.0.0',
                'summary' => 'Core financiero multiempresa — API v1 para apps móviles (gestor y cliente) e integraciones.',
                'description' => implode("\n", [
                    'Generado por `php artisan corelana:api:openapi` desde las rutas registradas; no editar a mano.',
                    '',
                    '- Autenticación: `Authorization: Bearer <token>` (Sanctum, ligado a empresa + dispositivo).',
                    '- Identificadores públicos UUIDv7; nunca ids internos.',
                    '- Montos y tasas como CADENA decimal (`format: decimal`), nunca number.',
                    '- Operaciones financieras exigen `Idempotency-Key` (x-idempotente: true).',
                    '- `x-permiso` indica el permiso verificado en backend (además del ámbito, límite por monto y segregación).',
                    '- Errores con el sobre `{error:{codigo,mensaje,detalles,id_correlacion}}` (ver docs/api.md).',
                ]),
            ],
            'servers' => [
                ['url' => '{base}', 'variables' => ['base' => ['default' => 'https://corelana.example.invalid', 'description' => 'URL base del entorno']]],
            ],
            'tags' => array_map(fn (string $t) => ['name' => $t], array_keys($tags)),
            'paths' => $paths,
            'components' => $this->componentes(),
        ];
    }

    /**
     * @param  array<string, true>  $idsOperacion
     * @return array<string, mixed>
     */
    private function operacion(Route $ruta, string $verbo, array &$idsOperacion): array
    {
        $middleware = $ruta->gatherMiddleware();
        $autenticada = false;
        foreach ($middleware as $m) {
            if (is_string($m) && (str_contains($m, 'auth:sanctum') || str_contains($m, 'Authenticate:sanctum'))) {
                $autenticada = true;
            }
        }
        $firmada = in_array('signed', $middleware, true);

        $accion = $ruta->getActionName();
        $analisis = new AnalisisMetodo;
        $controlador = null;
        if (str_contains($accion, '@')) {
            [$clase, $metodo] = explode('@', $accion, 2);
            $controlador = class_basename($clase).'@'.$metodo;
            $analisis = $this->analizador->analizar($clase, $metodo);
        } elseif ($accion !== 'Closure' && class_exists($accion) && method_exists($accion, '__invoke')) {
            $controlador = class_basename($accion).'@__invoke';
            $analisis = $this->analizador->analizar($accion, '__invoke');
        }

        $nombre = $ruta->getName();
        $id = $nombre !== null ? Str::after($nombre, 'api.v1.') : Str::slug(strtolower($verbo).' '.$ruta->uri(), '_');
        $base = $id;
        $n = 2;
        while (isset($idsOperacion[$id])) {
            $id = $base.'_'.$n++;
        }
        $idsOperacion[$id] = true;

        $segmentos = explode('/', $ruta->uri());
        $tag = $segmentos[2] ?? 'general';

        $operacion = [
            'operationId' => $id,
            'tags' => [$tag],
            'summary' => $this->resumen($verbo, $id),
        ];

        $parametros = $this->parametrosRuta($ruta);
        $esLectura = in_array($verbo, ['GET', 'DELETE'], true);
        if ($esLectura && $analisis->reglas !== []) {
            $parametros = [...$parametros, ...$this->traductor->parametrosConsulta($analisis->reglas)];
        }
        $idempotente = $analisis->idempotente && ! in_array($verbo, ['GET'], true);
        if ($idempotente) {
            $parametros[] = ['$ref' => '#/components/parameters/IdempotencyKey'];
        }
        $parametros[] = ['$ref' => '#/components/parameters/CorrelationId'];
        $operacion['parameters'] = $parametros;

        if (! $esLectura && $analisis->reglas !== []) {
            $tipoContenido = $this->traductor->tieneArchivos($analisis->reglas) ? 'multipart/form-data' : 'application/json';
            $esquema = $this->traductor->esquemaObjeto($analisis->reglas);
            $operacion['requestBody'] = [
                'required' => isset($esquema['required']) && $esquema['required'] !== [],
                'content' => [$tipoContenido => ['schema' => $esquema]],
            ];
        }

        $operacion['responses'] = $this->respuestas($verbo, $autenticada, $idempotente, $analisis->reglas !== []);
        $operacion['security'] = $autenticada ? [['bearerAuth' => []]] : [];

        if ($analisis->permisos !== []) {
            $operacion['x-permiso'] = $analisis->permisos[0];
            if (count($analisis->permisos) > 1) {
                $operacion['x-permisos'] = $analisis->permisos;
            }
        }
        if ($idempotente) {
            $operacion['x-idempotente'] = true;
        }
        if ($firmada) {
            $operacion['x-url-firmada'] = true;
        }
        if ($controlador !== null) {
            $operacion['x-controlador'] = $controlador;
        }

        return $operacion;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function parametrosRuta(Route $ruta): array
    {
        $parametros = [];
        foreach ($ruta->parameterNames() as $nombre) {
            $patron = $ruta->wheres[$nombre] ?? null;
            $esquema = ['type' => 'string'];
            if ($patron === self::PATRON_UUID || (is_string($patron) && str_contains($patron, '{8}-'))) {
                $esquema['format'] = 'uuid';
            } elseif (is_string($patron) && $patron !== '') {
                $esquema['pattern'] = '^'.$patron.'$';
            }
            $parametros[] = ['name' => $nombre, 'in' => 'path', 'required' => true, 'schema' => $esquema];
        }

        return $parametros;
    }

    /**
     * @return array<int|string, mixed> llaves = código HTTP
     */
    private function respuestas(string $verbo, bool $autenticada, bool $idempotente, bool $valida): array
    {
        $error = ['$ref' => '#/components/responses/Error'];
        $exito = match ($verbo) {
            'POST' => ['200' => ['$ref' => '#/components/responses/Exito'], '201' => ['$ref' => '#/components/responses/Creado']],
            'DELETE' => ['200' => ['$ref' => '#/components/responses/Exito'], '204' => ['description' => 'Eliminado']],
            default => ['200' => ['$ref' => '#/components/responses/Exito']],
        };
        $respuestas = $exito;
        if ($autenticada) {
            $respuestas['401'] = $error;
            $respuestas['403'] = $error;
        }
        $respuestas['404'] = $error;
        if ($idempotente) {
            $respuestas['409'] = $error;
            $respuestas['428'] = $error;
        }
        if ($valida || $verbo !== 'GET') {
            $respuestas['422'] = $error;
        }
        $respuestas['429'] = $error;

        return $respuestas;
    }

    private function resumen(string $verbo, string $id): string
    {
        $partes = explode('.', $id);
        $accion = (string) array_pop($partes);
        $recurso = implode(' ', array_map(fn ($p) => str_replace('_', ' ', $p), $partes));
        $verboTexto = match ($accion) {
            'index' => 'Listar',
            'show' => 'Ver',
            'store' => 'Crear',
            'update' => 'Actualizar',
            'destroy' => 'Eliminar',
            default => ucfirst(str_replace('_', ' ', $accion)),
        };

        return trim($verboTexto.' — '.$recurso, ' —') ?: $verbo;
    }

    /**
     * @return array<string, mixed>
     */
    private function componentes(): array
    {
        return [
            'securitySchemes' => [
                'bearerAuth' => [
                    'type' => 'http',
                    'scheme' => 'bearer',
                    'description' => 'Token Sanctum emitido por POST /api/v1/autenticacion/token (ligado a empresa y dispositivo).',
                ],
            ],
            'parameters' => [
                'IdempotencyKey' => [
                    'name' => 'Idempotency-Key',
                    'in' => 'header',
                    'required' => true,
                    'description' => 'Llave única por operación (p. ej. UUID generado por el cliente). Mismo contenido ⇒ misma respuesta; distinto contenido ⇒ 409.',
                    'schema' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 200],
                ],
                'CorrelationId' => [
                    'name' => 'X-Correlation-Id',
                    'in' => 'header',
                    'required' => false,
                    'description' => 'Identificador de correlación (8–64 caracteres [A-Za-z0-9-_.]); se genera si falta y vuelve en la respuesta.',
                    'schema' => ['type' => 'string', 'pattern' => '^[A-Za-z0-9._-]{8,64}$'],
                ],
            ],
            'schemas' => [
                'Decimal' => [
                    'type' => 'string',
                    'format' => 'decimal',
                    'pattern' => '^-?\d{1,22}(\.\d{1,12})?$',
                    'description' => 'Monto o tasa como cadena decimal. Montos con 2 decimales; tasas como fracción (0.6 = 60 %).',
                    'examples' => ['1500.50', '0.600000000000'],
                ],
                'ErrorApi' => [
                    'type' => 'object',
                    'required' => ['error'],
                    'properties' => [
                        'error' => [
                            'type' => 'object',
                            'required' => ['codigo', 'mensaje'],
                            'properties' => [
                                'codigo' => ['type' => 'string', 'examples' => ['validacion', 'no_autorizado', 'conflicto_idempotencia']],
                                'mensaje' => ['type' => 'string'],
                                'detalles' => ['type' => ['object', 'null']],
                                'id_correlacion' => ['type' => 'string'],
                            ],
                        ],
                    ],
                ],
            ],
            'responses' => [
                'Exito' => [
                    'description' => 'Éxito. Recurso único `{data:{...}}`; listados `{data:[...], meta/siguiente}` con cursor.',
                    'content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => ['data' => new \stdClass]]]],
                ],
                'Creado' => [
                    'description' => 'Creado (también 201 en reintentos idempotentes con la misma llave).',
                    'content' => ['application/json' => ['schema' => ['type' => 'object', 'properties' => ['data' => new \stdClass]]]],
                ],
                'Error' => [
                    'description' => 'Error con sobre uniforme.',
                    'content' => ['application/json' => ['schema' => ['$ref' => '#/components/schemas/ErrorApi']]],
                ],
            ],
        ];
    }
}
