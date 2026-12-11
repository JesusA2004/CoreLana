<?php

namespace App\Dominios\Contabilidad;

use App\Nucleo\Seguridad\CatalogoPermisos;

/**
 * Catálogo de permisos del dominio Contabilidad (sincronizado por Seguridad).
 */
final class Permisos implements CatalogoPermisos
{
    public const CATALOGO_VER = 'contabilidad.catalogo.ver';

    public const CATALOGO_INSTALAR = 'contabilidad.catalogo.instalar';

    public const CUENTA_CREAR = 'contabilidad.cuenta.crear';

    public const CUENTA_EDITAR = 'contabilidad.cuenta.editar';

    public const REGLA_VER = 'contabilidad.regla.ver';

    public const REGLA_GESTIONAR = 'contabilidad.regla.gestionar';

    public const POLIZA_VER = 'contabilidad.poliza.ver';

    public const POLIZA_CREAR = 'contabilidad.poliza.crear';

    public const POLIZA_ELIMINAR_BORRADOR = 'contabilidad.poliza.eliminar_borrador';

    public const POLIZA_CONTABILIZAR = 'contabilidad.poliza.contabilizar';

    public const POLIZA_REVERSAR = 'contabilidad.poliza.reversar';

    public const PERIODO_VER = 'contabilidad.periodo.ver';

    public const PERIODO_ABRIR = 'contabilidad.periodo.abrir';

    public const PERIODO_INICIAR_CIERRE = 'contabilidad.periodo.iniciar_cierre';

    public const PERIODO_CERRAR = 'contabilidad.periodo.cerrar';

    public const PERIODO_REABRIR = 'contabilidad.periodo.reabrir';

    public const BALANZA_VER = 'contabilidad.balanza.ver';

    public const BALANZA_EXPORTAR = 'contabilidad.balanza.exportar';

    public const MAYOR_VER = 'contabilidad.mayor.ver';

    public const DIARIO_VER = 'contabilidad.diario.ver';

    public const ESTADOS_FINANCIEROS_VER = 'contabilidad.estados_financieros.ver';

    public const CONCILIACION_VER = 'contabilidad.conciliacion.ver';

    public static function definiciones(): array
    {
        return [
            self::CATALOGO_VER => ['descripcion' => 'Ver el catálogo de cuentas contables'],
            self::CATALOGO_INSTALAR => ['descripcion' => 'Instalar el catálogo contable base (plantilla)', 'sensible' => true],
            self::CUENTA_CREAR => ['descripcion' => 'Crear cuentas contables', 'sensible' => true],
            self::CUENTA_EDITAR => ['descripcion' => 'Editar nombre/estado de cuentas contables', 'sensible' => true],
            self::REGLA_VER => ['descripcion' => 'Ver reglas de contabilización automática'],
            self::REGLA_GESTIONAR => ['descripcion' => 'Crear o modificar reglas de contabilización', 'sensible' => true, 'dual' => true],
            self::POLIZA_VER => ['descripcion' => 'Ver pólizas contables'],
            self::POLIZA_CREAR => ['descripcion' => 'Capturar pólizas manuales (borrador)', 'sensible' => true],
            self::POLIZA_ELIMINAR_BORRADOR => ['descripcion' => 'Eliminar pólizas en borrador'],
            self::POLIZA_CONTABILIZAR => ['descripcion' => 'Contabilizar pólizas manuales', 'sensible' => true, 'por_monto' => true],
            self::POLIZA_REVERSAR => ['descripcion' => 'Reversar pólizas contabilizadas', 'sensible' => true, 'por_monto' => true],
            self::PERIODO_VER => ['descripcion' => 'Ver periodos contables'],
            self::PERIODO_ABRIR => ['descripcion' => 'Abrir periodos contables'],
            self::PERIODO_INICIAR_CIERRE => ['descripcion' => 'Iniciar el cierre de un periodo contable', 'sensible' => true],
            self::PERIODO_CERRAR => ['descripcion' => 'Cerrar periodos contables', 'sensible' => true],
            self::PERIODO_REABRIR => ['descripcion' => 'Reabrir un periodo contable cerrado', 'sensible' => true, 'dual' => true],
            self::BALANZA_VER => ['descripcion' => 'Ver la balanza de comprobación'],
            self::BALANZA_EXPORTAR => ['descripcion' => 'Exportar la balanza de comprobación'],
            self::MAYOR_VER => ['descripcion' => 'Ver el libro mayor'],
            self::DIARIO_VER => ['descripcion' => 'Ver el libro diario'],
            self::ESTADOS_FINANCIEROS_VER => ['descripcion' => 'Ver estado de resultados y balance general'],
            self::CONCILIACION_VER => ['descripcion' => 'Consultar saldos contables para conciliación'],
        ];
    }
}
