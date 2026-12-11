<?php

namespace App\Dominios\Tesoreria\Servicios;

use App\Dominios\Tesoreria\Datos\LineaEstadoCuenta;
use App\Dominios\Tesoreria\Modelos\LayoutEstadoCuenta;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\RoundingNecessaryException;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Convierte las celdas de una fila en LineaEstadoCuenta según el layout.
 * Importes: cadenas con separadores configurables, "$", espacios, negativos con "-" o paréntesis.
 * Las celdas numéricas de XLSX llegan como float: se convierten a su representación decimal más
 * corta y se rechazan si tienen más de 2 decimales (nunca se redondea en silencio).
 */
final class InterpreteLineaEstadoCuenta
{
    /**
     * @param  list<mixed>  $celdas
     *
     * @throws InvalidArgumentException con el motivo legible
     */
    public function interpretar(int $numeroLinea, array $celdas, LayoutEstadoCuenta $layout): LineaEstadoCuenta
    {
        $mapeo = $layout->mapeo;
        $valor = fn (string $campo) => isset($mapeo[$campo]) ? ($celdas[(int) $mapeo[$campo]] ?? null) : null;

        $fechaOperacion = $this->fecha($valor('fecha_operacion'), $layout->formato_fecha, 'fecha_operacion');
        $fechaValor = isset($mapeo['fecha_valor']) && $this->texto($valor('fecha_valor')) !== ''
            ? $this->fecha($valor('fecha_valor'), $layout->formato_fecha, 'fecha_valor')
            : $fechaOperacion;

        $concepto = $this->texto($valor('concepto'));
        if ($concepto === '') {
            throw new InvalidArgumentException('El concepto está vacío.');
        }
        $referencia = $this->texto($valor('referencia'));

        if (isset($mapeo['monto'])) {
            $monto = $this->importe($valor('monto'), $layout, 'monto') ?? throw new InvalidArgumentException('El monto está vacío.');
            $cargo = $monto->isNegative() ? $monto->abs() : BigDecimal::zero();
            $abono = $monto->isPositive() ? $monto : BigDecimal::zero();
        } else {
            $cargo = $this->importe($valor('cargo'), $layout, 'cargo') ?? BigDecimal::zero();
            $abono = $this->importe($valor('abono'), $layout, 'abono') ?? BigDecimal::zero();
            if ($cargo->isNegative() || $abono->isNegative()) {
                throw new InvalidArgumentException('Cargo y abono no pueden ser negativos en columnas separadas.');
            }
        }

        if ($cargo->isPositive() === $abono->isPositive()) {
            throw new InvalidArgumentException('La línea debe tener exactamente uno de cargo o abono mayor a cero.');
        }

        return new LineaEstadoCuenta(
            numeroLinea: $numeroLinea,
            fechaOperacion: $fechaOperacion,
            fechaValor: $fechaValor,
            concepto: mb_substr($concepto, 0, 500),
            referencia: $referencia !== '' ? mb_substr($referencia, 0, 100) : null,
            cargo: $cargo->toScale(2),
            abono: $abono->toScale(2),
            saldo: isset($mapeo['saldo']) ? $this->importe($valor('saldo'), $layout, 'saldo')?->toScale(2) : null,
        );
    }

    private function fecha(mixed $valor, string $formato, string $campo): CarbonImmutable
    {
        if ($valor instanceof DateTimeInterface) {
            return CarbonImmutable::createFromFormat('Y-m-d', $valor->format('Y-m-d'))?->startOfDay()
                ?? throw new InvalidArgumentException("Fecha inválida en {$campo}.");
        }

        // Celda XLSX con fecha serial de Excel (días desde 1899-12-30) sin estilo de fecha.
        if ((is_int($valor) || is_float($valor)) && $valor > 0 && $valor < 2958466) {
            return CarbonImmutable::create(1899, 12, 30)->addDays((int) floor($valor))->startOfDay();
        }

        $texto = $this->texto($valor);
        try {
            $fecha = $texto !== '' ? CarbonImmutable::createFromFormat('!'.$formato, $texto) : false;
        } catch (\Throwable) {
            $fecha = false;
        }
        if ($fecha === false || $fecha === null || $fecha->format($formato) !== $texto) {
            throw new InvalidArgumentException("Fecha inválida en {$campo}: [{$texto}] (formato esperado {$formato}).");
        }

        return $fecha;
    }

    private function importe(mixed $valor, LayoutEstadoCuenta $layout, string $campo): ?BigDecimal
    {
        if ($valor === null || $valor === '') {
            return null;
        }

        if (is_int($valor)) {
            return BigDecimal::of($valor);
        }
        if (is_float($valor)) {
            // Celda numérica de XLSX: representación decimal más corta que reproduce el valor
            // almacenado (var_export usa serialize_precision = -1). Sin notación científica.
            $texto = var_export($valor, true);
            if (! preg_match('/^-?\d+(\.\d+)?$/', $texto)) {
                throw new InvalidArgumentException("Importe inválido en {$campo}: [{$texto}].");
            }

            return $this->escala2(BigDecimal::of($texto), $campo, $texto);
        }

        $texto = trim($this->texto($valor));
        if ($texto === '') {
            return null;
        }

        $negativo = false;
        if (preg_match('/^\((.*)\)$/', $texto, $m)) {
            $negativo = true;
            $texto = $m[1];
        }
        $texto = str_replace(['$', ' ', "\u{00A0}", 'MXN', 'USD'], '', $texto);
        if (str_ends_with($texto, '-')) {
            $negativo = true;
            $texto = substr($texto, 0, -1);
        }
        if (str_starts_with($texto, '-')) {
            $negativo = ! $negativo;
            $texto = substr($texto, 1);
        }
        if ($layout->separador_miles !== '') {
            $texto = str_replace($layout->separador_miles, '', $texto);
        }
        if ($layout->separador_decimal !== '.') {
            $texto = str_replace($layout->separador_decimal, '.', $texto);
        }
        if (! preg_match('/^\d+(\.\d+)?$/', $texto)) {
            throw new InvalidArgumentException("Importe inválido en {$campo}: [{$valor}].");
        }

        $numero = $this->escala2(BigDecimal::of($texto), $campo, $texto);

        return $negativo ? $numero->negated() : $numero;
    }

    private function escala2(BigDecimal $numero, string $campo, string $original): BigDecimal
    {
        try {
            return $numero->toScale(2, RoundingMode::Unnecessary);
        } catch (RoundingNecessaryException) {
            throw new InvalidArgumentException("El importe de {$campo} [{$original}] tiene más de 2 decimales.");
        }
    }

    private function texto(mixed $valor): string
    {
        if ($valor === null) {
            return '';
        }
        if ($valor instanceof DateTimeInterface) {
            return $valor->format('Y-m-d');
        }

        return is_scalar($valor) ? trim((string) $valor) : '';
    }
}
