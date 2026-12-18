<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Datos;

final readonly class RespuestaFcm
{
    public const OK = 'ok';

    public const TOKEN_INVALIDO = 'token_invalido';

    public const REINTENTABLE = 'reintentable';

    public const ERROR = 'error';

    public function __construct(
        public string $estado,
        public ?string $idExterno = null,
        public ?string $error = null,
        /** Código del proveedor (UNREGISTERED, QUOTA_EXCEEDED, HTTP 503, conexion...). */
        public ?string $codigo = null,
    ) {}
}
