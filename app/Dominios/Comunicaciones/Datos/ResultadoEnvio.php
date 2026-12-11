<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Datos;

use App\Dominios\Comunicaciones\Enums\MotivoDescarte;

/**
 * Resultado de un adaptador de canal.
 */
final readonly class ResultadoEnvio
{
    private function __construct(
        public string $tipo,
        public ?string $idExterno = null,
        public ?string $error = null,
        public ?MotivoDescarte $motivo = null,
        public ?string $destinoEnmascarado = null,
    ) {}

    public static function enviado(?string $idExterno = null, ?string $destino = null): self
    {
        return new self('enviado', $idExterno, null, null, $destino);
    }

    /** Error temporal (red, 429, 5xx): el job reintenta con backoff. */
    public static function reintentable(string $error, ?string $destino = null): self
    {
        return new self('reintentable', null, $error, null, $destino);
    }

    public static function fallido(string $error, ?string $destino = null): self
    {
        return new self('fallido', null, $error, null, $destino);
    }

    public static function descartado(MotivoDescarte $motivo, ?string $detalle = null): self
    {
        return new self('descartado', null, $detalle, $motivo);
    }
}
