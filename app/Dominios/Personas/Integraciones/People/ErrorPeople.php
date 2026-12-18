<?php

declare(strict_types=1);

namespace App\Dominios\Personas\Integraciones\People;

use RuntimeException;

/**
 * Falla de la API de People con su `codigo` del contrato (no_autenticado, sin_permiso,
 * parametros_invalidos, limite_excedido, no_encontrado...) o de transporte (conexion, servidor).
 * El mensaje es en español y nunca contiene el token.
 */
final class ErrorPeople extends RuntimeException
{
    /**
     * @param  array<string, mixed>  $errores
     */
    public function __construct(
        string $mensaje,
        public readonly string $codigo,
        public readonly int $estado = 0,
        public readonly ?string $habilidadRequerida = null,
        public readonly array $errores = [],
    ) {
        parent::__construct($mensaje);
    }
}
