<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Enums;

/**
 * A quién se atribuye el costo de un gasto para estadísticas («cuánto me cuesta este gestor»):
 * a un colaborador, a una ruta, o a la sucursal / zona / región / empresa completa.
 */
enum AlcanceAtribucionGasto: string
{
    case Individual = 'individual';
    case Ruta = 'ruta';
    case Sucursal = 'sucursal';
    case Zona = 'zona';
    case Region = 'region';
    case Empresa = 'empresa';
}
