<?php

declare(strict_types=1);

namespace App\Dominios\Grupos\Enums;

/**
 * Mesa directiva del grupo. Los cargos directivos son únicos entre las integrantes activas
 * (índice único parcial integrantes_cargo_activo).
 */
enum CargoIntegrante: string
{
    case Presidenta = 'presidenta';
    case Tesorera = 'tesorera';
    case Secretaria = 'secretaria';
    case Integrante = 'integrante';

    public function esDirectivo(): bool
    {
        return $this !== self::Integrante;
    }
}
