<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Definiciones;

use App\Dominios\Reportes\Datos\ContextoReporte;
use App\Dominios\Reportes\Excepciones\ErrorReportes;
use Carbon\CarbonImmutable;

/**
 * Parámetros de rango comunes: `desde`/`hasta` (Y-m-d, inclusivo) o `periodo` (clave P03-2026, M01-2026…)
 * del calendario `calendario` (uuid) o del calendario principal de la empresa.
 */
final class RangoReporte
{
    /**
     * @return array<string, mixed>
     */
    public static function reglas(): array
    {
        return [
            'desde' => ['required_without:periodo', 'nullable', 'date_format:Y-m-d'],
            'hasta' => ['required_without:periodo', 'nullable', 'date_format:Y-m-d', 'after_or_equal:desde'],
            'periodo' => ['nullable', 'string', 'max:20', 'regex:/^[A-Z]\d{2}-\d{4}$/'],
            'calendario' => ['nullable', 'uuid'],
            'sucursales' => ['nullable', 'array', 'max:500'],
            'sucursales.*' => ['uuid'],
        ];
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    public static function resolver(ContextoReporte $contexto): array
    {
        $periodo = $contexto->parametro('periodo');
        if (is_string($periodo) && $periodo !== '') {
            $calendario = $contexto->parametro('calendario');
            $fila = $contexto->db()->table('periodos_reporte as p')
                ->join('calendarios_reporte as c', 'c.id', '=', 'p.calendario_id')
                ->where('p.empresa_id', $contexto->empresaId)
                ->where('p.clave', $periodo)
                ->when(is_string($calendario), fn ($q) => $q->where('c.uuid', $calendario), fn ($q) => $q->where('c.es_principal', true))
                ->first(['p.desde', 'p.hasta']);
            if ($fila === null) {
                throw new ErrorReportes('periodo_inexistente', "El periodo {$periodo} no existe en el calendario indicado.");
            }

            return [CarbonImmutable::parse((string) $fila->desde)->startOfDay(), CarbonImmutable::parse((string) $fila->hasta)->startOfDay()];
        }

        /** @var CarbonImmutable $desde */
        $desde = CarbonImmutable::createFromFormat('!Y-m-d', (string) $contexto->parametro('desde'));
        /** @var CarbonImmutable $hasta */
        $hasta = CarbonImmutable::createFromFormat('!Y-m-d', (string) $contexto->parametro('hasta'));

        return [$desde, $hasta];
    }
}
