<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Excepciones;

use InvalidArgumentException;

/**
 * Regla de negocio de Comunicaciones incumplida (los controladores la traducen a 422).
 */
final class ErrorComunicaciones extends InvalidArgumentException {}
