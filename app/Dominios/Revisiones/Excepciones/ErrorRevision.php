<?php

declare(strict_types=1);

namespace App\Dominios\Revisiones\Excepciones;

use App\Dominios\Seguridad\Excepciones\ExcepcionApi;

/**
 * Regla de la bandeja de revisiones violada. Código estable `revisiones.<motivo>`; 422 por omisión.
 */
final class ErrorRevision extends ExcepcionApi
{
    /**
     * @param  array<string, mixed>|null  $detalles
     */
    public function __construct(string $motivo, string $mensaje, ?array $detalles = null, int $estado = 422)
    {
        parent::__construct($estado, 'revisiones.'.$motivo, $mensaje, $detalles);
    }

    public static function noEncontrado(): self
    {
        return new self('caso_no_encontrado', 'Caso de revisión no encontrado.', null, 404);
    }

    public static function segregacion(): self
    {
        return new self('segregacion', 'Segregación de funciones: quien generó la operación no puede atender su propio caso.', null, 403);
    }
}
