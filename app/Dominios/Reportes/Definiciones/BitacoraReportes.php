<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Definiciones;

use App\Dominios\Reportes\Datos\Columna;
use App\Dominios\Reportes\Datos\ContextoReporte;
use App\Dominios\Reportes\Enums\TipoColumna as T;
use App\Dominios\Reportes\Permisos;
use Carbon\CarbonImmutable;

/** Bitácora de reportes solicitados en la empresa (quién, qué, cuándo, resultado, tamaño). */
final class BitacoraReportes extends DefinicionReporteBase
{
    private const ORDEN = ['solicitado_en' => 'r.created_at', 'tipo_reporte' => 'r.tipo_reporte', 'estado' => 'r.estado', 'solicitado_por' => 'u.name'];

    public function clave(): string
    {
        return 'bitacora_reportes';
    }

    public function nombre(): string
    {
        return 'Bitácora de reportes';
    }

    public function permiso(): string
    {
        return Permisos::REPORTE_BITACORA;
    }

    public function reglas(): array
    {
        return [
            'desde' => ['required', 'date_format:Y-m-d'],
            'hasta' => ['required', 'date_format:Y-m-d', 'after_or_equal:desde'],
        ];
    }

    public function columnas(): array
    {
        return [
            new Columna('uuid', 'UUID', T::Codigo), new Columna('tipo_reporte', 'Reporte', T::Codigo), new Columna('formato', 'Formato', T::Codigo),
            new Columna('estado', 'Estado', T::Codigo), new Columna('solicitado_por', 'Solicitado por'), new Columna('solicitado_en', 'Solicitado en'),
            new Columna('completado_en', 'Completado en'), new Columna('filas', 'Filas', T::Entero, false),
            new Columna('tamano_bytes', 'Tamaño (bytes)', T::Entero, false), new Columna('error', 'Error'),
        ];
    }

    public function ordenables(): array
    {
        return array_keys(self::ORDEN);
    }

    public function filas(ContextoReporte $contexto): iterable
    {
        $zona = $contexto->zonaHoraria;
        $desde = CarbonImmutable::parse((string) $contexto->parametro('desde'), $zona)->startOfDay();
        $hasta = CarbonImmutable::parse((string) $contexto->parametro('hasta'), $zona)->endOfDay();
        $q = $this->ordenar($contexto->db()->table('solicitudes_reporte as r')
            ->join('users as u', 'u.id', '=', 'r.solicitado_por')
            ->where('r.empresa_id', $contexto->empresaId)
            ->whereBetween('r.created_at', [$desde->utc(), $hasta->utc()])
            ->select(['r.uuid', 'r.tipo_reporte', 'r.formato', 'r.estado', 'u.name as solicitado_por', 'r.created_at', 'r.completado_en', 'r.procesados', 'r.archivo_tamano', 'r.error']),
            $contexto, self::ORDEN, 'r.id');

        foreach ($this->cursorServidor($contexto->db(), $q) as $f) {
            yield [
                'uuid' => (string) $f['uuid'], 'tipo_reporte' => (string) $f['tipo_reporte'], 'formato' => (string) $f['formato'],
                'estado' => (string) $f['estado'], 'solicitado_por' => (string) $f['solicitado_por'],
                'solicitado_en' => CarbonImmutable::parse((string) $f['created_at'])->setTimezone($zona)->format('d/m/Y H:i'),
                'completado_en' => $f['completado_en'] !== null ? CarbonImmutable::parse((string) $f['completado_en'])->setTimezone($zona)->format('d/m/Y H:i') : null,
                'filas' => (int) $f['procesados'], 'tamano_bytes' => $f['archivo_tamano'] !== null ? (int) $f['archivo_tamano'] : null,
                'error' => $f['error'] !== null ? mb_substr((string) $f['error'], 0, 300) : null,
            ];
        }
    }
}
