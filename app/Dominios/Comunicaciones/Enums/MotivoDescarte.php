<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Enums;

enum MotivoDescarte: string
{
    case Preferencia = 'preferencia';
    case SinConsentimiento = 'sin_consentimiento';
    case SinUsuario = 'sin_usuario';
    case SinDestino = 'sin_destino';
    case SinDispositivos = 'sin_dispositivos';
    case SinPlantilla = 'sin_plantilla';
    case TokensInvalidos = 'tokens_invalidos';
}
