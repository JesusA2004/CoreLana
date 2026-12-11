<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Datos;

use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Datos del pago de un gasto autorizado.
 *
 *  - Efectivo (efectivo_caja): sale de la caja PROPIA del pagador (ServicioCaja::cajaOperativaDe) como
 *    `egreso_autorizado`. Caja exige un supervisor distinto del pagador con caja.egreso.autorizar:
 *    autorizadorCaja (cabecera X-Autorizacion-Supervisor) o, si no se envía, el último autorizador del gasto.
 *  - Banco (transferencia, cheque, tarjeta_empresa): cuentaBancariaId (o la del gasto), referencia y fechaPago
 *    (por omisión hoy en la zona de la empresa). Queda como operación conciliable de Tesorería.
 */
final readonly class DatosPagoGasto
{
    public ?CarbonImmutable $fechaPago;

    public function __construct(
        public ?int $cuentaBancariaId = null,
        public ?string $referencia = null,
        DateTimeInterface|string|null $fechaPago = null,
        public ?User $autorizadorCaja = null,
    ) {
        $this->fechaPago = match (true) {
            $fechaPago === null => null,
            is_string($fechaPago) => CarbonImmutable::createFromFormat('!Y-m-d', $fechaPago) ?: throw new InvalidArgumentException('fecha_pago inválida.'),
            default => CarbonImmutable::instance($fechaPago)->startOfDay(),
        };
    }
}
