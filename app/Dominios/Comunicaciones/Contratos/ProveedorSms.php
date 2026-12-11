<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Contratos;

use App\Dominios\Comunicaciones\Datos\ResultadoEnvio;
use App\Dominios\Comunicaciones\Servicios\ProveedorSmsBitacora;
use Illuminate\Container\Attributes\Bind;

/**
 * Proveedor de SMS (sin proveedor contratado aún). La implementación por defecto solo
 * deja constancia en el log, con el teléfono enmascarado.
 */
#[Bind(ProveedorSmsBitacora::class)]
interface ProveedorSms
{
    public function nombre(): string;

    public function enviar(int $empresaId, string $telefono, string $mensaje): ResultadoEnvio;
}
