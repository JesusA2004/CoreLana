<?php

declare(strict_types=1);

namespace App\Dominios\Caja\Servicios;

use App\Dominios\Caja\Enums\EstadoCaja;
use App\Dominios\Caja\Enums\EstadoSesionCaja;
use App\Dominios\Caja\Enums\EstadoTransferenciaCaja;
use App\Dominios\Caja\Enums\MedioCaja;
use App\Dominios\Caja\Enums\NaturalezaMovimiento;
use App\Dominios\Caja\Enums\TipoComprobanteCaja;
use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Modelos\Caja;
use App\Dominios\Caja\Modelos\SesionCaja;
use App\Dominios\Caja\Modelos\TransferenciaCaja;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Dinero\Decimal;
use App\Nucleo\Folios\Folios;
use App\Nucleo\Outbox\Outbox;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Transferencias de efectivo entre cajas (incluida la caja de tesorería) en dos fases:
 *
 *   enviar   → movimiento transferencia_salida en la sesión origen; estado `enviada` (en tránsito).
 *   recibir  → movimiento transferencia_entrada en la sesión ABIERTA de la caja destino; `recibida`;
 *              póliza caja.transferencia (efectivo @caja_destino / @caja_origen, auxiliar por caja).
 *   rechazar → devolución (movimiento `reverso` de la salida) en la sesión abierta de la caja origen.
 *
 * Candados: transferencia → sesión. Recibir/rechazar son idempotentes por estado.
 */
final class ServicioTransferenciasCaja
{
    public function __construct(
        private readonly ServicioCaja $caja,
        private readonly ContabilizadorCaja $contabilizador,
        private readonly ServicioComprobantesCaja $comprobantes,
        private readonly Folios $folios,
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    public function enviar(string $sesionOrigenUuid, string $cajaDestinoUuid, BigDecimal $monto, User $usuario, ?string $concepto = null): TransferenciaCaja
    {
        return DB::transaction(function () use ($sesionOrigenUuid, $cajaDestinoUuid, $monto, $usuario, $concepto) {
            $monto = Decimal::monto($monto);
            if (! $monto->isPositive()) {
                throw new ErrorCaja('monto_invalido', 'El monto debe ser mayor a cero.');
            }
            $sesion = $this->caja->bloquearSesion($sesionOrigenUuid);
            ServicioCaja::exigirAbierta($sesion);
            $origen = $this->caja->caja($sesion);
            $this->caja->verificarOperador($sesion, $origen, $usuario);

            $destino = Caja::query()->where('uuid', $cajaDestinoUuid)->first()
                ?? throw new ErrorCaja('caja_no_encontrada', 'Caja destino no encontrada.', null, 404);
            if ($destino->id === $origen->id) {
                throw new ErrorCaja('transferencia_misma_caja', 'La caja destino debe ser distinta de la origen.');
            }
            if ($destino->estado !== EstadoCaja::Activa) {
                throw new ErrorCaja('caja_inactiva', "La caja destino {$destino->codigo} no está activa.");
            }
            if ($destino->moneda !== $origen->moneda) {
                throw new ErrorCaja('moneda_distinta', 'Las cajas operan en monedas distintas.');
            }

            $uuid = (string) Str::uuid7();
            $folio = $this->folios->siguiente('transferencia_caja', '', 'TC-', 8);
            $salida = $this->caja->insertarMovimiento($sesion, $origen, TipoMovimientoCaja::TransferenciaSalida, NaturalezaMovimiento::Salida, MedioCaja::Efectivo, $monto, $usuario, [
                'origen_tipo' => 'transferencia_caja',
                'origen_uuid' => $uuid,
                'concepto' => "Transferencia {$folio} a {$destino->codigo}",
            ]);

            $transferencia = new TransferenciaCaja([
                'folio' => $folio,
                'caja_origen_id' => $origen->id,
                'caja_destino_id' => $destino->id,
                'sesion_origen_id' => $sesion->id,
                'monto' => $monto,
                'moneda' => $origen->moneda,
                'estado' => EstadoTransferenciaCaja::Enviada,
                'concepto' => $concepto,
                'enviada_por' => $usuario->id,
                'enviada_en' => Carbon::now(),
                'movimiento_salida_id' => $salida->id,
            ]);
            $transferencia->uuid = $uuid;
            $transferencia->save();

            $this->comprobantes->emitir(TipoComprobanteCaja::TransferenciaEnvio, $origen, $sesion, $transferencia, self::datos($transferencia, $origen, $destino), $usuario);
            $this->auditoria->registrar('caja.transferencia.enviar', $transferencia, null, ['monto' => (string) $monto, 'destino' => $destino->codigo]);
            $this->outbox->registrar('caja.transferencia_enviada', 'transferencia_caja', $transferencia->id, self::datos($transferencia, $origen, $destino));

            return $transferencia;
        });
    }

    public function recibir(string $transferenciaUuid, User $usuario): TransferenciaCaja
    {
        return DB::transaction(function () use ($transferenciaUuid, $usuario) {
            $transferencia = $this->bloquear($transferenciaUuid);
            if ($transferencia->estado === EstadoTransferenciaCaja::Recibida) {
                return $transferencia;
            }
            if ($transferencia->estado !== EstadoTransferenciaCaja::Enviada) {
                throw new ErrorCaja('transferencia_no_pendiente', 'La transferencia ya no está en tránsito.', ['estado' => $transferencia->estado->value], 409);
            }

            $destino = Caja::query()->findOrFail($transferencia->caja_destino_id);
            $origen = Caja::query()->findOrFail($transferencia->caja_origen_id);
            $sesion = $this->sesionAbiertaBloqueada($destino);
            $this->caja->verificarOperador($sesion, $destino, $usuario);

            $entrada = $this->caja->insertarMovimiento($sesion, $destino, TipoMovimientoCaja::TransferenciaEntrada, NaturalezaMovimiento::Entrada, MedioCaja::Efectivo, $transferencia->monto, $usuario, [
                'origen_tipo' => 'transferencia_caja',
                'origen_uuid' => $transferencia->uuid,
                'concepto' => "Transferencia {$transferencia->folio} de {$origen->codigo}",
            ]);
            $poliza = $this->contabilizador->transferencia($transferencia, $origen, $destino, $sesion->fecha_operativa, $usuario->id);

            $transferencia->forceFill([
                'estado' => EstadoTransferenciaCaja::Recibida,
                'sesion_destino_id' => $sesion->id,
                'recibida_por' => $usuario->id,
                'recibida_en' => Carbon::now(),
                'movimiento_entrada_id' => $entrada->id,
                'poliza_id' => $poliza->id,
            ])->save();

            $this->comprobantes->emitir(TipoComprobanteCaja::TransferenciaRecepcion, $destino, $sesion, $transferencia, self::datos($transferencia, $origen, $destino), $usuario);
            $this->auditoria->registrar('caja.transferencia.recibir', $transferencia, ['estado' => 'enviada'], ['estado' => 'recibida']);
            $this->outbox->registrar('caja.transferencia_recibida', 'transferencia_caja', $transferencia->id, self::datos($transferencia, $origen, $destino));

            return $transferencia;
        });
    }

    public function rechazar(string $transferenciaUuid, User $usuario, string $motivo): TransferenciaCaja
    {
        return DB::transaction(function () use ($transferenciaUuid, $usuario, $motivo) {
            $transferencia = $this->bloquear($transferenciaUuid);
            if ($transferencia->estado === EstadoTransferenciaCaja::Rechazada) {
                return $transferencia;
            }
            if ($transferencia->estado !== EstadoTransferenciaCaja::Enviada) {
                throw new ErrorCaja('transferencia_no_pendiente', 'La transferencia ya no está en tránsito.', ['estado' => $transferencia->estado->value], 409);
            }

            $destino = Caja::query()->findOrFail($transferencia->caja_destino_id);
            $origen = Caja::query()->findOrFail($transferencia->caja_origen_id);
            // El efectivo regresa a la caja origen: a la sesión origen si sigue abierta, o a su sesión abierta actual.
            $sesion = $this->sesionAbiertaBloqueada($origen);
            $salida = $this->caja->insertarMovimiento($sesion, $origen, TipoMovimientoCaja::Reverso, NaturalezaMovimiento::Entrada, MedioCaja::Efectivo, $transferencia->monto, $usuario, [
                'origen_tipo' => 'transferencia_caja',
                'origen_uuid' => $transferencia->uuid,
                'movimiento_revertido_id' => $transferencia->movimiento_salida_id,
                'concepto' => mb_substr("Devolución de transferencia {$transferencia->folio}: {$motivo}", 0, 300),
            ]);

            $transferencia->forceFill([
                'estado' => EstadoTransferenciaCaja::Rechazada,
                'rechazada_por' => $usuario->id,
                'rechazada_en' => Carbon::now(),
                'motivo_rechazo' => mb_substr($motivo, 0, 500),
                'movimiento_devolucion_id' => $salida->id,
            ])->save();

            $this->comprobantes->emitir(TipoComprobanteCaja::TransferenciaRechazo, $origen, $sesion, $transferencia, self::datos($transferencia, $origen, $destino) + ['motivo' => $motivo], $usuario);
            $this->auditoria->registrar('caja.transferencia.rechazar', $transferencia, ['estado' => 'enviada'], ['estado' => 'rechazada'], ['motivo' => $motivo]);
            $this->outbox->registrar('caja.transferencia_rechazada', 'transferencia_caja', $transferencia->id, self::datos($transferencia, $origen, $destino));

            return $transferencia;
        });
    }

    private function bloquear(string $uuid): TransferenciaCaja
    {
        return TransferenciaCaja::query()->where('uuid', $uuid)->lockForUpdate()->first()
            ?? throw new ErrorCaja('transferencia_no_encontrada', 'Transferencia no encontrada.', null, 404);
    }

    private function sesionAbiertaBloqueada(Caja $caja): SesionCaja
    {
        $sesion = SesionCaja::query()->where('caja_id', $caja->id)->where('estado', EstadoSesionCaja::Abierta->value)->lockForUpdate()->first();
        if ($sesion === null) {
            throw new ErrorCaja('caja_sin_sesion_abierta', "La caja {$caja->codigo} no tiene una sesión abierta.", null, 409);
        }

        return $sesion;
    }

    /**
     * @return array<string, mixed>
     */
    private static function datos(TransferenciaCaja $t, Caja $origen, Caja $destino): array
    {
        return [
            'transferencia' => $t->uuid,
            'folio_transferencia' => $t->folio,
            'monto' => (string) $t->monto,
            'moneda' => $t->moneda,
            'caja_origen' => $origen->codigo,
            'caja_destino' => $destino->codigo,
            'estado' => $t->estado->value,
        ];
    }
}
