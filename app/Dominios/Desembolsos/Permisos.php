<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos;

use App\Nucleo\Seguridad\CatalogoPermisos;

/**
 * Catálogo de permisos del dominio Desembolsos. Las operaciones sobre una solicitud se verifican en el
 * ámbito de su sucursal/nodo (SolicitudDesembolso::ambito()); la ejecución en efectivo, en el de la caja.
 *
 * desembolsos.solicitud.autorizar es `por_monto` (límites por rol/usuario) y admite autorización dual por
 * política (`seguridad.dual.desembolsos.solicitud.autorizar`) o por umbral (`desembolsos.autorizacion_dual_desde`).
 * Las ejecuciones son `por_monto` sobre el neto entregado.
 */
final class Permisos implements CatalogoPermisos
{
    public const SOLICITUD_VER = 'desembolsos.solicitud.ver';

    public const SOLICITUD_CREAR = 'desembolsos.solicitud.crear';

    public const SOLICITUD_EDITAR = 'desembolsos.solicitud.editar';

    public const SOLICITUD_AUTORIZAR = 'desembolsos.solicitud.autorizar';

    public const SOLICITUD_RECOTIZAR = 'desembolsos.solicitud.recotizar';

    public const SOLICITUD_CANCELAR = 'desembolsos.solicitud.cancelar';

    public const SOLICITUD_VER_CLABE = 'desembolsos.solicitud.ver_clabe';

    public const EJECUTAR_EFECTIVO = 'desembolsos.desembolso.ejecutar_efectivo';

    public const EJECUTAR_CAMPO = 'desembolsos.desembolso.ejecutar_campo';

    public const EJECUTAR_SPEI = 'desembolsos.desembolso.ejecutar_spei';

    public const EJECUTAR_DOCUMENTO = 'desembolsos.desembolso.ejecutar_documento';

    public const REINTENTAR = 'desembolsos.desembolso.reintentar';

    public const CONFIRMAR_DISPERSION = 'desembolsos.desembolso.confirmar_dispersion';

    public const DESEMBOLSO_VER = 'desembolsos.desembolso.ver';

    public const LAYOUT_EXPORTAR = 'desembolsos.layout.exportar';

    public const CONFIRMACION_IMPORTAR = 'desembolsos.confirmacion.importar';

    public const COMPROBANTE_VER = 'desembolsos.comprobante.ver';

    public const COMPROBANTE_DESCARGAR = 'desembolsos.comprobante.descargar';

    public const TABLA_AMORTIZACION_DESCARGAR = 'desembolsos.tabla_amortizacion.descargar';

    public const CAMPO_VER = 'desembolsos.campo.ver';

    public const COLOCACION_EXPORTAR = 'desembolsos.colocacion.exportar';

    public const REGLAS_INSTALAR = 'desembolsos.reglas_contables.instalar';

    public static function definiciones(): array
    {
        return [
            self::SOLICITUD_VER => ['descripcion' => 'Consultar solicitudes de desembolso, su desglose e historial'],
            self::SOLICITUD_CREAR => ['descripcion' => 'Crear la solicitud de desembolso de una solicitud de crédito lista para desembolso'],
            self::SOLICITUD_EDITAR => ['descripcion' => 'Editar método, beneficiario y descuentos manuales de una solicitud pendiente'],
            self::SOLICITUD_AUTORIZAR => ['descripcion' => 'Autorizar desembolsos (límite por monto, segregación, dual por política)', 'sensible' => true, 'por_monto' => true],
            self::SOLICITUD_RECOTIZAR => ['descripcion' => 'Recotizar la liquidación del crédito anterior (regresa a pendiente)', 'sensible' => true],
            self::SOLICITUD_CANCELAR => ['descripcion' => 'Cancelar solicitudes de desembolso no ejecutadas', 'sensible' => true],
            self::SOLICITUD_VER_CLABE => ['descripcion' => 'Ver la CLABE completa del beneficiario', 'sensible' => true],
            self::EJECUTAR_EFECTIVO => ['descripcion' => 'Entregar un desembolso en efectivo desde la caja propia', 'sensible' => true, 'por_monto' => true],
            self::EJECUTAR_CAMPO => ['descripcion' => 'Registrar entregas de desembolso en campo (gestor, offline)', 'sensible' => true, 'por_monto' => true],
            self::EJECUTAR_SPEI => ['descripcion' => 'Dispersar desembolsos por transferencia SPEI', 'sensible' => true, 'por_monto' => true],
            self::EJECUTAR_DOCUMENTO => ['descripcion' => 'Registrar desembolsos por cheque u orden de pago en corresponsal', 'sensible' => true, 'por_monto' => true],
            self::REINTENTAR => ['descripcion' => 'Reintentar una dispersión fallida', 'sensible' => true],
            self::CONFIRMAR_DISPERSION => ['descripcion' => 'Confirmar o rechazar manualmente una dispersión enviada', 'sensible' => true],
            self::DESEMBOLSO_VER => ['descripcion' => 'Consultar desembolsos ejecutados, intentos y conciliación'],
            self::LAYOUT_EXPORTAR => ['descripcion' => 'Exportar el layout bancario de dispersión (contiene CLABE completa)', 'sensible' => true],
            self::CONFIRMACION_IMPORTAR => ['descripcion' => 'Importar la confirmación bancaria de un layout de dispersión', 'sensible' => true],
            self::COMPROBANTE_VER => ['descripcion' => 'Consultar el comprobante de desembolso'],
            self::COMPROBANTE_DESCARGAR => ['descripcion' => 'Descargar el comprobante de desembolso en PDF'],
            self::TABLA_AMORTIZACION_DESCARGAR => ['descripcion' => 'Descargar la tabla de amortización definitiva entregada al cliente'],
            self::CAMPO_VER => ['descripcion' => 'Consultar entregas de campo recibidas y en revisión'],
            self::COLOCACION_EXPORTAR => ['descripcion' => 'Exportar la colocación (compatible Lendus)', 'sensible' => true],
            self::REGLAS_INSTALAR => ['descripcion' => 'Instalar las líneas contables de descuentos del evento desembolso.ejecutado'],
        ];
    }
}
