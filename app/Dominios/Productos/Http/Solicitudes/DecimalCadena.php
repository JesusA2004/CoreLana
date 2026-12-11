<?php

namespace App\Dominios\Productos\Http\Solicitudes;

use App\Nucleo\Dinero\Decimal;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * Regla: el valor debe llegar como CADENA decimal no negativa con a lo más $escala decimales.
 * Rechaza números JSON (float o int) para cantidades financieras: el cliente no debe pasar
 * por punto flotante en ningún momento.
 */
final readonly class DecimalCadena implements ValidationRule
{
    public function __construct(private int $escala = 2, private ?string $maximo = null) {}

    public static function monto(): self
    {
        return new self(2);
    }

    public static function tasa(): self
    {
        return new self(12);
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value)) {
            $fail('El campo :attribute debe enviarse como cadena decimal (p. ej. "1500.00"), no como número.');

            return;
        }

        $patron = $this->escala === 0 ? '/^\d{1,22}$/' : '/^\d{1,22}(\.\d{1,'.$this->escala.'})?$/';
        if (! preg_match($patron, $value)) {
            $fail("El campo :attribute debe ser un decimal no negativo con a lo más {$this->escala} decimales.");

            return;
        }

        if ($this->maximo !== null && Decimal::de($value)->isGreaterThan(Decimal::de($this->maximo))) {
            $fail("El campo :attribute no puede ser mayor que {$this->maximo}.");
        }
    }
}
