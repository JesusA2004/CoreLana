<?php

namespace App\Dominios\Originacion\Enums;

enum MomentoVerificacion: string
{
    case Captura = 'captura';
    case Aprobacion = 'aprobacion';
    case ListaDesembolso = 'lista_desembolso';
}
