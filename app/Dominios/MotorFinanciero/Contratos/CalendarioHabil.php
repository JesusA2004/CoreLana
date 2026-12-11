<?php

namespace App\Dominios\MotorFinanciero\Contratos;

use DateTimeImmutable;

/**
 * Fuente de días hábiles. El dominio Productos implementa este contrato a partir de
 * sus calendarios operativos y días inhábiles; el motor solo lo consulta.
 */
interface CalendarioHabil
{
    public function esHabil(DateTimeImmutable $fecha): bool;
}
