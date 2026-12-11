<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Excepciones;

use InvalidArgumentException;

final class PlantillaInvalida extends InvalidArgumentException
{
    /**
     * @param  list<string>  $errores
     */
    public function __construct(public readonly array $errores)
    {
        parent::__construct(implode(' ', $errores));
    }
}
