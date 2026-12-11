<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Excepciones;

use App\Dominios\Seguridad\Excepciones\ExcepcionApi;

/**
 * Regla de negocio de Cobranza violada. Código estable `cobranza.<motivo>`; HTTP 422 por defecto,
 * 409 en conflictos de estado, 404 si no existe.
 */
final class ErrorCobranza extends ExcepcionApi
{
    /**
     * @param  array<string, mixed>|null  $detalles
     */
    public function __construct(string $motivo, string $mensaje, ?array $detalles = null, int $estado = 422)
    {
        parent::__construct($estado, 'cobranza.'.$motivo, $mensaje, $detalles);
    }

    public static function noEncontrado(string $que): self
    {
        return new self('no_encontrado', "{$que} no encontrado.", null, 404);
    }

    public static function estadoInvalido(string $que, string $estado, string $operacion): self
    {
        return new self('estado_invalido', "{$que} en estado {$estado} no admite {$operacion}.", ['estado' => $estado], 409);
    }
}
