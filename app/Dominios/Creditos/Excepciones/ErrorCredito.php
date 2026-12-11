<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Excepciones;

use App\Dominios\Seguridad\Excepciones\ExcepcionApi;

/**
 * Regla de negocio de Créditos violada. Código estable `creditos.<motivo>`; HTTP 422 por defecto,
 * 409 en conflictos de estado, 404 si no existe. Los dominios que llaman a ServicioCredito dentro de
 * su transacción deben dejar que la excepción la revierta.
 */
final class ErrorCredito extends ExcepcionApi
{
    /**
     * @param  array<string, mixed>|null  $detalles
     */
    public function __construct(string $motivo, string $mensaje, ?array $detalles = null, int $estado = 422)
    {
        parent::__construct($estado, 'creditos.'.$motivo, $mensaje, $detalles);
    }

    public static function noEncontrado(string $que = 'Crédito'): self
    {
        return new self('no_encontrado', "{$que} no encontrado.", null, 404);
    }

    public static function transicionInvalida(string $desde, string $hacia): self
    {
        return new self('transicion_invalida', "El crédito no puede pasar de {$desde} a {$hacia}.", ['desde' => $desde, 'hacia' => $hacia], 409);
    }

    public static function noActivo(string $estado): self
    {
        return new self('credito_no_activo', "El crédito no admite la operación en estado {$estado}.", ['estado' => $estado], 409);
    }
}
