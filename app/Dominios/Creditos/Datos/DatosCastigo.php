<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Datos;

use App\Dominios\Creditos\Excepciones\ErrorCredito;
use App\Dominios\Creditos\Servicios\FechaNegocio;
use App\Models\User;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\RoundingNecessaryException;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Castigo (write-off) de un crédito (API para Reestructuras). El saldo NO se borra del libro: queda
 * para cobranza (los pagos posteriores se aplican como recuperación de cartera castigada) y se
 * registra en cuentas de orden (evento contable castigo.aplicado).
 *
 * $capitalNoReservado: parte del capital sin estimación preventiva (se lleva a quebrantos).
 * La autorización (dual, segregación) la valida el llamador (Reestructuras).
 */
final readonly class DatosCastigo
{
    public CarbonImmutable $fecha;

    public BigDecimal $capitalNoReservado;

    public function __construct(
        public string $creditoUuid,
        CarbonImmutable|string $fecha,
        public string $origenUuid,
        public string $motivo,
        public User $operador,
        public ?User $autorizadoPor = null,
        mixed $capitalNoReservado = '0',
    ) {
        if (mb_strlen(trim($motivo)) < 5) {
            throw new ErrorCredito('motivo_requerido', 'El motivo del castigo es obligatorio.');
        }
        try {
            $this->fecha = $fecha instanceof CarbonImmutable ? $fecha->startOfDay() : FechaNegocio::de($fecha);
        } catch (\Throwable) {
            throw new ErrorCredito('fecha_invalida', 'Fecha inválida.');
        }
        try {
            $this->capitalNoReservado = Decimal::desdeEntrada($capitalNoReservado)->toScale(2, RoundingMode::Unnecessary);
        } catch (InvalidArgumentException|RoundingNecessaryException $e) {
            throw new ErrorCredito('monto_invalido', 'El capital no reservado debe ser una cadena decimal con máximo 2 decimales.');
        }
        if ($this->capitalNoReservado->isNegative()) {
            throw new ErrorCredito('monto_invalido', 'El capital no reservado no puede ser negativo.');
        }
    }
}
