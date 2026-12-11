<?php

declare(strict_types=1);

namespace App\Dominios\Impresion\Servicios;

use RuntimeException;

/**
 * Lista blanca de variables del ticket. Fuente única compartida con el motor TypeScript:
 * resources/js/lib/ticket/catalogo-variables.json (el motor la importa; aquí se lee).
 * Agregar una variable = agregarla en ese archivo (y documentarla en docs/impresion.md).
 */
final class CatalogoVariablesTicket
{
    public const RUTA = 'resources/js/lib/ticket/catalogo-variables.json';

    /** @var array{version: int, variables: array<string, array{tipo: string, descripcion: string, ejemplo: mixed}>, colecciones: array<string, array{descripcion: string, campos: array<string, array{tipo: string, descripcion: string}>, ejemplo: list<array<string, mixed>>}>, escenarios: array<string, array{descripcion: string, datos: array<string, mixed>}>}|null */
    private static ?array $catalogo = null;

    /**
     * @return array{version: int, variables: array<string, array{tipo: string, descripcion: string, ejemplo: mixed}>, colecciones: array<string, array{descripcion: string, campos: array<string, array{tipo: string, descripcion: string}>, ejemplo: list<array<string, mixed>>}>, escenarios: array<string, array{descripcion: string, datos: array<string, mixed>}>}
     */
    public static function catalogo(): array
    {
        if (self::$catalogo === null) {
            $json = file_get_contents(base_path(self::RUTA));
            if ($json === false) {
                throw new RuntimeException('No se encontró el catálogo de variables del ticket.');
            }
            /** @var array{version: int, variables: array<string, array{tipo: string, descripcion: string, ejemplo: mixed}>, colecciones: array<string, array{descripcion: string, campos: array<string, array{tipo: string, descripcion: string}>, ejemplo: list<array<string, mixed>>}>, escenarios: array<string, array{descripcion: string, datos: array<string, mixed>}>} $datos */
            $datos = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
            self::$catalogo = $datos;
        }

        return self::$catalogo;
    }

    public static function variablePermitida(string $nombre): bool
    {
        return array_key_exists($nombre, self::catalogo()['variables']);
    }

    public static function coleccionPermitida(string $nombre): bool
    {
        return array_key_exists($nombre, self::catalogo()['colecciones']);
    }

    public static function campoColeccionPermitido(string $coleccion, string $campo): bool
    {
        return array_key_exists($campo, self::catalogo()['colecciones'][$coleccion]['campos'] ?? []);
    }

    public static function escenarioPermitido(string $escenario): bool
    {
        return array_key_exists($escenario, self::catalogo()['escenarios']);
    }

    /**
     * Datos de ejemplo anidados (+ escenario opcional encima), misma regla que datosEjemplo() en TS.
     *
     * @param  array<string, mixed>  $sobre  datos de la empresa que reemplazan los de ejemplo
     * @return array<string, mixed>
     */
    public static function datosEjemplo(?string $escenario = null, array $sobre = []): array
    {
        $catalogo = self::catalogo();
        $datos = [];
        foreach ($catalogo['variables'] as $nombre => $def) {
            if ($def['ejemplo'] !== null) {
                data_set($datos, $nombre, $def['ejemplo']);
            }
        }
        foreach ($catalogo['colecciones'] as $nombre => $def) {
            $datos[$nombre] = $def['ejemplo'];
        }
        $datos = self::mezclar($datos, $sobre);
        if ($escenario !== null && isset($catalogo['escenarios'][$escenario])) {
            $datos = self::mezclar($datos, $catalogo['escenarios'][$escenario]['datos']);
        }

        return $datos;
    }

    /**
     * @param  array<string, mixed>  $base
     * @param  array<string, mixed>  $encima
     * @return array<string, mixed>
     */
    private static function mezclar(array $base, array $encima): array
    {
        foreach ($encima as $clave => $valor) {
            $previo = $base[$clave] ?? null;
            $base[$clave] = is_array($valor) && ! array_is_list($valor) && is_array($previo) && ! array_is_list($previo)
                ? self::mezclar($previo, $valor)
                : $valor;
        }

        return $base;
    }
}
