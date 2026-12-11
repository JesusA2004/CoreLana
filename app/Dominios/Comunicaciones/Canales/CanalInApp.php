<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Canales;

use App\Dominios\Comunicaciones\Contratos\CanalEntrega;
use App\Dominios\Comunicaciones\Datos\ResultadoEnvio;
use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Enums\MotivoDescarte;
use App\Dominios\Comunicaciones\Modelos\EnvioNotificacion;
use App\Dominios\Comunicaciones\Modelos\Notificacion;

/**
 * Bandeja in-app: la notificación ya quedó guardada al despachar; entregar = visible.
 */
final class CanalInApp implements CanalEntrega
{
    public function canal(): CanalNotificacion
    {
        return CanalNotificacion::InApp;
    }

    public function proveedor(): string
    {
        return 'interno';
    }

    public function entregar(EnvioNotificacion $envio, Notificacion $notificacion): ResultadoEnvio
    {
        if ($notificacion->usuario_id === null) {
            return ResultadoEnvio::descartado(MotivoDescarte::SinUsuario);
        }

        if (! $notificacion->visible_en_bandeja) {
            $notificacion->forceFill(['visible_en_bandeja' => true])->save();
        }

        return ResultadoEnvio::enviado(null, 'bandeja');
    }
}
