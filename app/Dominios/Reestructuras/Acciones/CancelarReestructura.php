<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Acciones;

use App\Dominios\Reestructuras\Enums\EstadoSolicitudReestructura;
use App\Dominios\Reestructuras\Excepciones\ErrorReestructura;
use App\Dominios\Reestructuras\Modelos\SolicitudReestructura;
use App\Dominios\Reestructuras\Permisos;
use App\Dominios\Reestructuras\Servicios\ApoyoSolicitudes;
use App\Dominios\Reestructuras\Servicios\MaquinaEstadosReestructura;
use App\Models\User;
use App\Nucleo\Seguridad\Autorizador;
use Illuminate\Support\Facades\DB;

/** Cancela una solicitud no final (borrador, simulada, en_autorizacion o autorizada no aplicada). */
final class CancelarReestructura
{
    public function __construct(
        private readonly Autorizador $autorizador,
        private readonly ApoyoSolicitudes $apoyo,
        private readonly MaquinaEstadosReestructura $maquina,
    ) {}

    public function ejecutar(SolicitudReestructura $s, User $usuario, string $motivo): SolicitudReestructura
    {
        if (mb_strlen(trim($motivo)) < 5) {
            throw new ErrorReestructura('motivo_requerido', 'El motivo de la cancelación es obligatorio.');
        }
        $this->autorizador->verificar($usuario, Permisos::SOLICITUD_CANCELAR, $s->ambito());

        return DB::transaction(function () use ($s, $usuario, $motivo): SolicitudReestructura {
            $this->apoyo->bloquear($s);
            $this->maquina->cambiar($s, EstadoSolicitudReestructura::Cancelada, $motivo, $usuario->id, ['motivo_cierre' => mb_substr($motivo, 0, 1000)]);

            return $s->refresh();
        });
    }
}
