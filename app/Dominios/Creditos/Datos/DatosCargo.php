<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Datos;

use App\Dominios\Creditos\Enums\CategoriaConcepto;
use App\Dominios\Creditos\Excepciones\ErrorCredito;
use App\Models\User;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\RoundingNecessaryException;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Cargo exigible causado por un evento (gastos de cobranza, penalización por atraso, acuerdo con
 * cliente). Se suma a la cuota exigible más antigua con vencimiento ≥ fecha valor (o a la última).
 * aplicaIva: calcula el IVA con la tasa de la versión de condiciones.
 */
final readonly class DatosCargo
{
    public BigDecimal $monto;

    public CarbonImmutable $fechaValor;

    public function __construct(
        public string $creditoUuid,
        public CategoriaConcepto $categoria,
        public string $codigo,
        mixed $monto,
        CarbonImmutable|string $fechaValor,
        public string $origenUuid,
        public ?User $operador = null,
        public bool $aplicaIva = true,
        public string $operacion = 'gastos_cobranza',
        public bool $esComision = false,
    ) {
        if (! in_array($categoria, [CategoriaConcepto::CargoEvento, CategoriaConcepto::CargoVencimiento, CategoriaConcepto::CargoInicial], true)) {
            throw new ErrorCredito('categoria_invalida', 'Solo se registran cargos de evento, de vencimiento o de inicio.');
        }
        if (! preg_match('/^[a-z0-9][a-z0-9_]{1,59}$/', $codigo)) {
            throw new ErrorCredito('codigo_invalido', 'Código de cargo inválido.');
        }
        try {
            $this->monto = Decimal::desdeEntrada($monto)->toScale(2, RoundingMode::Unnecessary);
        } catch (InvalidArgumentException|RoundingNecessaryException $e) {
            throw new ErrorCredito('monto_invalido', 'El monto debe ser una cadena decimal con máximo 2 decimales: '.$e->getMessage());
        }
        if (! $this->monto->isPositive()) {
            throw new ErrorCredito('monto_invalido', 'El cargo debe ser mayor a cero.');
        }
        $this->fechaValor = is_string($fechaValor) ? CarbonImmutable::createFromFormat('!Y-m-d', $fechaValor) ?: throw new ErrorCredito('fecha_invalida', 'Fecha valor inválida.') : $fechaValor->startOfDay();
    }
}
