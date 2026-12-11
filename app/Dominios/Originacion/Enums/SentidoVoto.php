<?php

namespace App\Dominios\Originacion\Enums;

enum SentidoVoto: string
{
    case AFavor = 'a_favor';
    case EnContra = 'en_contra';
    case Abstencion = 'abstencion';
}
