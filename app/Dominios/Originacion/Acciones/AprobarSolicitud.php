<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\Originacion\Catalogos;
use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Enums\MomentoVerificacion;
use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Excepciones\TransicionInvalida;
use App\Dominios\Originacion\Modelos\AprobacionCredito;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Permisos;
use App\Dominios\Originacion\Servicios\ControlAprobacion;
use App\Dominios\Originacion\Servicios\MaquinaEstadosSolicitud;
use App\Dominios\Originacion\Servicios\ResolutorNivelAprobacion;
use App\Dominios\Originacion\Servicios\VerificadorSolicitud;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Aprobación por persona facultada.
 *
 *  - dictaminada: el nivel por monto (niveles_autorizacion_producto de la versión de la solicitud)
 *    NO debe ser comité (409 requiere_comite). Con aprobaciones_requeridas > 1 cada aprobador
 *    distinto suma una aprobación; la última genera condiciones y transita a aprobada.
 *  - aceptada_por_cliente: la facultad ya se ejerció al contraproponer (persona o comité);
 *    se exige permiso + segregación + límite por el monto de la contrapropuesta.
 *  - Siempre: Autorizador::verificarAprobacion (segregación y monto), ningún participante,
 *    sin conflicto de interés, verificaciones sin rechazos y excepciones para las observaciones.
 *
 * @return array{estado: string, aprobaciones: int, requeridas: int, condiciones_aprobadas_uuid: string|null}
 */
final class AprobarSolicitud
{
    public function __construct(
        private readonly MaquinaEstadosSolicitud $maquina,
        private readonly ControlAprobacion $control,
        private readonly ResolutorNivelAprobacion $niveles,
        private readonly Auditoria $auditoria,
        private readonly VerificadorSolicitud $verificador,
    ) {}

    /**
     * @return array{estado: string, aprobaciones: int, requeridas: int, condiciones_aprobadas_uuid: string|null}
     */
    public function ejecutar(SolicitudCredito $s, User $aprobador, ?string $comentario = null): array
    {
        return DB::transaction(function () use ($s, $aprobador, $comentario) {
            $fila = $this->maquina->bloquear($s);
            if (! in_array($fila->estado, [EstadoSolicitud::Dictaminada, EstadoSolicitud::AceptadaPorCliente], true)) {
                throw new TransicionInvalida($fila->estado, EstadoSolicitud::Aprobada, $fila->folio);
            }

            $datos = $this->control->datosEfectivos($fila);
            $nivel = $this->niveles->resolver($this->control->version($fila), $datos->monto);
            $requeridas = 1;
            if ($fila->estado === EstadoSolicitud::Dictaminada) {
                if ($nivel->requiereComite() || $fila->instancia_aprobacion === Catalogos::INSTANCIA_COMITE) {
                    throw ErrorOriginacion::conflicto('Por su monto la solicitud solo puede aprobarla el comité de crédito.', 'requiere_comite');
                }
                $requeridas = max(1, $nivel->aprobacionesRequeridas);
            }

            $this->control->exigirFacultad($aprobador, $fila, Permisos::SOLICITUD_APROBAR, $datos->monto);
            $verificaciones = $this->control->verificaciones($fila, $aprobador);
            $this->control->exigirVerificaciones($fila, $verificaciones);
            $this->verificador->registrar($verificaciones, $fila->id, $fila->cliente_id, MomentoVerificacion::Aprobacion, $aprobador->id);

            if (AprobacionCredito::query()->where('solicitud_credito_id', $fila->id)->where('ronda_aprobacion', $fila->ronda_aprobacion)->where('aprobador_usuario_id', $aprobador->id)->exists()) {
                throw ErrorOriginacion::conflicto('Este usuario ya aprobó la solicitud; se requiere otro aprobador.', 'aprobacion_duplicada');
            }

            $aprobacion = AprobacionCredito::create([
                'solicitud_credito_id' => $fila->id,
                'ronda_aprobacion' => $fila->ronda_aprobacion,
                'instancia' => $fila->estado === EstadoSolicitud::AceptadaPorCliente ? 'contrapropuesta_aceptada' : $nivel->instancia,
                'nivel' => $nivel->nivel,
                'aprobador_usuario_id' => $aprobador->id,
                'monto' => $datos->monto,
                'comentario' => $comentario,
                'aprobado_en' => Carbon::now(),
            ]);
            $this->auditoria->registrar('originacion.solicitud.aprobacion_registrada', $fila, null, [
                'aprobacion_uuid' => $aprobacion->uuid, 'instancia' => $aprobacion->instancia, 'monto' => (string) $datos->monto,
            ]);

            $conteo = AprobacionCredito::query()->where('solicitud_credito_id', $fila->id)->where('ronda_aprobacion', $fila->ronda_aprobacion)->count();
            if ($conteo < $requeridas) {
                return ['estado' => $fila->estado->value, 'aprobaciones' => $conteo, 'requeridas' => $requeridas, 'condiciones_aprobadas_uuid' => null];
            }

            $condiciones = $this->control->aprobar($fila, $aprobador, $aprobacion->instancia, $comentario ?? 'Aprobada', ['aprobacion_uuid' => $aprobacion->uuid]);

            return ['estado' => EstadoSolicitud::Aprobada->value, 'aprobaciones' => $conteo, 'requeridas' => $requeridas, 'condiciones_aprobadas_uuid' => $condiciones->uuid];
        });
    }
}
