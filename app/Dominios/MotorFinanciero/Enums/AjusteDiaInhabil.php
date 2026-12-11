<?php

namespace App\Dominios\MotorFinanciero\Enums;

/**
 * Política para fechas de vencimiento que caen en día inhábil.
 * La secuencia nominal de fechas nunca se altera; solo se ajusta cada vencimiento.
 */
enum AjusteDiaInhabil: string
{
    /** Se respeta la fecha aunque sea inhábil. */
    case Ninguno = 'ninguno';

    /** Se recorre al siguiente día hábil. */
    case SiguienteHabil = 'siguiente_habil';

    /** Se adelanta al día hábil anterior. */
    case AnteriorHabil = 'anterior_habil';
}
