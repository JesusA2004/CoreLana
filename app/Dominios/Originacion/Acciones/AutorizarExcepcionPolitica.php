<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Enums\TipoExcepcion;
use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\ExcepcionPolitica;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Permisos;
use App\Dominios\Originacion\Servicios\ControlAprobacion;
use App\Dominios\Originacion\Servicios\MaquinaEstadosSolicitud;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Excepción de política (elegibilidad, exposición, capacidad de pago, garantías) para la ronda
 * de aprobación vigente. Requiere permiso originacion.excepcion.autorizar (con segregación y
 * monto), justificación de al menos 30 caracteres, y que el incumplimiento exista realmente.
 * Bloqueos, conflictos de interés y rangos del producto no son exceptuables.
 */
final class AutorizarExcepcionPolitica
{
    public function __construct(
        private readonly ControlAprobacion $control,
        private readonly MaquinaEstadosSolicitud $maquina,
        private readonly Auditoria $auditoria,
    ) {}

    public function ejecutar(SolicitudCredito $s, TipoExcepcion $tipo, string $justificacion, User $usuario): ExcepcionPolitica
    {
        return DB::transaction(function () use ($s, $tipo, $justificacion, $usuario) {
            $fila = $this->maquina->bloquear($s);
            if (! in_array($fila->estado, [EstadoSolicitud::Dictaminada, EstadoSolicitud::EnComite, EstadoSolicitud::AceptadaPorCliente], true)) {
                throw ErrorOriginacion::conflicto('Las excepciones se autorizan con la solicitud dictaminada, en comité o con contrapropuesta aceptada.', 'estado_no_permite');
            }
            $monto = $this->control->datosEfectivos($fila)->monto;
            $this->control->exigirFacultad($usuario, $fila, Permisos::EXCEPCION_AUTORIZAR, $monto);

            $incumplimiento = null;
            foreach ($this->control->verificaciones($fila, $usuario) as $v) {
                if ($v->observa() && $v->tipo->excepcion() === $tipo) {
                    $incumplimiento = implode(' ', $v->mensajes);
                }
            }
            if ($incumplimiento === null) {
                throw ErrorOriginacion::validacion(['tipo' => ['No hay un incumplimiento vigente de ese tipo que requiera excepción.']]);
            }
            if (ExcepcionPolitica::query()->where('solicitud_credito_id', $fila->id)->where('ronda_aprobacion', $fila->ronda_aprobacion)->where('tipo', $tipo->value)->exists()) {
                throw ErrorOriginacion::conflicto('La excepción ya fue autorizada en esta ronda.', 'excepcion_existente');
            }

            $excepcion = ExcepcionPolitica::create([
                'solicitud_credito_id' => $fila->id,
                'ronda_aprobacion' => $fila->ronda_aprobacion,
                'tipo' => $tipo,
                'incumplimiento' => mb_substr($incumplimiento, 0, 1000),
                'justificacion' => $justificacion,
                'autorizada_por' => $usuario->id,
                'autorizada_en' => Carbon::now(),
            ]);

            $this->auditoria->registrar('originacion.excepcion.autorizada', $fila, null, [
                'excepcion_uuid' => $excepcion->uuid,
                'tipo' => $tipo->value,
                'incumplimiento' => $excepcion->incumplimiento,
                'justificacion' => $justificacion,
                'ronda_aprobacion' => $fila->ronda_aprobacion,
            ]);

            return $excepcion;
        });
    }
}
