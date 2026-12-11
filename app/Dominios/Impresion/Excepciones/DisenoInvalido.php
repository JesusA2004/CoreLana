<?php

declare(strict_types=1);

namespace App\Dominios\Impresion\Excepciones;

use InvalidArgumentException;

/** El diseño no cumple la especificación v1 (bloques, variables, límites o recursos). */
final class DisenoInvalido extends InvalidArgumentException
{
    /**
     * @param  list<array{ruta: string, mensaje: string}>  $errores
     */
    public function __construct(public readonly array $errores)
    {
        parent::__construct('El diseño del ticket no es válido: '.($errores[0]['ruta'] ?? '').' '.($errores[0]['mensaje'] ?? ''));
    }
}
