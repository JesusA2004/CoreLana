<?php

namespace App\Dominios\Contabilidad\Datos;

use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\RoundingNecessaryException;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/**
 * Renglón a agregar a una póliza borrador. Exactamente uno de cargo/abono > 0.
 * moneda/tipoCambio NULL = los de la póliza. importeMonedaBase NULL = se calcula
 * (cargo+abono) * tipoCambio redondeado a 2 decimales (HalfUp).
 */
final readonly class DatosPartida
{
    public BigDecimal $cargo;

    public BigDecimal $abono;

    public function __construct(
        public int $cuentaId,
        BigDecimal|string|int $cargo = '0',
        BigDecimal|string|int $abono = '0',
        public ?string $descripcion = null,
        public ?TerceroContable $tercero = null,
        public ?DimensionesContables $dimensiones = null,
        public ?string $moneda = null,
        public ?BigDecimal $tipoCambio = null,
        public ?BigDecimal $importeMonedaBase = null,
    ) {
        $this->cargo = self::monto($cargo, 'cargo');
        $this->abono = self::monto($abono, 'abono');

        if ($this->cargo->isPositive() === $this->abono->isPositive()) {
            throw new InvalidArgumentException('Cada partida debe tener exactamente uno de cargo o abono mayor a cero.');
        }
    }

    public function importe(): BigDecimal
    {
        return $this->cargo->plus($this->abono);
    }

    private static function monto(BigDecimal|string|int $valor, string $campo): BigDecimal
    {
        $decimal = Decimal::desdeEntrada($valor);
        if ($decimal->isNegative()) {
            throw new InvalidArgumentException("El {$campo} no puede ser negativo.");
        }

        try {
            return $decimal->toScale(Decimal::ESCALA_MONTO, RoundingMode::Unnecessary);
        } catch (RoundingNecessaryException) {
            throw new InvalidArgumentException("El {$campo} admite como máximo 2 decimales: [{$decimal}].");
        }
    }
}
