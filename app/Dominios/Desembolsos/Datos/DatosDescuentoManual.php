<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Datos;

use App\Dominios\Desembolsos\Enums\TipoDescuento;
use App\Dominios\Desembolsos\Excepciones\ErrorDesembolso;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\RoundingNecessaryException;
use Brick\Math\RoundingMode;
use InvalidArgumentException;

/**
 * Descuento capturado sobre una solicitud pendiente:
 *  - liquidacion_credito: creditoLiquidarUuid obligatorio; el monto lo cotiza Créditos (no se captura).
 *  - garantia_liquida / otro: monto CADENA decimal > 0 (máx. 2 decimales; un float se rechaza).
 * Los de producto (comisión, seguro, cargo inicial) vienen de las condiciones aprobadas y no se capturan.
 */
final readonly class DatosDescuentoManual
{
    public ?BigDecimal $monto;

    public function __construct(
        public TipoDescuento $tipo,
        mixed $monto = null,
        public ?string $descripcion = null,
        public ?string $creditoLiquidarUuid = null,
        public ?string $codigo = null,
    ) {
        if ($tipo === TipoDescuento::LiquidacionCredito) {
            if ($creditoLiquidarUuid === null || $creditoLiquidarUuid === '') {
                throw new ErrorDesembolso('credito_a_liquidar_requerido', 'La liquidación requiere el crédito anterior.');
            }
            $this->monto = null;

            return;
        }
        if (! $tipo->esManual()) {
            throw new ErrorDesembolso('descuento_de_producto', 'Comisiones, seguros y cargos iniciales vienen de las condiciones aprobadas del producto.');
        }
        try {
            $valor = Decimal::desdeEntrada($monto)->toScale(2, RoundingMode::Unnecessary);
        } catch (InvalidArgumentException|RoundingNecessaryException $e) {
            throw new ErrorDesembolso('monto_invalido', 'El monto debe ser una cadena decimal con máximo 2 decimales: '.$e->getMessage());
        }
        if (! $valor->isPositive()) {
            throw new ErrorDesembolso('monto_invalido', 'El monto del descuento debe ser mayor a cero.');
        }
        $this->monto = $valor;
    }
}
