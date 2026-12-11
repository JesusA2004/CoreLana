<?php

namespace App\Dominios\Originacion\Acciones;

use App\Dominios\Originacion\Catalogos;
use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Enums\MomentoVerificacion;
use App\Dominios\Originacion\Enums\SentidoVoto;
use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\AprobacionCredito;
use App\Dominios\Originacion\Modelos\MiembroComite;
use App\Dominios\Originacion\Modelos\SesionComite;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Modelos\VotoComite;
use App\Dominios\Originacion\Permisos;
use App\Dominios\Originacion\Servicios\AgendaComite;
use App\Dominios\Originacion\Servicios\ControlAprobacion;
use App\Dominios\Originacion\Servicios\MaquinaEstadosSolicitud;
use App\Dominios\Originacion\Servicios\RegistroRechazos;
use App\Dominios\Originacion\Servicios\VerificadorSolicitud;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Voto de un miembro activo del comité sobre la solicitud en agenda (orden de bloqueo:
 * solicitud → punto de agenda). Tras cada voto se aplica AgendaComite::decision():
 *  - aprobada  → aprobación de instancia 'comite' + condiciones + estado aprobada
 *  - rechazada → estado rechazada
 * Votar a favor exige que la solicitud supere las verificaciones (sin rechazos y con las
 * excepciones requeridas autorizadas): un voto favorable no puede ignorar la política.
 *
 * @return array{voto_uuid: string, resultado: string|null, votos_favor: int, votos_contra: int, abstenciones: int, estado: string}
 */
final class VotarEnComite
{
    public function __construct(
        private readonly MaquinaEstadosSolicitud $maquina,
        private readonly AgendaComite $agenda,
        private readonly ControlAprobacion $control,
        private readonly Auditoria $auditoria,
        private readonly VerificadorSolicitud $verificador,
        private readonly RegistroRechazos $rechazos,
    ) {}

    /**
     * @return array{voto_uuid: string, resultado: string|null, votos_favor: int, votos_contra: int, abstenciones: int, estado: string}
     */
    public function ejecutar(SolicitudCredito $s, User $usuario, SentidoVoto $sentido, ?string $comentario = null): array
    {
        return DB::transaction(function () use ($s, $usuario, $sentido, $comentario) {
            $fila = $this->maquina->bloquear($s);
            if ($fila->estado !== EstadoSolicitud::EnComite) {
                throw ErrorOriginacion::conflicto('La solicitud no está en comité.', 'estado_no_permite');
            }
            $punto = $this->agenda->pendiente($fila, true);
            if ($punto === null) {
                throw ErrorOriginacion::conflicto('La solicitud no tiene un punto de agenda pendiente.', 'sin_agenda');
            }
            /** @var SesionComite $sesion */
            $sesion = SesionComite::query()->findOrFail($punto->sesion_comite_id);
            if ($sesion->estado !== 'abierta') {
                throw ErrorOriginacion::conflicto('La sesión de comité está cerrada.', 'sesion_cerrada');
            }

            /** @var MiembroComite|null $miembro */
            $miembro = MiembroComite::query()->where('comite_id', $sesion->comite_id)->where('usuario_id', $usuario->id)->where('activo', true)->first();
            if ($miembro === null) {
                throw new AuthorizationException('Solo los miembros activos del comité pueden votar.');
            }
            $this->control->exigirFacultad($usuario, $fila, Permisos::COMITE_VOTAR, null);
            $verificaciones = $sentido === SentidoVoto::AFavor ? $this->control->verificaciones($fila, $usuario) : [];
            if ($sentido === SentidoVoto::AFavor) {
                $this->control->exigirVerificaciones($fila, $verificaciones);
            }
            if (VotoComite::query()->where('solicitud_sesion_comite_id', $punto->id)->where('miembro_comite_id', $miembro->id)->exists()) {
                throw ErrorOriginacion::conflicto('El miembro ya votó esta solicitud.', 'voto_duplicado');
            }

            $voto = VotoComite::create([
                'solicitud_sesion_comite_id' => $punto->id,
                'miembro_comite_id' => $miembro->id,
                'usuario_id' => $usuario->id,
                'voto' => $sentido,
                'comentario' => $comentario,
                'votado_en' => Carbon::now(),
            ]);

            $campo = match ($sentido) {
                SentidoVoto::AFavor => 'votos_favor',
                SentidoVoto::EnContra => 'votos_contra',
                SentidoVoto::Abstencion => 'abstenciones',
            };
            $punto->increment($campo);
            $punto->refresh();
            $this->auditoria->registrar('originacion.comite.voto', $fila, null, ['voto_uuid' => $voto->uuid, 'sentido' => $sentido->value, 'sesion_uuid' => $sesion->uuid]);

            $resultado = AgendaComite::decision($sesion->miembros_convocados, $sesion->quorum, $punto->votos_favor, $punto->votos_contra, $punto->abstenciones);
            $meta = ['sesion_comite_uuid' => $sesion->uuid, 'votos_favor' => $punto->votos_favor, 'votos_contra' => $punto->votos_contra, 'abstenciones' => $punto->abstenciones];

            if ($resultado === 'aprobada') {
                $monto = $this->control->datosEfectivos($fila)->monto;
                $aprobacion = AprobacionCredito::create([
                    'solicitud_credito_id' => $fila->id,
                    'ronda_aprobacion' => $fila->ronda_aprobacion,
                    'instancia' => Catalogos::INSTANCIA_COMITE,
                    'aprobador_usuario_id' => null,
                    'sesion_comite_id' => $sesion->id,
                    'monto' => $monto,
                    'comentario' => 'Resolución de comité',
                    'aprobado_en' => Carbon::now(),
                ]);
                $punto->forceFill(['resultado' => 'aprobada', 'resuelta_en' => Carbon::now()])->save();
                $this->verificador->registrar($verificaciones !== [] ? $verificaciones : $this->control->verificaciones($fila, $usuario), $fila->id, $fila->cliente_id, MomentoVerificacion::Aprobacion, $usuario->id);
                $this->control->aprobar($fila, $usuario, Catalogos::INSTANCIA_COMITE, 'Aprobada por comité', $meta + ['aprobacion_uuid' => $aprobacion->uuid]);
            } elseif ($resultado === 'rechazada') {
                $punto->forceFill(['resultado' => 'rechazada', 'resuelta_en' => Carbon::now()])->save();
                $this->rechazos->registrar($fila, null, "Rechazada por votación de comité ({$punto->votos_favor} a favor, {$punto->votos_contra} en contra, {$punto->abstenciones} abstenciones).", $usuario, 'comite');
                $this->maquina->aplicar($fila, EstadoSolicitud::Rechazada, $usuario, 'Rechazada por comité', $meta);
            }

            return [
                'voto_uuid' => $voto->uuid,
                'resultado' => $resultado,
                'votos_favor' => $punto->votos_favor,
                'votos_contra' => $punto->votos_contra,
                'abstenciones' => $punto->abstenciones,
                'estado' => $fila->estado->value,
            ];
        });
    }
}
