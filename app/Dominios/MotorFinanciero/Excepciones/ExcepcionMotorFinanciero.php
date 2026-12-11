<?php

namespace App\Dominios\MotorFinanciero\Excepciones;

use DomainException;

/**
 * Error de configuración o de datos de entrada del motor financiero. El motor
 * falla cerrado: nunca devuelve un cálculo dudoso en silencio.
 */
class ExcepcionMotorFinanciero extends DomainException {}
