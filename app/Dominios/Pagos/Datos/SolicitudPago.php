<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Datos;

use App\Dominios\Creditos\Enums\EstrategiaExcedente;
use App\Dominios\Pagos\Enums\CanalPago;
use App\Dominios\Pagos\Excepciones\ErrorPago;
use App\Models\User;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\Exception\MathException;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use InvalidArgumentException;

/**
 * Entrada normalizada de ServicioPagos::registrar() (la construyen DatosPagoCaja, DatosPagoCampo,
 * DatosPagoBancario y la importación). monto: cadena decimal > 0 con máximo 2 decimales; un float
 * se rechaza (error pagos.monto_invalido). El crédito puede venir por uuid o por número de contrato;
 * si no se reconoce, el pago se registra igual y queda en revisión (ADR 0006).
 */
final readonly class SolicitudPago
{
    public BigDecimal $monto;

    public CarbonImmutable $fechaValor;

    public function __construct(
        public CanalPago $canal,
        mixed $monto,
        CarbonImmutable|string $fechaValor,
        public string $medioCodigo,
        public ?User $operador,
        public ?string $creditoUuid = null,
        public ?string $numeroContrato = null,
        public ?string $origenOfflineUuid = null,
        public ?CarbonImmutable $capturadoEn = null,
        public ?int $dispositivoId = null,
        public ?string $cajaUuid = null,
        public ?string $referencia = null,
        public ?string $referenciaExterna = null,
        public string $operacion = 'pago_contrato',
        public EstrategiaExcedente $estrategiaExcedente = EstrategiaExcedente::PagoAdelantado,
        public ?int $cuentaBancariaId = null,
        public ?int $movimientoBancarioId = null,
        public ?int $importacionId = null,
        public ?int $filaImportacion = null,
        public ?string $folioTicket = null,
    ) {
        try {
            $this->monto = Decimal::desdeEntrada($monto)->toScale(2, RoundingMode::Unnecessary);
        } catch (InvalidArgumentException|MathException $e) {
            throw new ErrorPago('monto_invalido', 'El monto debe ser una cadena decimal con máximo 2 decimales (no se aceptan float).', ['detalle' => $e->getMessage()]);
        }
        if (! $this->monto->isPositive()) {
            throw new ErrorPago('monto_invalido', 'El monto del pago debe ser mayor a cero.');
        }
        if ($fechaValor instanceof CarbonImmutable) {
            $this->fechaValor = $fechaValor->startOfDay();
        } else {
            $fecha = preg_match('/^\d{4}-\d{2}-\d{2}$/', $fechaValor) === 1 ? CarbonImmutable::createFromFormat('!Y-m-d', $fechaValor) : false;
            if (! $fecha instanceof CarbonImmutable || $fecha->toDateString() !== $fechaValor) {
                throw new ErrorPago('fecha_invalida', 'La fecha valor debe tener formato Y-m-d.');
            }
            $this->fechaValor = $fecha;
        }
        if ($creditoUuid === null && ($numeroContrato === null || trim($numeroContrato) === '') && $movimientoBancarioId === null && $importacionId === null) {
            throw new ErrorPago('credito_requerido', 'Indique el crédito (uuid o número de contrato).');
        }
        if ($origenOfflineUuid !== null && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $origenOfflineUuid) !== 1) {
            throw new ErrorPago('origen_invalido', 'El uuid de la operación offline no es válido.');
        }
    }
}
