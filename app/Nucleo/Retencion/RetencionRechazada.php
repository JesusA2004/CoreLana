<?php

declare(strict_types=1);

namespace App\Nucleo\Retencion;

use RuntimeException;

/** La política apunta a una tabla inmutable, prohibida o inexistente. */
final class RetencionRechazada extends RuntimeException {}
