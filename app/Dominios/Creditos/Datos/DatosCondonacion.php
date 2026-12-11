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
 * Condonación (clase CONDONACION) de un monto sobre las categorías indicadas, aplicado en el orden
 * de prelación del producto sobre las cuotas con saldo (más antigua primero). La autoriza otra
 * persona (autorizadoPor ≠ solicitante) con el permiso creditos.condonacion.autorizar y límite por monto.
 */
final readonly class DatosCondonacion
{
    public BigDecimal $monto;

    public CarbonImmutable $fechaValor;

    /**
     * @param  list<CategoriaConcepto>  $categorias  vacío = todas
     */
    public function __construct(
        public string $creditoUuid,
        mixed $monto,
        CarbonImmutable|string $fechaValor,
        public string $origenUuid,
        public string $motivo,
        public User $solicitante,
        public User $autorizadoPor,
        public array $categorias = [],
        public string $operacion = 'acuerdo_cliente',
        public bool $soloVencidas = false,
    ) {
        try {
            $this->monto = Decimal::desdeEntrada($monto)->toScale(2, RoundingMode::Unnecessary);
        } catch (InvalidArgumentException|RoundingNecessaryException $e) {
            throw new ErrorCredito('monto_invalido', 'El monto debe ser una cadena decimal con máximo 2 decimales: '.$e->getMessage());
        }
        if (! $this->monto->isPositive()) {
            throw new ErrorCredito('monto_invalido', 'El monto a condonar debe ser mayor a cero.');
        }
        $this->fechaValor = is_string($fechaValor) ? CarbonImmutable::createFromFormat('!Y-m-d', $fechaValor) ?: throw new ErrorCredito('fecha_invalida', 'Fecha valor inválida.') : $fechaValor->startOfDay();
    }
}
