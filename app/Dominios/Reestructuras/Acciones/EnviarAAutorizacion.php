<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Acciones;

use App\Dominios\Reestructuras\Enums\EstadoSolicitudReestructura;
use App\Dominios\Reestructuras\Excepciones\ErrorReestructura;
use App\Dominios\Reestructuras\Modelos\SolicitudReestructura;
use App\Dominios\Reestructuras\Permisos;
use App\Dominios\Reestructuras\Servicios\ApoyoSolicitudes;
use App\Dominios\Reestructuras\Servicios\EvaluadorReestructura;
use App\Dominios\Reestructuras\Servicios\MaquinaEstadosReestructura;
use App\Models\User;
use App\Nucleo\Seguridad\Autorizador;
use Illuminate\Support\Facades\DB;

/**
 * simulada → en_autorizacion. Exige evaluación «apta» y vuelve a verificar bloqueos de la persona
 * en vivo (control de proceso). Las condiciones quedan congeladas (trigger).
 */
final class EnviarAAutorizacion
{
    public function __construct(
        private readonly Autorizador $autorizador,
        private readonly ApoyoSolicitudes $apoyo,
        private readonly EvaluadorReestructura $evaluador,
        private readonly MaquinaEstadosReestructura $maquina,
    ) {}

    public function ejecutar(SolicitudReestructura $s, User $usuario): SolicitudReestructura
    {
        $this->autorizador->verificar($usuario, Permisos::SOLICITUD_ENVIAR, $s->ambito());

        return DB::transaction(function () use ($s, $usuario): SolicitudReestructura {
            $this->apoyo->bloquear($s);
            if ($s->estado !== EstadoSolicitudReestructura::Simulada) {
                throw ErrorReestructura::transicionInvalida($s->estado->value, EstadoSolicitudReestructura::EnAutorizacion->value);
            }
            $bloqueos = $this->evaluador->bloqueosVigentes($s);
            if ($bloqueos !== []) {
                throw new ErrorReestructura('persona_bloqueada', 'La persona tiene bloqueos vigentes para esta operación.', ['bloqueos' => $bloqueos], 409);
            }
            if (($s->evaluacion['resultado'] ?? null) !== 'apta') {
                throw new ErrorReestructura('evaluacion_no_apta', 'La evaluación de la solicitud no es apta.', ['motivos' => $s->evaluacion['motivos'] ?? []], 409);
            }
            $this->maquina->cambiar($s, EstadoSolicitudReestructura::EnAutorizacion, null, $usuario->id, [], ['autorizaciones_requeridas' => $s->autorizaciones_requeridas]);

            return $s;
        });
    }
}
