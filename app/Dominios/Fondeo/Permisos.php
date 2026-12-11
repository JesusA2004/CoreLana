<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo;

use App\Nucleo\Seguridad\CatalogoPermisos;

/**
 * Catálogo de permisos del dominio Fondeo (sincronizado por Seguridad). Toda acción de la API verifica
 * su permiso con Autorizador en el ámbito de la empresa (las fuentes de fondeo son corporativas); la
 * asignación de un crédito se verifica en el ámbito de la sucursal del crédito.
 */
final class Permisos implements CatalogoPermisos
{
    public const FUENTE_VER = 'fondeo.fuente.ver';

    public const FUENTE_CREAR = 'fondeo.fuente.crear';

    public const FUENTE_EDITAR = 'fondeo.fuente.editar';

    public const FUENTE_CAMBIAR_ESTADO = 'fondeo.fuente.cambiar_estado';

    public const FUENTE_ELEGIBILIDAD = 'fondeo.fuente.evaluar_elegibilidad';

    public const LINEA_VER = 'fondeo.linea.ver';

    public const LINEA_CREAR = 'fondeo.linea.crear';

    public const LINEA_CAMBIAR_ESTADO = 'fondeo.linea.cambiar_estado';

    public const DISPOSICION_VER = 'fondeo.disposicion.ver';

    public const DISPOSICION_REGISTRAR = 'fondeo.disposicion.registrar';

    public const PAGO_VER = 'fondeo.pago_pasivo.ver';

    public const PAGO_REGISTRAR = 'fondeo.pago_pasivo.registrar';

    public const DEVENGO_EJECUTAR = 'fondeo.devengo.ejecutar';

    public const ASIGNACION_VER = 'fondeo.asignacion.ver';

    public const ASIGNACION_ASIGNAR = 'fondeo.asignacion.asignar';

    public const ASIGNACION_LIBERAR = 'fondeo.asignacion.liberar';

    public const EXPOSICION_VER = 'fondeo.exposicion.ver';

    public const REGLAS_INSTALAR = 'fondeo.reglas_contables.instalar';

    public static function definiciones(): array
    {
        return [
            self::FUENTE_VER => ['descripcion' => 'Consultar fuentes de fondeo y sus condiciones'],
            self::FUENTE_CREAR => ['descripcion' => 'Registrar fuentes de fondeo', 'sensible' => true],
            self::FUENTE_EDITAR => ['descripcion' => 'Editar condiciones y criterios de elegibilidad de una fuente', 'sensible' => true],
            self::FUENTE_CAMBIAR_ESTADO => ['descripcion' => 'Suspender, reactivar o cerrar una fuente de fondeo', 'sensible' => true],
            self::FUENTE_ELEGIBILIDAD => ['descripcion' => 'Evaluar qué fuentes son elegibles para un crédito'],
            self::LINEA_VER => ['descripcion' => 'Consultar líneas de fondeo y su disponible'],
            self::LINEA_CREAR => ['descripcion' => 'Registrar líneas de fondeo', 'sensible' => true, 'por_monto' => true],
            self::LINEA_CAMBIAR_ESTADO => ['descripcion' => 'Suspender, reactivar o cancelar líneas de fondeo', 'sensible' => true],
            self::DISPOSICION_VER => ['descripcion' => 'Consultar disposiciones y su calendario del pasivo'],
            self::DISPOSICION_REGISTRAR => ['descripcion' => 'Registrar disposiciones (drawdowns) de líneas de fondeo', 'sensible' => true, 'por_monto' => true],
            self::PAGO_VER => ['descripcion' => 'Consultar pagos al fondeador'],
            self::PAGO_REGISTRAR => ['descripcion' => 'Registrar pagos de pasivo al fondeador', 'sensible' => true, 'por_monto' => true],
            self::DEVENGO_EJECUTAR => ['descripcion' => 'Devengar intereses del pasivo de fondeo', 'sensible' => true],
            self::ASIGNACION_VER => ['descripcion' => 'Consultar la cartera asignada a fuentes de fondeo'],
            self::ASIGNACION_ASIGNAR => ['descripcion' => 'Asignar o ceder en garantía créditos a una fuente de fondeo', 'sensible' => true],
            self::ASIGNACION_LIBERAR => ['descripcion' => 'Liberar créditos asignados a una fuente de fondeo', 'sensible' => true],
            self::EXPOSICION_VER => ['descripcion' => 'Consultar exposición y concentración por fuente de fondeo'],
            self::REGLAS_INSTALAR => ['descripcion' => 'Instalar las reglas contables (plantilla) de fondeo', 'sensible' => true],
        ];
    }
}
