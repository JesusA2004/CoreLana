<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Excepciones;

use App\Dominios\Seguridad\Excepciones\ExcepcionApi;

/**
 * Regla de negocio de Desembolsos violada. Código estable `desembolsos.<motivo>`; HTTP 422 por omisión
 * (409 en conflictos de estado). Revierte la transacción del llamador.
 */
final class ErrorDesembolso extends ExcepcionApi
{
    /**
     * @param  array<string, mixed>|null  $detalles
     */
    public function __construct(public readonly string $motivo, string $mensaje, ?array $detalles = null, int $estado = 422)
    {
        parent::__construct($estado, 'desembolsos.'.$motivo, $mensaje, $detalles);
    }

    public static function estadoInvalido(string $actual, string $accion): self
    {
        return new self('estado_invalido', "No se puede {$accion} un desembolso en estado {$actual}.", ['estado' => $actual], 409);
    }

    public static function noEncontrada(): self
    {
        return new self('no_encontrada', 'Solicitud de desembolso no encontrada.', null, 404);
    }
}
