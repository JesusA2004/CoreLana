<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Datos;

use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/**
 * Contexto de ejecución de una definición de reporte (en el job o en la vista previa).
 */
final readonly class ContextoReporte
{
    /**
     * @param  array<string, mixed>  $parametros  validados con DefinicionReporte::reglas()
     * @param  list<int>|null  $sucursales  alcance del solicitante (null = todas)
     * @param  list<array{0: string, 1: string}>  $orden  [columna, asc|desc]
     */
    public function __construct(
        public int $empresaId,
        public int $usuarioId,
        public array $parametros,
        public string $conexion = 'reportes',
        public ?array $sucursales = null,
        public array $orden = [],
        public bool $puedeVerPii = false,
        public string $zonaHoraria = 'America/Mexico_City',
    ) {}

    public function db(): Connection
    {
        /** @var Connection $conexion */
        $conexion = DB::connection($this->conexion);

        return $conexion;
    }

    public function parametro(string $clave, mixed $defecto = null): mixed
    {
        return $this->parametros[$clave] ?? $defecto;
    }
}
