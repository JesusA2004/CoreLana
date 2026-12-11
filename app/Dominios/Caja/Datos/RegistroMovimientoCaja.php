<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Datos;

use App\Dominios\Caja\Enums\MedioCaja;
use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Models\User;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Brick\Math\BigNumber;
use Brick\Math\Exception\RoundingNecessaryException;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use InvalidArgumentException;

/**
 * Contrato público para registrar un movimiento en una sesión de caja
 * (ServicioCaja::registrarMovimiento). Ver docs/caja.md §5.
 *
 *  - sesionUuid:   sesión de caja ABIERTA donde entra/sale el dinero.
 *  - tipo:         uno de TipoMovimientoCaja::registrablesExternamente().
 *  - monto:        > 0, máximo 2 decimales (string|int|BigNumber; float se rechaza).
 *  - medio:        efectivo afecta el saldo de efectivo; los demás medios solo se registran para el corte.
 *  - usuario:      quien opera (debe ser el dueño de la sesión o tener caja.sesion.operar_otras en la caja).
 *  - origenTipo / origenUuid: hecho de origen (pago, desembolso, fondeo, remesa…). Obligatorios para
 *                  ingreso_pago, desembolso_efectivo, fondeo_entrada y remesa_salida. Llave de idempotencia:
 *                  el mismo (origenTipo, origenUuid, tipo) devuelve el movimiento ya registrado.
 *  - fechaValor:   fecha económica (default: fecha operativa de la sesión).
 *  - autorizadoPor: supervisor (distinto del operador) para egreso_autorizado/retiro_autorizado.
 *  - cuentaContrapartida: código contable para ingreso_otro/egreso/retiro/depósito (los contabiliza Caja).
 *  - moneda:       si se indica debe coincidir con la de la caja.
 */
final readonly class RegistroMovimientoCaja
{
    public BigDecimal $monto;

    public ?CarbonImmutable $fechaValor;

    /**
     * @param  array<string, mixed>  $metadatos  Solo escalares/arrays; sin PII completa.
     */
    public function __construct(
        public string $sesionUuid,
        public TipoMovimientoCaja $tipo,
        BigNumber|int|string|float $monto, // float solo se admite en la firma para rechazarlo con mensaje claro
        public MedioCaja $medio,
        public User $usuario,
        public ?string $origenTipo = null,
        public ?string $origenUuid = null,
        DateTimeInterface|string|null $fechaValor = null,
        public ?string $concepto = null,
        public ?User $autorizadoPor = null,
        public ?string $cuentaContrapartida = null,
        public ?string $moneda = null,
        public array $metadatos = [],
        public ?int $rutaId = null,
        public ?int $coberturaId = null,
    ) {
        $valor = Decimal::desdeEntrada($monto);
        if (! $valor->isPositive()) {
            throw new InvalidArgumentException('El monto del movimiento de caja debe ser mayor a cero.');
        }
        try {
            $this->monto = $valor->toScale(Decimal::ESCALA_MONTO, RoundingMode::Unnecessary);
        } catch (RoundingNecessaryException) {
            throw new InvalidArgumentException('El monto del movimiento de caja admite máximo 2 decimales.');
        }

        if ($origenUuid !== null && ! preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $origenUuid)) {
            throw new InvalidArgumentException('origenUuid debe ser un UUID.');
        }
        if (($origenTipo === null) !== ($origenUuid === null)) {
            throw new InvalidArgumentException('origenTipo y origenUuid se informan juntos.');
        }
        if ($origenTipo !== null && ! preg_match('/^[a-z][a-z0-9_]{1,39}$/', $origenTipo)) {
            throw new InvalidArgumentException('origenTipo inválido.');
        }

        $this->fechaValor = match (true) {
            $fechaValor === null => null,
            is_string($fechaValor) => CarbonImmutable::createFromFormat('!Y-m-d', $fechaValor) ?: throw new InvalidArgumentException('fechaValor inválida.'),
            default => CarbonImmutable::instance($fechaValor)->startOfDay(),
        };
    }
}
