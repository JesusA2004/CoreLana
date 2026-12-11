<?php

namespace App\Dominios\Tesoreria;

use App\Dominios\Tesoreria\Enums\TipoTraslado;
use App\Nucleo\Seguridad\CatalogoPermisos;

/**
 * Catálogo de permisos del dominio Tesorería (sincronizado por Seguridad).
 * Toda acción de la API tiene su permiso, incluidas las consultas.
 */
final class Permisos implements CatalogoPermisos
{
    public const CONFIGURACION_VER = 'tesoreria.configuracion.ver';

    public const CONFIGURACION_EDITAR = 'tesoreria.configuracion.editar';

    public const BANCO_VER = 'tesoreria.banco.ver';

    public const BANCO_CREAR = 'tesoreria.banco.crear';

    public const BANCO_EDITAR = 'tesoreria.banco.editar';

    public const CUENTA_VER = 'tesoreria.cuenta_bancaria.ver';

    public const CUENTA_VER_COMPLETA = 'tesoreria.cuenta_bancaria.ver_completa';

    public const CUENTA_CREAR = 'tesoreria.cuenta_bancaria.crear';

    public const CUENTA_EDITAR = 'tesoreria.cuenta_bancaria.editar';

    public const CUENTA_CONFIGURAR_INTEGRACION = 'tesoreria.cuenta_bancaria.configurar_integracion';

    public const LAYOUT_VER = 'tesoreria.layout.ver';

    public const LAYOUT_GESTIONAR = 'tesoreria.layout.gestionar';

    public const ESTADO_CUENTA_VER = 'tesoreria.estado_cuenta.ver';

    public const ESTADO_CUENTA_IMPORTAR = 'tesoreria.estado_cuenta.importar';

    public const MOVIMIENTO_VER = 'tesoreria.movimiento.ver';

    public const MOVIMIENTO_REGISTRAR = 'tesoreria.movimiento.registrar';

    public const MOVIMIENTO_REVERSAR = 'tesoreria.movimiento.reversar';

    public const CONCILIACION_VER = 'tesoreria.conciliacion.ver';

    public const CONCILIACION_EJECUTAR = 'tesoreria.conciliacion.ejecutar';

    public const CONCILIACION_MANUAL = 'tesoreria.conciliacion.conciliar_manual';

    public const CONCILIACION_DESHACER = 'tesoreria.conciliacion.deshacer';

    public const CUENTA_DEPOSITO_VER = 'tesoreria.cuenta_deposito.ver';

    public const CUENTA_DEPOSITO_CONFIGURAR = 'tesoreria.cuenta_deposito.configurar';

    public const CUENTA_DEPOSITO_CERRAR = 'tesoreria.cuenta_deposito.cerrar';

    public const REFERENCIA_VER = 'tesoreria.referencia_pago.ver';

    public const REFERENCIA_VALIDAR = 'tesoreria.referencia_pago.validar';

    public const POSICION_VER = 'tesoreria.posicion.ver';

    public const FLUJO_VER = 'tesoreria.flujo.ver';

    /** Acciones de fondeos y remesas: tesoreria.<fondeo|remesa>.<accion>. */
    public const ACCIONES_TRASLADO = ['ver', 'solicitar', 'autorizar', 'enviar', 'confirmar_recepcion', 'rechazar', 'cancelar'];

    public static function traslado(TipoTraslado $tipo, string $accion): string
    {
        return 'tesoreria.'.$tipo->value.'.'.$accion;
    }

    public static function definiciones(): array
    {
        $definiciones = [
            self::CONFIGURACION_VER => ['descripcion' => 'Ver la configuración de tesorería'],
            self::CONFIGURACION_EDITAR => ['descripcion' => 'Editar umbrales, prefijo de referencias y tolerancias de tesorería', 'sensible' => true],
            self::BANCO_VER => ['descripcion' => 'Ver el catálogo de bancos'],
            self::BANCO_CREAR => ['descripcion' => 'Agregar bancos al catálogo'],
            self::BANCO_EDITAR => ['descripcion' => 'Editar bancos del catálogo'],
            self::CUENTA_VER => ['descripcion' => 'Ver cuentas bancarias (número y CLABE enmascarados)'],
            self::CUENTA_VER_COMPLETA => ['descripcion' => 'Ver número de cuenta y CLABE completos', 'sensible' => true],
            self::CUENTA_CREAR => ['descripcion' => 'Dar de alta cuentas bancarias', 'sensible' => true],
            self::CUENTA_EDITAR => ['descripcion' => 'Editar o desactivar cuentas bancarias', 'sensible' => true],
            self::CUENTA_CONFIGURAR_INTEGRACION => ['descripcion' => 'Registrar credenciales (API keys) de integración bancaria', 'sensible' => true],
            self::LAYOUT_VER => ['descripcion' => 'Ver layouts de estados de cuenta'],
            self::LAYOUT_GESTIONAR => ['descripcion' => 'Crear y editar layouts de estados de cuenta'],
            self::ESTADO_CUENTA_VER => ['descripcion' => 'Ver estados de cuenta importados y su reporte de validación'],
            self::ESTADO_CUENTA_IMPORTAR => ['descripcion' => 'Importar estados de cuenta bancarios'],
            self::MOVIMIENTO_VER => ['descripcion' => 'Consultar movimientos bancarios'],
            self::MOVIMIENTO_REGISTRAR => ['descripcion' => 'Registrar movimientos bancarios manuales', 'sensible' => true, 'por_monto' => true],
            self::MOVIMIENTO_REVERSAR => ['descripcion' => 'Compensar (reversar) un movimiento bancario manual', 'sensible' => true, 'por_monto' => true],
            self::CONCILIACION_VER => ['descripcion' => 'Ver conciliaciones, pendientes y excepciones'],
            self::CONCILIACION_EJECUTAR => ['descripcion' => 'Ejecutar la conciliación automática'],
            self::CONCILIACION_MANUAL => ['descripcion' => 'Conciliar manualmente movimientos con operaciones', 'sensible' => true],
            self::CONCILIACION_DESHACER => ['descripcion' => 'Deshacer una conciliación', 'sensible' => true],
            self::CUENTA_DEPOSITO_VER => ['descripcion' => 'Ver la configuración e historial de cuentas de depósito para clientes'],
            self::CUENTA_DEPOSITO_CONFIGURAR => ['descripcion' => 'Configurar la cuenta de depósito para clientes (nueva versión)', 'sensible' => true],
            self::CUENTA_DEPOSITO_CERRAR => ['descripcion' => 'Cerrar una configuración de cuenta de depósito', 'sensible' => true],
            self::REFERENCIA_VER => ['descripcion' => 'Consultar referencias de pago'],
            self::REFERENCIA_VALIDAR => ['descripcion' => 'Validar referencias de pago'],
            self::POSICION_VER => ['descripcion' => 'Ver la posición de efectivo y saldos por cuenta'],
            self::FLUJO_VER => ['descripcion' => 'Ver la proyección de flujo de efectivo'],
        ];

        $descripciones = [
            'ver' => ['Consultar %s', false, false, false],
            'solicitar' => ['Solicitar/registrar %s', true, true, false],
            'autorizar' => ['Autorizar %s', true, true, true],
            'enviar' => ['Marcar como enviado %s', true, true, false],
            'confirmar_recepcion' => ['Confirmar la recepción de %s', true, true, false],
            'rechazar' => ['Rechazar %s', true, false, false],
            'cancelar' => ['Cancelar %s', true, false, false],
        ];

        foreach (TipoTraslado::cases() as $tipo) {
            $nombre = $tipo === TipoTraslado::Fondeo ? 'fondeos' : 'remesas';
            foreach (self::ACCIONES_TRASLADO as $accion) {
                [$texto, $sensible, $porMonto, $dual] = $descripciones[$accion];
                $definiciones[self::traslado($tipo, $accion)] = [
                    'descripcion' => sprintf($texto, $nombre),
                    'sensible' => $sensible,
                    'por_monto' => $porMonto,
                    'dual' => $dual,
                ];
            }
        }

        return $definiciones;
    }
}
