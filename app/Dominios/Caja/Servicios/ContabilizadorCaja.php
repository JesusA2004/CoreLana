<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Servicios;

use App\Dominios\Caja\Acciones\InstalarReglasContablesCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Modelos\DiferenciaCaja;
use App\Dominios\Caja\Modelos\EntregaEfectivo;
use App\Dominios\Caja\Modelos\MovimientoCaja;
use App\Dominios\Caja\Modelos\TransferenciaCaja;
use App\Dominios\Contabilidad\Datos\DimensionesContables;
use App\Dominios\Contabilidad\Datos\EventoContable;
use App\Dominios\Contabilidad\Datos\TerceroContable;
use App\Dominios\Contabilidad\Modelos\Poliza;
use App\Dominios\Contabilidad\Modelos\ReglaContabilizacion;
use App\Dominios\Contabilidad\Servicios\MotorContabilizacion;
use App\Models\User;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * Contabilización SÍNCRONA (dentro de la transacción de Caja) de los hechos propios de Caja.
 * Regla de responsabilidad (docs/caja.md §7): Caja solo publica sus eventos; los pagos y
 * desembolsos en efectivo los contabiliza su dominio de origen (con medio_pago = cuenta de la caja)
 * y los fondeos/remesas los contabiliza Tesorería. Así nunca hay doble póliza.
 *
 * Eventos: caja.diferencia (plantilla base), caja.ingreso_otro, caja.egreso_autorizado,
 * caja.deposito_bancario, caja.transferencia, caja.entrega_efectivo (reglas: InstalarReglasContablesCaja).
 */
final class ContabilizadorCaja
{
    public function __construct(private readonly MotorContabilizacion $motor) {}

    public function movimiento(MovimientoCaja $movimiento, Caja $caja): ?Poliza
    {
        $evento = $movimiento->tipo->eventoContable();
        if ($evento === null) {
            return null;
        }

        $terceros = ['caja' => self::terceroCaja($caja)];
        $bancaria = $movimiento->metadatos['cuenta_bancaria_uuid'] ?? null;
        if (is_string($bancaria) && $bancaria !== '') {
            $terceros['cuenta_bancaria'] = new TerceroContable('cuenta_bancaria', null, $bancaria);
            // La contrapartida Bancos (1.1.02) exige auxiliar: la cuenta bancaria indicada en la operación.
            $terceros['contrapartida'] = $terceros['cuenta_bancaria'];
        }

        return $this->contabilizar(new EventoContable(
            empresaId: $movimiento->empresa_id,
            tipo: $evento,
            uuidOrigen: $movimiento->uuid,
            fechaContable: $movimiento->fecha_valor,
            importes: ['importe' => (string) $movimiento->monto],
            moneda: $movimiento->moneda,
            dimensiones: self::dimensiones($caja),
            terceros: $terceros,
            cuentas: array_filter([
                'caja' => $caja->cuenta_contable_efectivo,
                'contrapartida' => $movimiento->cuenta_contrapartida,
            ], fn (?string $c) => $c !== null && $c !== ''),
            concepto: mb_substr('Caja '.$caja->codigo.': '.($movimiento->concepto ?? $movimiento->tipo->value), 0, 250),
            usuarioId: $movimiento->usuario_id,
        ));
    }

    public function reversarMovimiento(MovimientoCaja $original, string $motivo, ?int $autorizadoPor, ?int $usuarioId, CarbonImmutable $fecha): ?Poliza
    {
        $evento = $original->tipo->eventoContable();
        if ($evento === null) {
            return null;
        }

        return $this->motor->reversarPorOrigen($evento, $original->uuid, $motivo, $autorizadoPor, $fecha, $usuarioId);
    }

    public function diferencia(DiferenciaCaja $diferencia, Caja $caja, User $responsable, CarbonImmutable $fecha, ?int $usuarioId): Poliza
    {
        return $this->contabilizar(new EventoContable(
            empresaId: $diferencia->empresa_id,
            tipo: 'caja.diferencia',
            uuidOrigen: $diferencia->uuid,
            fechaContable: $fecha,
            importes: [$diferencia->tipo->value => (string) $diferencia->monto],
            moneda: $caja->moneda,
            dimensiones: self::dimensiones($caja),
            terceros: [
                'caja' => self::terceroCaja($caja),
                'colaborador' => new TerceroContable('colaborador', $responsable->id, $responsable->uuid),
            ],
            cuentas: ['caja' => $caja->cuenta_contable_efectivo],
            concepto: "Diferencia de caja {$caja->codigo} ({$diferencia->tipo->value})",
            usuarioId: $usuarioId,
        ));
    }

    public function transferencia(TransferenciaCaja $transferencia, Caja $origen, Caja $destino, CarbonImmutable $fecha, ?int $usuarioId): Poliza
    {
        return $this->contabilizar(new EventoContable(
            empresaId: $transferencia->empresa_id,
            tipo: 'caja.transferencia',
            uuidOrigen: $transferencia->uuid,
            fechaContable: $fecha,
            importes: ['efectivo' => (string) $transferencia->monto],
            moneda: $transferencia->moneda,
            dimensiones: self::dimensiones($destino),
            terceros: [
                'caja_origen' => self::terceroCaja($origen),
                'caja_destino' => self::terceroCaja($destino),
            ],
            cuentas: [
                'caja_origen' => $origen->cuenta_contable_efectivo,
                'caja_destino' => $destino->cuenta_contable_efectivo,
            ],
            concepto: "Transferencia de efectivo {$transferencia->folio}: {$origen->codigo} → {$destino->codigo}",
            usuarioId: $usuarioId,
        ));
    }

    /** Entrega recibida: cargo a la cuenta de la bóveda, abono a la de la caja que entrega. */
    public function entrega(EntregaEfectivo $entrega, Caja $caja, Caja $boveda, BigDecimal $monto, CarbonImmutable $fecha, ?int $usuarioId): Poliza
    {
        return $this->contabilizar(new EventoContable(
            empresaId: $entrega->empresa_id,
            tipo: 'caja.entrega_efectivo',
            uuidOrigen: $entrega->uuid,
            fechaContable: $fecha,
            importes: ['efectivo' => (string) $monto],
            moneda: $entrega->moneda,
            dimensiones: self::dimensiones($caja),
            terceros: [
                'caja' => self::terceroCaja($caja),
                'boveda' => self::terceroCaja($boveda),
            ],
            cuentas: [
                'caja' => $caja->cuenta_contable_efectivo,
                'boveda' => $boveda->cuenta_contable_efectivo,
            ],
            concepto: "Entrega de efectivo {$entrega->folio}: {$caja->codigo} → {$boveda->codigo}",
            usuarioId: $usuarioId,
        ));
    }

    /**
     * ADR 0006: una entrega, ingreso o depósito de caja nunca se detiene porque la empresa no instaló las
     * reglas plantilla de Caja: si faltan, se instalan (idempotente, auditado) antes de contabilizar.
     */
    private function contabilizar(EventoContable $evento): Poliza
    {
        if (isset(InstalarReglasContablesCaja::REGLAS[$evento->tipo])
            && ! ReglaContabilizacion::query()->where('evento', $evento->tipo)->whereNull('producto_id')->whereNull('version_producto_id')->exists()) {
            app(InstalarReglasContablesCaja::class)->ejecutar();
        }

        return $this->motor->contabilizar($evento);
    }

    private static function terceroCaja(Caja $caja): TerceroContable
    {
        return new TerceroContable('caja', $caja->id, $caja->uuid);
    }

    private static function dimensiones(Caja $caja): DimensionesContables
    {
        return new DimensionesContables(sucursalId: $caja->sucursal_id, nodoId: $caja->nodo_operativo_id);
    }
}
