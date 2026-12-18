<?php

declare(strict_types=1);

namespace App\Dominios\Revisiones\Datos;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Database\Query\Builder as ContratoBuilder;

/**
 * Filtros opcionales de FuenteCasosRevision::pendientes() (la empresa siempre es la del contexto).
 */
final readonly class FiltroCasosFuente
{
    /**
     * @param  list<int>|null  $sucursales  null = todas
     */
    public function __construct(
        public ?array $sucursales = null,
        public ?int $rutaId = null,
        public ?CarbonImmutable $desde = null,
        public ?CarbonImmutable $hasta = null,
        public ?BigDecimal $montoMinimo = null,
        public ?BigDecimal $montoMaximo = null,
    ) {}

    /**
     * Aplica los filtros a una consulta del dueño indicando sus columnas.
     *
     * @template T of ContratoBuilder
     *
     * @param  T  $consulta
     * @return T
     */
    public function aplicar(ContratoBuilder $consulta, ?string $sucursal, ?string $ruta, string $fecha, ?string $monto): ContratoBuilder
    {
        if ($this->sucursales !== null && $sucursal !== null) {
            $consulta->whereIn($sucursal, $this->sucursales === [] ? [0] : $this->sucursales);
        }
        if ($this->rutaId !== null && $ruta !== null) {
            $consulta->where($ruta, $this->rutaId);
        }
        if ($this->desde !== null) {
            $consulta->where($fecha, '>=', $this->desde);
        }
        if ($this->hasta !== null) {
            $consulta->where($fecha, '<', $this->hasta);
        }
        if ($this->montoMinimo !== null && $monto !== null) {
            $consulta->where($monto, '>=', (string) $this->montoMinimo);
        }
        if ($this->montoMaximo !== null && $monto !== null) {
            $consulta->where($monto, '<=', (string) $this->montoMaximo);
        }

        return $consulta;
    }
}
