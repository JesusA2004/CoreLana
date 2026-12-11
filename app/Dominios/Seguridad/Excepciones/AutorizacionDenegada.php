<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Excepciones;

use Illuminate\Auth\Access\AuthorizationException;

/**
 * Denegación del Autorizador con un código de motivo estable (para la API y bitácora).
 *
 * Códigos: sin_contexto_empresa, permiso_inexistente, usuario_bloqueado, dispositivo_no_autorizado,
 * token_de_otra_empresa, ambito_invalido, ambito_de_otra_empresa, sin_permiso, fuera_de_ambito,
 * sin_limite_autorizacion, monto_excede_limite, segregacion_funciones.
 */
final class AutorizacionDenegada extends AuthorizationException
{
    public function __construct(public readonly string $motivo, string $mensaje = 'No autorizado para realizar esta operación.')
    {
        parent::__construct($mensaje);
        $this->withStatus(403);
    }
}
