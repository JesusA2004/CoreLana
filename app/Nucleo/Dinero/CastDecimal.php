<?php

namespace App\Nucleo\Dinero;

use Brick\Math\BigDecimal;
use Brick\Math\BigNumber;
use Brick\Math\Exception\RoundingNecessaryException;
use Brick\Math\RoundingMode;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * Cast Eloquent para columnas NUMERIC.
 *
 * Uso:  'monto' => CastDecimal::class.':2'   |   'tasa' => CastDecimal::class.':12'
 *
 * Lee como BigDecimal y escribe como cadena exacta con la escala indicada.
 * Al escribir NO redondea silenciosamente: si el valor tiene más decimales que la
 * escala de la columna se lanza excepción (el redondeo es una decisión de negocio).
 *
 * @implements CastsAttributes<BigDecimal|null, BigNumber|int|string|null>
 */
final class CastDecimal implements CastsAttributes
{
    /** @var int<0, max> */
    private int $escala;

    public function __construct(int|string $escala = Decimal::ESCALA_MONTO)
    {
        $valor = (int) $escala;
        if ($valor < 0) {
            throw new InvalidArgumentException("La escala decimal no puede ser negativa: [{$escala}]");
        }

        $this->escala = $valor;
    }

    public function get(Model $model, string $key, mixed $value, array $attributes): ?BigDecimal
    {
        if ($value === null) {
            return null;
        }

        return BigDecimal::of((string) $value);
    }

    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        $decimal = Decimal::desdeEntrada($value);

        try {
            return (string) $decimal->toScale($this->escala, RoundingMode::Unnecessary);
        } catch (RoundingNecessaryException) {
            throw new InvalidArgumentException(
                "El atributo [{$key}] admite {$this->escala} decimales; redondee explícitamente antes de asignar [{$decimal}]."
            );
        }
    }
}
