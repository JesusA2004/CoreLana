<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Servicios;

use RuntimeException;

/** @internal Fuerza la reversión de la transacción de ServicioPagos::simular(). */
final class SimulacionTerminada extends RuntimeException {}
