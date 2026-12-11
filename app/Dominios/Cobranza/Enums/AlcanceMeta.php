<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Enums;

/**
 * Dimensión de atribución de metas y efectividad (CLAUDE.md: KPI por persona y por ruta por separado).
 *  - gestor: meta = cuotas de los créditos cuyo titular al inicio del periodo es el gestor; cobrado = lo que
 *    la persona operó (gestor operativo: quien cobró, volante incluido).
 *  - ruta: meta = cuotas de los créditos de la ruta al inicio; cobrado = pagos atribuidos a la ruta.
 *  - sucursal: sucursal del crédito.
 */
enum AlcanceMeta: string
{
    case Gestor = 'gestor';
    case Ruta = 'ruta';
    case Sucursal = 'sucursal';
}
