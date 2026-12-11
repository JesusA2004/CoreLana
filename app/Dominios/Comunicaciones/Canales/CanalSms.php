<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Canales;

use App\Dominios\Comunicaciones\Contratos\CanalEntrega;
use App\Dominios\Comunicaciones\Contratos\ProveedorSms;
use App\Dominios\Comunicaciones\Datos\ResultadoEnvio;
use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Enums\MotivoDescarte;
use App\Dominios\Comunicaciones\Modelos\EnvioNotificacion;
use App\Dominios\Comunicaciones\Modelos\Notificacion;
use App\Dominios\Comunicaciones\Servicios\DirectorioContactos;

/**
 * SMS a través del contrato ProveedorSms (hoy solo bitácora; sin proveedor contratado).
 */
final class CanalSms implements CanalEntrega
{
    public function __construct(
        private readonly ProveedorSms $proveedorSms,
        private readonly DirectorioContactos $contactos,
    ) {}

    public function canal(): CanalNotificacion
    {
        return CanalNotificacion::Sms;
    }

    public function proveedor(): string
    {
        return $this->proveedorSms->nombre();
    }

    public function entregar(EnvioNotificacion $envio, Notificacion $notificacion): ResultadoEnvio
    {
        $telefono = $this->contactos->telefono($notificacion->persona_id);
        if ($telefono === null) {
            return ResultadoEnvio::descartado(MotivoDescarte::SinDestino);
        }

        return $this->proveedorSms->enviar($envio->empresa_id, $telefono, mb_substr($envio->cuerpo, 0, 480));
    }
}
