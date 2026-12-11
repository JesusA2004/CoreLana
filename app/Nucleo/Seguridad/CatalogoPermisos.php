<?php

namespace App\Nucleo\Seguridad;

/**
 * Cada dominio expone su catálogo en app/Dominios/<Dominio>/Permisos.php.
 *
 * Formato:
 *   'pagos.pago.aplicar' => [
 *       'descripcion' => 'Aplicar pagos a créditos',
 *       'sensible'    => true,   // requiere confirmación y queda en bitácora reforzada
 *       'por_monto'   => true,   // sujeto a limites_autorizacion
 *       'dual'        => false,  // por defecto; las políticas de empresa pueden exigir doble autorización
 *   ],
 */
interface CatalogoPermisos
{
    /**
     * @return array<string, array{descripcion: string, sensible?: bool, por_monto?: bool, dual?: bool}>
     */
    public static function definiciones(): array;
}
