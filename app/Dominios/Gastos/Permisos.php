<?php

declare(strict_types=1);

namespace App\Dominios\Gastos;

use App\Nucleo\Seguridad\CatalogoPermisos;

/**
 * Catálogo de permisos del dominio Gastos. Las operaciones sobre un gasto se verifican en el
 * ámbito de su sucursal/nodo (Gasto::ambito()); los catálogos y reportes en el de la empresa
 * (los reportes filtran por el alcance del usuario).
 *
 * gastos.gasto.autorizar es `por_monto`: los límites por rol/usuario (limites_autorizacion)
 * definen los niveles de autorización (un gerente hasta X, un director hasta Y). `dual` puede
 * activarse por empresa con la configuración `seguridad.dual.gastos.gasto.autorizar`, o por
 * categoría con autorizacion_dual_desde.
 */
final class Permisos implements CatalogoPermisos
{
    public const GASTO_VER = 'gastos.gasto.ver';

    public const GASTO_CREAR = 'gastos.gasto.crear';

    public const GASTO_EDITAR = 'gastos.gasto.editar';

    public const GASTO_SOLICITAR = 'gastos.gasto.solicitar';

    public const GASTO_AUTORIZAR = 'gastos.gasto.autorizar';

    public const GASTO_RECHAZAR = 'gastos.gasto.rechazar';

    public const GASTO_PAGAR = 'gastos.gasto.pagar';

    public const GASTO_COMPROBAR = 'gastos.gasto.comprobar';

    public const GASTO_CANCELAR = 'gastos.gasto.cancelar';

    public const GASTO_REVERSAR = 'gastos.gasto.reversar';

    public const GASTO_EXPORTAR = 'gastos.gasto.exportar';

    public const COMPROBANTE_VER = 'gastos.comprobante.ver';

    public const COMPROBANTE_SUBIR = 'gastos.comprobante.subir';

    public const CATEGORIA_VER = 'gastos.categoria.ver';

    public const CATEGORIA_CREAR = 'gastos.categoria.crear';

    public const CATEGORIA_EDITAR = 'gastos.categoria.editar';

    public const CATEGORIA_DESACTIVAR = 'gastos.categoria.desactivar';

    public const CLASIFICACION_VER = 'gastos.clasificacion.ver';

    public const CLASIFICACION_GESTIONAR = 'gastos.clasificacion.gestionar';

    public const CATALOGO_INSTALAR = 'gastos.catalogo.instalar';

    public const PROVEEDOR_VER = 'gastos.proveedor.ver';

    public const PROVEEDOR_VER_RFC = 'gastos.proveedor.ver_rfc';

    public const PROVEEDOR_CREAR = 'gastos.proveedor.crear';

    public const PROVEEDOR_EDITAR = 'gastos.proveedor.editar';

    public const PROVEEDOR_DESACTIVAR = 'gastos.proveedor.desactivar';

    public const RECURRENTE_VER = 'gastos.recurrente.ver';

    public const RECURRENTE_CREAR = 'gastos.recurrente.crear';

    public const RECURRENTE_EDITAR = 'gastos.recurrente.editar';

    public const RECURRENTE_DESACTIVAR = 'gastos.recurrente.desactivar';

    public const RECURRENTE_GENERAR = 'gastos.recurrente.generar';

    public const REPORTE_VER = 'gastos.reporte.ver';

    public const REPORTE_EXPORTAR = 'gastos.reporte.exportar';

    public static function definiciones(): array
    {
        return [
            self::GASTO_VER => ['descripcion' => 'Consultar gastos, su historial y autorizaciones'],
            self::GASTO_CREAR => ['descripcion' => 'Registrar gastos en borrador'],
            self::GASTO_EDITAR => ['descripcion' => 'Editar gastos en borrador'],
            self::GASTO_SOLICITAR => ['descripcion' => 'Enviar un gasto a autorización'],
            self::GASTO_AUTORIZAR => ['descripcion' => 'Autorizar gastos (límite por monto, segregación)', 'sensible' => true, 'por_monto' => true],
            self::GASTO_RECHAZAR => ['descripcion' => 'Rechazar solicitudes de gasto', 'sensible' => true],
            self::GASTO_PAGAR => ['descripcion' => 'Pagar gastos autorizados (caja propia o banco)', 'sensible' => true, 'por_monto' => true],
            self::GASTO_COMPROBAR => ['descripcion' => 'Marcar un gasto pagado como comprobado'],
            self::GASTO_CANCELAR => ['descripcion' => 'Cancelar gastos no pagados', 'sensible' => true],
            self::GASTO_REVERSAR => ['descripcion' => 'Reversar gastos pagados (contra-asiento y reintegro)', 'sensible' => true, 'por_monto' => true],
            self::GASTO_EXPORTAR => ['descripcion' => 'Exportar gastos (layout compatible Lendus y relación PDF)', 'sensible' => true],
            self::COMPROBANTE_VER => ['descripcion' => 'Consultar y descargar comprobantes de gasto'],
            self::COMPROBANTE_SUBIR => ['descripcion' => 'Adjuntar comprobantes (CFDI, tickets, fotos)'],
            self::CATEGORIA_VER => ['descripcion' => 'Consultar categorías de gasto'],
            self::CATEGORIA_CREAR => ['descripcion' => 'Crear categorías de gasto'],
            self::CATEGORIA_EDITAR => ['descripcion' => 'Editar categorías de gasto'],
            self::CATEGORIA_DESACTIVAR => ['descripcion' => 'Desactivar categorías de gasto'],
            self::CLASIFICACION_VER => ['descripcion' => 'Consultar clasificaciones KPI/OPEX de gasto'],
            self::CLASIFICACION_GESTIONAR => ['descripcion' => 'Crear y editar clasificaciones KPI/OPEX de gasto'],
            self::CATALOGO_INSTALAR => ['descripcion' => 'Instalar el catálogo base de gastos y sus reglas contables'],
            self::PROVEEDOR_VER => ['descripcion' => 'Consultar proveedores de gasto (RFC enmascarado)'],
            self::PROVEEDOR_VER_RFC => ['descripcion' => 'Ver el RFC completo de proveedores', 'sensible' => true],
            self::PROVEEDOR_CREAR => ['descripcion' => 'Registrar proveedores de gasto'],
            self::PROVEEDOR_EDITAR => ['descripcion' => 'Editar proveedores de gasto'],
            self::PROVEEDOR_DESACTIVAR => ['descripcion' => 'Desactivar proveedores de gasto'],
            self::RECURRENTE_VER => ['descripcion' => 'Consultar plantillas de gasto recurrente'],
            self::RECURRENTE_CREAR => ['descripcion' => 'Crear plantillas de gasto recurrente'],
            self::RECURRENTE_EDITAR => ['descripcion' => 'Editar plantillas de gasto recurrente'],
            self::RECURRENTE_DESACTIVAR => ['descripcion' => 'Desactivar plantillas de gasto recurrente'],
            self::RECURRENTE_GENERAR => ['descripcion' => 'Generar manualmente los borradores de gastos recurrentes'],
            self::REPORTE_VER => ['descripcion' => 'Consultar reportes de gastos por periodo, sucursal, categoría y clasificación OPEX'],
            self::REPORTE_EXPORTAR => ['descripcion' => 'Generar la relación de gastos en PDF', 'sensible' => true],
        ];
    }
}
