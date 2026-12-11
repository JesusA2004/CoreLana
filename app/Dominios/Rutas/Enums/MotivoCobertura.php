<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Enums;

/** Motivo por el que un gestor volante cubre una ruta. */
enum MotivoCobertura: string
{
    case Incapacidad = 'incapacidad';
    case Enfermedad = 'enfermedad';
    case Vacaciones = 'vacaciones';
    case Baja = 'baja';
    case Permiso = 'permiso';
    case Otro = 'otro';

    /**
     * ¿El gestor fijo está ausente? En ese caso su acceso a la ruta se suspende durante la cobertura.
     */
    public function implicaAusencia(): bool
    {
        return in_array($this, [self::Incapacidad, self::Enfermedad, self::Vacaciones, self::Baja], true);
    }
}
