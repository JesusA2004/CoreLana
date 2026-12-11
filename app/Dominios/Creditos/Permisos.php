<?php

declare(strict_types=1);

namespace App\Dominios\Creditos;

use App\Nucleo\Seguridad\CatalogoPermisos;

/**
 * Catálogo de permisos del dominio Créditos. Ámbito: sucursal del crédito.
 */
final class Permisos implements CatalogoPermisos
{
    public const CREDITO_VER = 'creditos.credito.ver';

    public const CALENDARIO_VER = 'creditos.calendario.ver';

    public const MOVIMIENTO_VER = 'creditos.movimiento.ver';

    public const ESTADO_CUENTA_VER = 'creditos.estado_cuenta.ver';

    public const LIQUIDACION_COTIZAR = 'creditos.liquidacion.cotizar';

    public const CONDONACION_SOLICITAR = 'creditos.condonacion.solicitar';

    public const CONDONACION_AUTORIZAR = 'creditos.condonacion.autorizar';

    public const CARGO_REGISTRAR = 'creditos.cargo.registrar';

    public const APLICACION_REVERSAR = 'creditos.aplicacion.reversar';

    public const CARTERA_VER = 'creditos.cartera.ver';

    public const TRASPASO_VER = 'creditos.traspaso.ver';

    public const TRASPASO_CREAR = 'creditos.traspaso.crear';

    public const TRASPASO_AUTORIZAR = 'creditos.traspaso.autorizar';

    public const TRASPASO_EJECUTAR = 'creditos.traspaso.ejecutar';

    public const INTEGRIDAD_VERIFICAR = 'creditos.integridad.verificar';

    public const POLITICA_CARTERA_VER = 'creditos.politica_cartera.ver';

    public const POLITICA_CARTERA_CONFIGURAR = 'creditos.politica_cartera.configurar';

    public const SALDO_FAVOR_APLICAR = 'creditos.saldo_favor.aplicar';

    /** App cliente: solo sus propios créditos (sin ámbito organizacional; el dominio filtra por persona). */
    public const CLIENTE_CONSULTAR = 'creditos.cliente.consultar';

    public static function definiciones(): array
    {
        return [
            self::CREDITO_VER => ['descripcion' => 'Consultar créditos, saldos y su cartera'],
            self::CALENDARIO_VER => ['descripcion' => 'Consultar el calendario de pagos vigente e histórico'],
            self::MOVIMIENTO_VER => ['descripcion' => 'Consultar los movimientos (libro) del crédito'],
            self::ESTADO_CUENTA_VER => ['descripcion' => 'Consultar el estado de cuenta del crédito'],
            self::LIQUIDACION_COTIZAR => ['descripcion' => 'Cotizar la liquidación anticipada'],
            self::CONDONACION_SOLICITAR => ['descripcion' => 'Solicitar una condonación', 'sensible' => true],
            self::CONDONACION_AUTORIZAR => ['descripcion' => 'Autorizar y aplicar una condonación (límite por monto)', 'sensible' => true, 'por_monto' => true],
            self::CARGO_REGISTRAR => ['descripcion' => 'Registrar cargos por evento (gastos de cobranza, penalizaciones)', 'sensible' => true, 'por_monto' => true],
            self::APLICACION_REVERSAR => ['descripcion' => 'Reversar condonaciones y cargos del crédito', 'sensible' => true],
            self::CARTERA_VER => ['descripcion' => 'Consultar la cartera asignada y la pendiente de traspaso'],
            self::TRASPASO_VER => ['descripcion' => 'Consultar traspasos de cartera'],
            self::TRASPASO_CREAR => ['descripcion' => 'Crear, validar y cancelar traspasos de cartera'],
            self::TRASPASO_AUTORIZAR => ['descripcion' => 'Autorizar traspasos de cartera (no los propios)', 'sensible' => true],
            self::TRASPASO_EJECUTAR => ['descripcion' => 'Ejecutar traspasos de cartera autorizados'],
            self::INTEGRIDAD_VERIFICAR => ['descripcion' => 'Ejecutar la conciliación saldos ↔ movimientos'],
            self::POLITICA_CARTERA_VER => ['descripcion' => 'Consultar la política de cartera (días a vencida, saldo a favor, pago sostenido)'],
            self::POLITICA_CARTERA_CONFIGURAR => ['descripcion' => 'Configurar la política de cartera por empresa o producto', 'sensible' => true],
            self::SALDO_FAVOR_APLICAR => ['descripcion' => 'Aplicar a solicitud el saldo a favor del crédito a sus cuotas', 'sensible' => true],
            self::CLIENTE_CONSULTAR => ['descripcion' => 'App cliente: consultar sus créditos, calendario, saldo y cuenta de depósito'],
        ];
    }
}
