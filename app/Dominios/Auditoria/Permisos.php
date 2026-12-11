<?php

declare(strict_types=1);

namespace App\Dominios\Auditoria;

use App\Nucleo\Seguridad\CatalogoPermisos;

/**
 * Catálogo de permisos del módulo de consulta de auditoría y de la retención de datos de
 * plataforma (docs/auditoria.md, docs/retencion-datos.md).
 *
 * Los permisos plataforma.* además exigen superadministrador: la retención es global.
 */
final class Permisos implements CatalogoPermisos
{
    public const BITACORA_VER = 'auditoria.bitacora.ver';

    public const BITACORA_VER_DETALLE = 'auditoria.bitacora.ver_detalle';

    public const BITACORA_EXPORTAR = 'auditoria.bitacora.exportar';

    public const RETENCION_VER = 'plataforma.retencion.ver';

    public const RETENCION_SIMULAR = 'plataforma.retencion.simular';

    public static function definiciones(): array
    {
        return [
            self::BITACORA_VER => ['descripcion' => 'Buscar en la bitácora de auditoría de la empresa y ver el historial de una entidad'],
            self::BITACORA_VER_DETALLE => ['descripcion' => 'Ver el detalle (valores antes/después enmascarados) de un registro de bitácora', 'sensible' => true],
            self::BITACORA_EXPORTAR => ['descripcion' => 'Exportar la bitácora de auditoría (asíncrono vía motor de Reportes)', 'sensible' => true],
            self::RETENCION_VER => ['descripcion' => 'Ver políticas y ejecuciones de retención de datos de plataforma'],
            self::RETENCION_SIMULAR => ['descripcion' => 'Simular (sin borrar) la retención de datos de plataforma'],
        ];
    }
}
