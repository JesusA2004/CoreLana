<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Contratos;

use App\Dominios\Comunicaciones\Datos\ResultadoEnvio;
use App\Dominios\Comunicaciones\Enums\CanalNotificacion;
use App\Dominios\Comunicaciones\Modelos\EnvioNotificacion;
use App\Dominios\Comunicaciones\Modelos\Notificacion;

/**
 * Adaptador de un canal de entrega. Nunca lanza por errores del proveedor: los traduce
 * a ResultadoEnvio (reintentable / fallido / descartado).
 */
interface CanalEntrega
{
    public function canal(): CanalNotificacion;

    public function proveedor(): string;

    public function entregar(EnvioNotificacion $envio, Notificacion $notificacion): ResultadoEnvio;
}
