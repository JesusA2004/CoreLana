<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Servicios;

use App\Dominios\Reportes\Datos\ContextoReporte;

/**
 * Traductor de catálogos CoreLana → vocabulario Lendus (tabla equivalencias_lendus) para los
 * exportadores. Carga una sola vez las equivalencias activas de la empresa desde la conexión del
 * reporte; sin equivalencia devuelve el valor original.
 */
final class EquivalenciasLendus
{
    /** @var array<string, array<string, string>>|null */
    private ?array $mapa = null;

    public function __construct(private readonly ContextoReporte $contexto) {}

    public function traducir(string $catalogo, ?string $valor): ?string
    {
        if ($valor === null) {
            return null;
        }
        if ($this->mapa === null) {
            $this->mapa = [];
            $filas = $this->contexto->db()->table('equivalencias_lendus')
                ->where('empresa_id', $this->contexto->empresaId)->where('activa', true)
                ->get(['catalogo', 'valor_corelana', 'valor_lendus']);
            foreach ($filas as $f) {
                $this->mapa[(string) $f->catalogo][(string) $f->valor_corelana] = (string) $f->valor_lendus;
            }
        }

        return $this->mapa[$catalogo][$valor] ?? $valor;
    }
}
