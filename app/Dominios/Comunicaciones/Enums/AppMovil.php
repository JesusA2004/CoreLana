<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Enums;

/**
 * App que registró el token push. El usuario cliente solo recibe en la app cliente;
 * los usuarios internos en las apps operativas (gestor, ejecutivo, supervisor).
 */
enum AppMovil: string
{
    case Gestor = 'gestor';
    case Cliente = 'cliente';
    case Ejecutivo = 'ejecutivo';
    case Supervisor = 'supervisor';

    /**
     * @return list<string>
     */
    public static function paraTipoUsuario(string $tipoUsuario): array
    {
        return $tipoUsuario === 'cliente'
            ? [self::Cliente->value]
            : [self::Gestor->value, self::Ejecutivo->value, self::Supervisor->value];
    }
}
