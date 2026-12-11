<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Enums;

enum CanalGestion: string
{
    case Visita = 'visita';
    case Llamada = 'llamada';
    case WhatsappManual = 'whatsapp_manual';
    case Sms = 'sms';
    case Correo = 'correo';
    case Oficina = 'oficina';
}
