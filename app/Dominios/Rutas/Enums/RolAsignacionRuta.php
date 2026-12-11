<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Enums;

/** Rol de un gestor en una ruta (historial_asignaciones_ruta). */
enum RolAsignacionRuta: string
{
    case Titular = 'titular';
    case Suplente = 'suplente';
    case Volante = 'volante';
}
