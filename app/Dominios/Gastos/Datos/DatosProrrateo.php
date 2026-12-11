<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Datos;

use App\Dominios\Gastos\Enums\TipoDestinoProrrateo;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\BigNumber;
use Brick\Math\Exception\RoundingNecessaryException;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/**
 * Renglón de prorrateo: destino (colaborador, ruta o sucursal; id interno ya resuelto) y
 * porcentaje (máx. 6 decimales) O monto (máx. 2 decimales) de la parte que paga la empresa.
 */
final readonly class DatosProrrateo
{
    public ?BigDecimal $porcentaje;

    public ?BigDecimal $monto;

    public function __construct(
        public TipoDestinoProrrateo $tipo,
        public int $destinoId,
        BigNumber|int|string|float|null $porcentaje = null,
        BigNumber|int|string|float|null $monto = null,
    ) {
        if (($porcentaje === null) === ($monto === null)) {
            throw new InvalidArgumentException('Cada renglón de prorrateo lleva porcentaje o monto (uno de los dos).');
        }
        $this->porcentaje = $porcentaje !== null ? self::escala($porcentaje, 6, 'porcentaje') : null;
        $this->monto = $monto !== null ? self::escala($monto, Decimal::ESCALA_MONTO, 'monto') : null;
        if ($this->porcentaje !== null && ($this->porcentaje->isLessThanOrEqualTo(0) || $this->porcentaje->isGreaterThan(100))) {
            throw new InvalidArgumentException('El porcentaje de prorrateo debe estar entre 0 y 100.');
        }
        if ($this->monto !== null && ! $this->monto->isPositive()) {
            throw new InvalidArgumentException('El monto de prorrateo debe ser mayor a cero.');
        }
    }

    /**
     * @param  int<0, max>  $escala
     */
    private static function escala(mixed $valor, int $escala, string $campo): BigDecimal
    {
        try {
            return Decimal::desdeEntrada($valor)->toScale($escala, RoundingMode::Unnecessary);
        } catch (RoundingNecessaryException) {
            throw new InvalidArgumentException("El {$campo} de prorrateo admite máximo {$escala} decimales.");
        }
    }
}
