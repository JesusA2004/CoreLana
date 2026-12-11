<?php

declare(strict_types=1);

namespace App\Dominios\Pagos;

use App\Nucleo\Seguridad\CatalogoPermisos;

/**
 * Catálogo de permisos del dominio Pagos (sincronizado por Seguridad). Toda acción de la API
 * verifica su permiso con Autorizador en el ámbito de la sucursal del crédito (o de la caja).
 */
final class Permisos implements CatalogoPermisos
{
    public const PAGO_VER = 'pagos.pago.ver';

    public const PAGO_EXPORTAR = 'pagos.pago.exportar';

    public const PAGO_REGISTRAR_CAJA = 'pagos.pago.registrar_caja';

    public const PAGO_REGISTRAR_CAMPO = 'pagos.pago.registrar_campo';

    public const PAGO_REGISTRAR_BANCARIO = 'pagos.pago.registrar_bancario';

    public const PAGO_SIMULAR = 'pagos.pago.simular';

    public const PAGO_APLICAR_REVISION = 'pagos.pago.aplicar_revision';

    public const COMPROBANTE_VER = 'pagos.comprobante.ver';

    public const REVERSO_VER = 'pagos.reverso.ver';

    public const REVERSO_SOLICITAR = 'pagos.reverso.solicitar';

    public const REVERSO_AUTORIZAR = 'pagos.reverso.autorizar';

    public const REVERSO_RECHAZAR = 'pagos.reverso.rechazar';

    public const RECIBO_VER = 'pagos.recibo.ver';

    public const RECIBO_DESCARGAR = 'pagos.recibo.descargar';

    public const RECIBO_REIMPRIMIR = 'pagos.recibo.reimprimir';

    public const ESTADO_CUENTA_GENERAR = 'pagos.estado_cuenta.generar';

    public const ESTADO_CUENTA_DESCARGAR = 'pagos.estado_cuenta.descargar';

    public const ESTADO_CUENTA_LOTE = 'pagos.estado_cuenta.lote';

    public const HISTORIAL_VER = 'pagos.historial.ver';

    public const HISTORIAL_DESCARGAR = 'pagos.historial.descargar';

    public const IMPORTACION_VER = 'pagos.importacion.ver';

    public const IMPORTACION_CREAR = 'pagos.importacion.crear';

    public const IMPORTACION_CONFIRMAR = 'pagos.importacion.confirmar';

    public const MEDIO_VER = 'pagos.medio.ver';

    public const MEDIO_CREAR = 'pagos.medio.crear';

    public const MEDIO_EDITAR = 'pagos.medio.editar';

    public const CLIENTE_CONSULTAR = 'pagos.cliente.consultar';

    public static function definiciones(): array
    {
        return [
            self::PAGO_VER => ['descripcion' => 'Consultar pagos y sus aplicaciones'],
            self::PAGO_EXPORTAR => ['descripcion' => 'Exportar pagos (CSV)'],
            self::PAGO_REGISTRAR_CAJA => ['descripcion' => 'Registrar pagos en caja de sucursal', 'sensible' => true, 'por_monto' => true],
            self::PAGO_REGISTRAR_CAMPO => ['descripcion' => 'Registrar cobros de campo (gestor)', 'sensible' => true, 'por_monto' => true],
            self::PAGO_REGISTRAR_BANCARIO => ['descripcion' => 'Registrar pagos bancarios a partir de movimientos/referencias', 'sensible' => true, 'por_monto' => true],
            self::PAGO_SIMULAR => ['descripcion' => 'Simular la aplicación de un pago (sin registrar)'],
            self::PAGO_APLICAR_REVISION => ['descripcion' => 'Resolver y aplicar pagos en revisión', 'sensible' => true, 'por_monto' => true],
            self::COMPROBANTE_VER => ['descripcion' => 'Consultar el comprobante (datos de ticket) de un pago'],
            self::REVERSO_VER => ['descripcion' => 'Consultar reversos de pago'],
            self::REVERSO_SOLICITAR => ['descripcion' => 'Solicitar el reverso de un pago', 'sensible' => true, 'por_monto' => true],
            self::REVERSO_AUTORIZAR => ['descripcion' => 'Autorizar y ejecutar reversos de pago (distinto del solicitante)', 'sensible' => true, 'por_monto' => true, 'dual' => true],
            self::REVERSO_RECHAZAR => ['descripcion' => 'Rechazar solicitudes de reverso de pago', 'sensible' => true],
            self::RECIBO_VER => ['descripcion' => 'Consultar recibos'],
            self::RECIBO_DESCARGAR => ['descripcion' => 'Descargar el PDF del recibo oficial'],
            self::RECIBO_REIMPRIMIR => ['descripcion' => 'Reimprimir recibos (queda en bitácora)', 'sensible' => true],
            self::ESTADO_CUENTA_GENERAR => ['descripcion' => 'Generar estados de cuenta'],
            self::ESTADO_CUENTA_DESCARGAR => ['descripcion' => 'Descargar estados de cuenta en PDF'],
            self::ESTADO_CUENTA_LOTE => ['descripcion' => 'Generar lotes de estados de cuenta / historiales (zip)'],
            self::HISTORIAL_VER => ['descripcion' => 'Consultar el historial de pagos de un crédito'],
            self::HISTORIAL_DESCARGAR => ['descripcion' => 'Descargar el historial de pagos en PDF'],
            self::IMPORTACION_VER => ['descripcion' => 'Consultar importaciones masivas de pagos'],
            self::IMPORTACION_CREAR => ['descripcion' => 'Cargar archivos de pagos (nómina/descuentos) para validación', 'sensible' => true],
            self::IMPORTACION_CONFIRMAR => ['descripcion' => 'Confirmar y aplicar importaciones masivas de pagos', 'sensible' => true, 'por_monto' => true],
            self::MEDIO_VER => ['descripcion' => 'Consultar el catálogo de medios de pago'],
            self::MEDIO_CREAR => ['descripcion' => 'Crear medios de pago', 'sensible' => true],
            self::MEDIO_EDITAR => ['descripcion' => 'Editar o desactivar medios de pago', 'sensible' => true],
            self::CLIENTE_CONSULTAR => ['descripcion' => 'App cliente: consultar sus recibos y documentos'],
        ];
    }
}
