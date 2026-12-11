<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Servicios;

use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Servicios\ServicioCaja;
use App\Dominios\Contabilidad\Modelos\CuentaContable;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Servicios\ServicioCredito;
use App\Dominios\Pagos\Enums\EstadoPago;
use App\Dominios\Pagos\Enums\EstadoReversoPago;
use App\Dominios\Pagos\Excepciones\ErrorPago;
use App\Dominios\Pagos\Modelos\AplicacionPago;
use App\Dominios\Pagos\Modelos\MedioPago;
use App\Dominios\Pagos\Modelos\Pago;
use App\Dominios\Pagos\Modelos\ReversoPago;
use App\Dominios\Pagos\Permisos;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Folios\Folios;
use App\Nucleo\Outbox\Outbox;
use App\Nucleo\Seguridad\Autorizador;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Reverso de pagos con autorización dual: una persona solicita (pagos.reverso.solicitar) y OTRA
 * autoriza (pagos.reverso.autorizar, Autorizador::verificarAprobacion con monto y segregación). Al
 * autorizar, en una sola transacción y con el orden crédito → pago → sesión de caja:
 *  - ServicioCredito::reversarAplicacion (restaura exactamente la proyección y contabiliza pago.reversado),
 *  - reverso del movimiento de caja (si la sesión sigue abierta; si no, queda observación y alerta),
 *  - filas de aplicaciones_pago negadas (clase REVERSO), pago → reversado, outbox pagos.pago_reversado.
 * El original nunca se modifica en sus importes: el reverso lo compensa.
 */
final class ServicioReversosPago
{
    public const SERIE = 'reverso_pago';

    public function __construct(
        private readonly ServicioCredito $creditos,
        private readonly ServicioCaja $caja,
        private readonly Autorizador $autorizador,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
        private readonly Folios $folios,
        private readonly ServicioPagos $pagos,
    ) {}

    public function solicitar(string $pagoUuid, string $motivo, User $solicitante): ReversoPago
    {
        if (mb_strlen(trim($motivo)) < 5) {
            throw new ErrorPago('motivo_requerido', 'El motivo del reverso es obligatorio (mínimo 5 caracteres).');
        }

        return DB::transaction(function () use ($pagoUuid, $motivo, $solicitante) {
            /** @var Pago|null $pago */
            $pago = Pago::query()->where('uuid', $pagoUuid)->lockForUpdate()->first();
            if ($pago === null) {
                throw ErrorPago::noEncontrado();
            }
            if (! $pago->estado->estaAplicado()) {
                throw new ErrorPago('pago_no_reversable', "Solo se reversan pagos aplicados (estado actual: {$pago->estado->value}).", null, 409);
            }
            /** @var ReversoPago|null $vivo */
            $vivo = ReversoPago::query()->where('pago_id', $pago->id)->whereIn('estado', [EstadoReversoPago::Solicitado->value, EstadoReversoPago::Ejecutado->value])->first();
            if ($vivo !== null) {
                throw new ErrorPago('reverso_existente', 'El pago ya tiene un reverso solicitado o ejecutado.', ['reverso_uuid' => $vivo->uuid], 409);
            }
            $reverso = ReversoPago::query()->create([
                'pago_id' => $pago->id,
                'monto' => $pago->monto,
                'motivo' => mb_substr(trim($motivo), 0, 500),
                'estado' => EstadoReversoPago::Solicitado,
                'solicitado_por' => $solicitante->id,
                'solicitado_en' => CarbonImmutable::now(),
            ]);
            $this->auditoria->registrar('pagos.reverso.solicitado', $reverso, null, ['pago' => $pago->folio, 'monto' => (string) $pago->monto], ['motivo' => $motivo]);
            $this->outbox->registrar('pagos.reverso_solicitado', 'reverso_pago', $reverso->id, [
                'reverso_uuid' => $reverso->uuid, 'pago_uuid' => $pago->uuid, 'monto' => (string) $pago->monto,
                'sucursal_id' => $pago->sucursal_id, 'solicitado_por' => $solicitante->id,
            ]);

            return $reverso;
        });
    }

    public function autorizar(string $reversoUuid, User $autorizador): ReversoPago
    {
        return DB::transaction(function () use ($reversoUuid, $autorizador) {
            /** @var ReversoPago|null $reverso */
            $reverso = ReversoPago::query()->where('uuid', $reversoUuid)->first();
            if ($reverso === null) {
                throw ErrorPago::noEncontrado('Reverso');
            }
            /** @var Pago $pago */
            $pago = Pago::query()->findOrFail($reverso->pago_id);

            // Orden de candados: crédito → pago → (reverso) → sesión de caja.
            /** @var Credito $credito */
            $credito = Credito::query()->whereKey($pago->credito_id)->lockForUpdate()->firstOrFail();
            /** @var Pago $pago */
            $pago = Pago::query()->whereKey($pago->id)->lockForUpdate()->firstOrFail();
            /** @var ReversoPago $reverso */
            $reverso = ReversoPago::query()->whereKey($reverso->id)->lockForUpdate()->firstOrFail();
            if ($reverso->estado === EstadoReversoPago::Ejecutado) {
                return $reverso;
            }
            if ($reverso->estado !== EstadoReversoPago::Solicitado) {
                throw new ErrorPago('reverso_no_pendiente', "El reverso está {$reverso->estado->value}.", null, 409);
            }
            if ($autorizador->id === $reverso->solicitado_por) {
                throw new ErrorPago('segregacion', 'Quien solicita el reverso no puede autorizarlo.', null, 403);
            }
            $this->autorizador->verificarAprobacion($autorizador, $reverso->solicitado_por, Permisos::REVERSO_AUTORIZAR, $pago->ambito(), $pago->monto);
            if (! $pago->estado->estaAplicado()) {
                throw new ErrorPago('pago_no_reversable', "El pago ya no está aplicado ({$pago->estado->value}).", null, 409);
            }

            $observaciones = [];
            $resultado = $this->creditos->reversarAplicacion($pago->uuid, $reverso->motivo, $autorizador, 'pago', $this->cuentaMedio($pago), $credito->uuid);

            $movimientoCajaId = null;
            if ($pago->movimiento_caja_id !== null) {
                try {
                    $movimientoCajaId = DB::transaction(fn () => $this->caja->reversarMovimientoDeOrigen('pago', $pago->uuid, TipoMovimientoCaja::IngresoPago, $autorizador, $reverso->motivo)->id);
                } catch (ErrorCaja $e) {
                    // La sesión del cobro ya se cerró/entregó: el efectivo se ajusta por tesorería con alerta.
                    $observaciones[] = ObservacionesPago::de('reverso_caja_pendiente', ObservacionesPago::mensaje('reverso_caja_pendiente').' ('.$e->codigo.')');
                    $this->outbox->registrar('pagos.reverso_caja_pendiente', 'pago', $pago->id, [
                        'pago_uuid' => $pago->uuid, 'reverso_uuid' => $reverso->uuid, 'monto' => (string) $pago->monto,
                        'caja_id' => $pago->caja_id, 'sesion_caja_id' => $pago->sesion_caja_id, 'motivo' => $e->codigo,
                    ]);
                }
            }

            $ahora = CarbonImmutable::now();
            $this->negarAplicaciones($pago, $reverso, $ahora);

            $reverso->forceFill([
                'estado' => EstadoReversoPago::Ejecutado,
                'folio' => $this->folios->siguiente(self::SERIE, (string) ($pago->sucursal_id ?? 0), 'V'.($pago->sucursal_id ?? 0).'-', 8),
                'autorizado_por' => $autorizador->id,
                'autorizado_en' => $ahora,
                'registrado_en' => $ahora,
                'movimiento_credito_uuid' => $resultado->movimientoUuid,
                'movimiento_caja_id' => $movimientoCajaId,
                'observaciones' => $observaciones,
            ])->save();

            $anterior = $pago->estado;
            $pago->forceFill(['estado' => EstadoPago::Reversado])->save();
            $this->pagos->historial($pago, $anterior, EstadoPago::Reversado, $autorizador->id, ['reverso_uuid' => $reverso->uuid, 'observaciones' => array_column($observaciones, 'codigo')]);

            $this->auditoria->registrar('pagos.pago.reversado', $pago, ['estado' => $anterior->value], ['estado' => EstadoPago::Reversado->value], [
                'reverso_uuid' => $reverso->uuid, 'solicitado_por' => $reverso->solicitado_por, 'autorizado_por' => $autorizador->id, 'motivo' => $reverso->motivo,
            ]);
            $this->outbox->registrar('pagos.pago_reversado', 'pago', $pago->id, [
                'pago_uuid' => $pago->uuid,
                'reverso_uuid' => $reverso->uuid,
                'credito_uuid' => $credito->uuid,
                'monto' => (string) $pago->monto,
                'fecha_valor' => $pago->fecha_valor->toDateString(),
                'motivo' => $reverso->motivo,
                'cliente_persona_id' => $credito->persona_id,
                'credito_folio' => $credito->numero_contrato,
            ]);

            return $reverso;
        });
    }

    public function rechazar(string $reversoUuid, User $usuario, string $motivo): ReversoPago
    {
        if (mb_strlen(trim($motivo)) < 5) {
            throw new ErrorPago('motivo_requerido', 'El motivo del rechazo es obligatorio (mínimo 5 caracteres).');
        }

        return DB::transaction(function () use ($reversoUuid, $usuario, $motivo) {
            /** @var ReversoPago|null $reverso */
            $reverso = ReversoPago::query()->where('uuid', $reversoUuid)->lockForUpdate()->first();
            if ($reverso === null) {
                throw ErrorPago::noEncontrado('Reverso');
            }
            if ($reverso->estado !== EstadoReversoPago::Solicitado) {
                throw new ErrorPago('reverso_no_pendiente', "El reverso está {$reverso->estado->value}.", null, 409);
            }
            if ($usuario->id === $reverso->solicitado_por) {
                throw new ErrorPago('segregacion', 'Quien solicita el reverso no puede rechazarlo.', null, 403);
            }
            $reverso->forceFill(['estado' => EstadoReversoPago::Rechazado, 'rechazado_por' => $usuario->id, 'motivo_rechazo' => mb_substr(trim($motivo), 0, 500)])->save();
            $this->auditoria->registrar('pagos.reverso.rechazado', $reverso, ['estado' => 'solicitado'], ['estado' => 'rechazado'], ['motivo' => $motivo]);

            return $reverso;
        });
    }

    private function negarAplicaciones(Pago $pago, ReversoPago $reverso, CarbonImmutable $ahora): void
    {
        $filas = [];
        foreach (AplicacionPago::query()->where('pago_id', $pago->id)->whereNull('reverso_pago_id')->orderBy('id')->get() as $a) {
            $filas[] = [
                'empresa_id' => $a->empresa_id,
                'pago_id' => $pago->id,
                'reverso_pago_id' => $reverso->id,
                'credito_id' => $a->credito_id,
                'cuota_id' => $a->cuota_id,
                'cuota_uuid' => $a->cuota_uuid,
                'numero_cuota' => $a->numero_cuota,
                'fecha_cuota' => $a->fecha_cuota?->toDateString(),
                'categoria' => $a->categoria,
                'tipo_concepto' => $a->tipo_concepto,
                'codigo_concepto' => $a->codigo_concepto,
                'monto' => (string) $a->monto->negated(),
                'clase_transaccion' => 'REVERSO',
                'operacion' => $a->operacion,
                'es_pago_adelantado' => $a->es_pago_adelantado,
                'es_excedente' => $a->es_excedente,
                'dias_vencido_cuota' => $a->dias_vencido_cuota,
                'dias_atraso_contrato' => $a->dias_atraso_contrato,
                'tramo' => $a->tramo,
                'gestor_vigente_id' => $a->gestor_vigente_id,
                'gestor_operativo_id' => $a->gestor_operativo_id,
                'fecha_valor' => $a->fecha_valor->toDateString(),
                'registrado_en' => $ahora,
            ];
        }
        foreach (array_chunk($filas, 200) as $lote) {
            AplicacionPago::query()->insert($lote);
        }
    }

    /** Misma cuenta del medio que se usó al aplicar (caja o banco). */
    private function cuentaMedio(Pago $pago): string
    {
        $medio = MedioPago::query()->find($pago->medio_pago_id);
        if ($medio?->cuenta_contable !== null) {
            return $medio->cuenta_contable;
        }
        if ($pago->caja_id !== null) {
            return (string) (Caja::query()->whereKey($pago->caja_id)->value('cuenta_contable_efectivo') ?? '1.1.01');
        }
        $cuentaBancariaId = $pago->cuenta_bancaria_id ?? $medio?->cuenta_bancaria_id;
        $cuentaContableId = $cuentaBancariaId !== null ? CuentaBancaria::query()->whereKey($cuentaBancariaId)->value('cuenta_contable_id') : null;
        $codigo = $cuentaContableId !== null ? CuentaContable::query()->whereKey((int) $cuentaContableId)->value('codigo') : null;

        return is_string($codigo) ? $codigo : '1.1.02';
    }
}
