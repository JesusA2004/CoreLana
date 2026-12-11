<?php

declare(strict_types=1);

namespace App\Dominios\Impresion;

use App\Nucleo\Seguridad\CatalogoPermisos;

/**
 * Catálogo de permisos del dominio Impresión (plantillas de ticket y recursos de marca).
 */
final class Permisos implements CatalogoPermisos
{
    public static function definiciones(): array
    {
        return [
            'impresion.plantilla.ver' => ['descripcion' => 'Consultar plantillas de ticket, versiones y el catálogo de variables'],
            'impresion.plantilla.crear' => ['descripcion' => 'Crear plantillas de ticket (borrador)', 'sensible' => true],
            'impresion.plantilla.editar' => ['descripcion' => 'Editar el borrador de una plantilla de ticket', 'sensible' => true],
            'impresion.plantilla.publicar' => ['descripcion' => 'Publicar una versión de plantilla de ticket', 'sensible' => true],
            'impresion.plantilla.archivar' => ['descripcion' => 'Archivar plantillas de ticket', 'sensible' => true],
            'impresion.plantilla.restaurar' => ['descripcion' => 'Volver a publicar una versión anterior de la plantilla', 'sensible' => true],
            'impresion.recurso.subir' => ['descripcion' => 'Subir logotipos y fondos para tickets', 'sensible' => true],
            'impresion.recurso.eliminar' => ['descripcion' => 'Dar de baja logotipos y fondos de tickets', 'sensible' => true],
            'impresion.vista_previa.ver' => ['descripcion' => 'Obtener la vista previa de un ticket con datos de ejemplo'],
            'impresion.bitacora.ver' => ['descripcion' => 'Consultar la bitácora de cambios de las plantillas de ticket'],
        ];
    }
}
