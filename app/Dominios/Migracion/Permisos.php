<?php

declare(strict_types=1);

namespace App\Dominios\Migracion;

use App\Nucleo\Seguridad\CatalogoPermisos;

/**
 * Catálogo de permisos del dominio Migración (ámbito empresa). La autorización de un lote es dual:
 * quien lo carga no puede autorizarlo.
 */
final class Permisos implements CatalogoPermisos
{
    public const LOTE_VER = 'migracion.lote.ver';

    public const LOTE_CARGAR = 'migracion.lote.cargar';

    public const LOTE_VALIDAR = 'migracion.lote.validar';

    public const LOTE_SIMULAR = 'migracion.lote.simular';

    public const LOTE_AUTORIZAR = 'migracion.lote.autorizar';

    public const LOTE_APLICAR = 'migracion.lote.aplicar';

    public const LOTE_REVERTIR = 'migracion.lote.revertir';

    public const CONCILIACION_VER = 'migracion.conciliacion.ver';

    public const CONCILIACION_EXPORTAR = 'migracion.conciliacion.exportar';

    public const MAPEO_VER = 'migracion.mapeo.ver';

    public const MAPEO_CONFIGURAR = 'migracion.mapeo.configurar';

    public const PLANTILLA_VER = 'migracion.plantilla.ver';

    public static function definiciones(): array
    {
        return [
            self::LOTE_VER => ['descripcion' => 'Consultar lotes de migración, su avance y los errores por fila (sin datos personales)'],
            self::LOTE_CARGAR => ['descripcion' => 'Cargar archivos del sistema anterior a un lote de migración', 'sensible' => true],
            self::LOTE_VALIDAR => ['descripcion' => 'Validar un lote de migración'],
            self::LOTE_SIMULAR => ['descripcion' => 'Simular (ensayo sin efectos) la aplicación de un lote'],
            self::LOTE_AUTORIZAR => ['descripcion' => 'Autorizar la aplicación de un lote de migración (no los propios)', 'sensible' => true, 'dual' => true],
            self::LOTE_APLICAR => ['descripcion' => 'Aplicar un lote de migración autorizado (crea créditos y saldos de apertura)', 'sensible' => true],
            self::LOTE_REVERTIR => ['descripcion' => 'Revertir un lote aplicado sin operaciones posteriores', 'sensible' => true],
            self::CONCILIACION_VER => ['descripcion' => 'Consultar la conciliación origen vs CoreLana de un lote'],
            self::CONCILIACION_EXPORTAR => ['descripcion' => 'Exportar la conciliación de un lote (CSV)'],
            self::MAPEO_VER => ['descripcion' => 'Consultar los mapeos de catálogos del sistema anterior'],
            self::MAPEO_CONFIGURAR => ['descripcion' => 'Configurar mapeos de catálogos del sistema anterior', 'sensible' => true],
            self::PLANTILLA_VER => ['descripcion' => 'Consultar y descargar las plantillas canónicas de migración'],
        ];
    }
}
