<?php

namespace App\Dominios\Originacion\Servicios;

use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Excepciones\TransicionInvalida;
use App\Dominios\Originacion\Modelos\HistorialEstadoSolicitud;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Outbox\Outbox;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use LogicException;

/**
 * ÚNICO punto que cambia el estado de una solicitud.
 *
 *   $maquina->ejecutar($solicitud, EstadoSolicitud::Aprobada, $usuario, 'motivo',
 *       function (SolicitudCredito $fila) { ...validaciones y efectos con la fila bloqueada...; return ['metadato' => ...]; });
 *
 * - DB::transaction + SELECT ... FOR UPDATE sobre la fila de la solicitud: dos transiciones
 *   concurrentes se serializan y la segunda ve el estado ya cambiado (falla con 409).
 * - Valida la transición contra EstadoSolicitud::siguientes() (TransicionInvalida = 409).
 * - Registra historial (quién/cuándo/por qué), auditoría y evento outbox originacion.<estado>
 *   en la misma transacción.
 */
final class MaquinaEstadosSolicitud
{
    public function __construct(
        private readonly Auditoria $auditoria,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @param  (Closure(SolicitudCredito): (array<string, mixed>|null))|null  $efecto  Se ejecuta con la fila bloqueada, ANTES de cambiar el estado.
     */
    public function ejecutar(SolicitudCredito $solicitud, EstadoSolicitud $destino, ?User $usuario, ?string $motivo = null, ?Closure $efecto = null): SolicitudCredito
    {
        return DB::transaction(function () use ($solicitud, $destino, $usuario, $motivo, $efecto) {
            $fila = $this->bloquear($solicitud);
            $this->exigirTransicion($fila, $destino);
            $metadatos = $efecto !== null ? ($efecto($fila) ?? []) : [];

            return $this->aplicar($fila, $destino, $usuario, $motivo, $metadatos);
        });
    }

    /**
     * Relee y bloquea la fila (FOR UPDATE). Requiere transacción activa.
     */
    public function bloquear(SolicitudCredito $solicitud): SolicitudCredito
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('La solicitud solo se bloquea dentro de una transacción.');
        }

        /** @var SolicitudCredito */
        return SolicitudCredito::query()->whereKey($solicitud->id)->lockForUpdate()->firstOrFail();
    }

    public function exigirTransicion(SolicitudCredito $fila, EstadoSolicitud $destino): void
    {
        if (! $fila->estado->puedeTransitarA($destino)) {
            throw new TransicionInvalida($fila->estado, $destino, $fila->folio);
        }
    }

    /**
     * Cambia el estado de una fila YA bloqueada.
     *
     * @param  array<string, mixed>  $metadatos
     */
    public function aplicar(SolicitudCredito $fila, EstadoSolicitud $destino, ?User $usuario, ?string $motivo = null, array $metadatos = []): SolicitudCredito
    {
        $this->exigirTransicion($fila, $destino);
        $origen = $fila->estado;
        $ahora = Carbon::now();

        $fila->forceFill(['estado' => $destino, 'estado_cambiado_en' => $ahora])->save();
        $this->registrarHistorial($fila, $origen, $destino, $usuario, $motivo, $metadatos, $ahora);

        return $fila;
    }

    /**
     * Primer registro del historial (alta en captura).
     */
    public function registrarInicio(SolicitudCredito $s, ?User $usuario): void
    {
        $this->registrarHistorial($s, null, EstadoSolicitud::Captura, $usuario, 'Captura de la solicitud', [], $s->estado_cambiado_en);
    }

    /**
     * @param  array<string, mixed>  $metadatos
     */
    private function registrarHistorial(SolicitudCredito $s, ?EstadoSolicitud $origen, EstadoSolicitud $destino, ?User $usuario, ?string $motivo, array $metadatos, CarbonInterface $ahora): void
    {
        HistorialEstadoSolicitud::create([
            'solicitud_credito_id' => $s->id,
            'estado_anterior' => $origen,
            'estado_nuevo' => $destino,
            'usuario_id' => $usuario?->id,
            'motivo' => $motivo === null ? null : mb_substr($motivo, 0, 1000),
            'metadatos' => $metadatos === [] ? null : $metadatos,
            'ocurrido_en' => $ahora,
        ]);

        $this->auditoria->registrar(
            'originacion.solicitud.'.$destino->value,
            $s,
            $origen === null ? null : ['estado' => $origen->value],
            ['estado' => $destino->value, 'motivo' => $motivo],
            $metadatos === [] ? null : $metadatos,
        );

        $this->outbox->registrar($destino->evento(), 'solicitud_credito', $s->id, [
            'solicitud_uuid' => $s->uuid,
            'folio' => $s->folio,
            'estado_anterior' => $origen?->value,
            'estado' => $destino->value,
            'usuario_id' => $usuario?->id,
            'ocurrido_en' => $ahora->toIso8601String(),
        ]);
    }
}
