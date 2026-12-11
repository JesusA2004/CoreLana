<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Datos;

use App\Dominios\Caja\Enums\TipoDenominacion;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\RoundingNecessaryException;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/**
 * Conteo físico por denominación. El total SIEMPRE lo calcula el servidor (Σ valor × cantidad).
 *
 * Entrada aceptada (API): [{"tipo": "billete", "valor": "500.00", "cantidad": 3}, ...].
 */
final readonly class ConteoEfectivo
{
    /**
     * @param  list<array{tipo: TipoDenominacion, valor: BigDecimal, cantidad: int}>  $renglones
     */
    private function __construct(public array $renglones) {}

    /**
     * @param  array<array-key, mixed>  $entrada
     */
    public static function desdeArreglo(array $entrada): self
    {
        $renglones = [];
        $vistos = [];
        foreach ($entrada as $i => $fila) {
            if (! is_array($fila)) {
                throw new InvalidArgumentException("Conteo renglón {$i}: formato inválido.");
            }
            $tipo = TipoDenominacion::tryFrom((string) ($fila['tipo'] ?? ''))
                ?? throw new InvalidArgumentException("Conteo renglón {$i}: tipo de denominación inválido.");
            $valor = Decimal::desdeEntrada($fila['valor'] ?? null);
            try {
                $valor = $valor->toScale(Decimal::ESCALA_MONTO, RoundingMode::Unnecessary);
            } catch (RoundingNecessaryException) {
                throw new InvalidArgumentException("Conteo renglón {$i}: valor con más de 2 decimales.");
            }
            $cantidad = $fila['cantidad'] ?? null;
            if (is_string($cantidad) && preg_match('/^\d{1,9}$/', $cantidad)) {
                $cantidad = (int) $cantidad;
            }
            if (! is_int($cantidad) || $cantidad < 0) {
                throw new InvalidArgumentException("Conteo renglón {$i}: la cantidad debe ser un entero >= 0.");
            }
            $clave = $tipo->value.':'.$valor;
            if (isset($vistos[$clave])) {
                throw new InvalidArgumentException("Conteo renglón {$i}: denominación {$clave} repetida.");
            }
            $vistos[$clave] = true;
            if ($cantidad > 0) {
                $renglones[] = ['tipo' => $tipo, 'valor' => $valor, 'cantidad' => $cantidad];
            }
        }

        return new self($renglones);
    }

    public static function vacio(): self
    {
        return new self([]);
    }

    public function total(): BigDecimal
    {
        $total = BigDecimal::zero()->toScale(Decimal::ESCALA_MONTO);
        foreach ($this->renglones as $r) {
            $total = $total->plus($r['valor']->multipliedBy($r['cantidad']));
        }

        return $total;
    }
}
