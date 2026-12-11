<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Datos;

use Brick\Math\BigDecimal;

/**
 * Saldos derivados de movimientos_caja (nunca del cliente).
 *
 * porMedio: medio => [entradas, salidas, neto]; porTipo: tipo => [naturaleza => total].
 */
final readonly class SaldosSesion
{
    /**
     * @param  array<string, array{entradas: BigDecimal, salidas: BigDecimal, neto: BigDecimal}>  $porMedio
     * @param  array<string, array<string, BigDecimal>>  $porTipo
     */
    public function __construct(
        public BigDecimal $efectivo,
        public array $porMedio,
        public array $porTipo,
        public int $movimientos,
        public ?int $ultimoMovimientoId,
    ) {}

    /**
     * @return array{efectivo_esperado: string, por_medio: array<string, array{entradas: string, salidas: string, neto: string}>, por_tipo: array<string, array<string, string>>, movimientos: int}
     */
    public function aArreglo(): array
    {
        $porMedio = [];
        foreach ($this->porMedio as $medio => $t) {
            $porMedio[$medio] = ['entradas' => (string) $t['entradas'], 'salidas' => (string) $t['salidas'], 'neto' => (string) $t['neto']];
        }
        $porTipo = [];
        foreach ($this->porTipo as $tipo => $naturalezas) {
            $porTipo[$tipo] = array_map(fn (BigDecimal $v) => (string) $v, $naturalezas);
        }

        return [
            'efectivo_esperado' => (string) $this->efectivo,
            'por_medio' => $porMedio,
            'por_tipo' => $porTipo,
            'movimientos' => $this->movimientos,
        ];
    }
}
