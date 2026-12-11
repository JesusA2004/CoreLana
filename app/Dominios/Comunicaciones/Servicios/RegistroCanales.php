<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Servicios;

use App\Dominios\Comunicaciones\Canales\CanalCorreo;
use App\Dominios\Comunicaciones\Canales\CanalInApp;
use App\Dominios\Comunicaciones\Canales\CanalPush;
use App\Dominios\Comunicaciones\Canales\CanalSms;
use App\Dominios\Comunicaciones\Contratos\CanalEntrega;
use App\Dominios\Comunicaciones\Enums\CanalNotificacion;

final class RegistroCanales
{
    public function para(CanalNotificacion $canal): CanalEntrega
    {
        return match ($canal) {
            CanalNotificacion::Push => app(CanalPush::class),
            CanalNotificacion::Email => app(CanalCorreo::class),
            CanalNotificacion::Sms => app(CanalSms::class),
            CanalNotificacion::InApp => app(CanalInApp::class),
        };
    }
}
