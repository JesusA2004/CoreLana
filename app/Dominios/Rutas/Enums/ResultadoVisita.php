<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Enums;

/** Resultado capturado por el gestor. */
enum ResultadoVisita: string
{
    case Contactado = 'contactado';
    case NoLocalizado = 'no_localizado';
    case ClienteAusente = 'cliente_ausente';
    case DomicilioIncorrecto = 'domicilio_incorrecto';
    case PromesaPago = 'promesa_pago';
    case PagoRecibido = 'pago_recibido';
    case Negativa = 'negativa';
    case Otro = 'otro';
}
