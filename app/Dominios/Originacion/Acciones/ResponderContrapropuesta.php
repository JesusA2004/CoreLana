<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\Contrapropuesta;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Servicios\MaquinaEstadosSolicitud;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * Respuesta del cliente (registrada por el ejecutivo):
 *   aceptar  → aceptada_por_cliente (abre la ronda de aprobación 2 con las condiciones nuevas)
 *   rechazar → rechazada_por_cliente (final)
 */
final class ResponderContrapropuesta
{
    public function __construct(private readonly MaquinaEstadosSolicitud $maquina) {}

    public function ejecutar(SolicitudCredito $s, bool $acepta, User $usuario, ?string $motivo = null): SolicitudCredito
    {
        $destino = $acepta ? EstadoSolicitud::AceptadaPorCliente : EstadoSolicitud::RechazadaPorCliente;

        return $this->maquina->ejecutar($s, $destino, $usuario, $motivo ?? ($acepta ? 'El cliente aceptó la contrapropuesta' : 'El cliente rechazó la contrapropuesta'), function (SolicitudCredito $fila) use ($acepta, $usuario) {
            /** @var Contrapropuesta|null $c */
            $c = Contrapropuesta::query()->where('solicitud_credito_id', $fila->id)->where('estado', 'pendiente')->lockForUpdate()->first();
            if ($c === null) {
                throw ErrorOriginacion::conflicto('No hay contrapropuesta pendiente.', 'sin_contrapropuesta');
            }
            $c->forceFill(['estado' => $acepta ? 'aceptada' : 'rechazada', 'respondida_en' => Carbon::now(), 'respuesta_registrada_por' => $usuario->id])->save();
            if ($acepta) {
                $fila->forceFill(['ronda_aprobacion' => $fila->ronda_aprobacion + 1])->save();
            }

            return ['contrapropuesta_uuid' => $c->uuid];
        });
    }
}
