<?php

declare(strict_types=1);

namespace App\Dominios\Caja;

use App\Nucleo\Seguridad\CatalogoPermisos;

/**
 * Catálogo de permisos del dominio Caja (sincronizado por Seguridad). Toda acción de la API
 * verifica su permiso con Autorizador en el ámbito de la caja (empresa → sucursal → nodo → caja).
 */
final class Permisos implements CatalogoPermisos
{
    public const CAJA_VER = 'caja.caja.ver';

    public const CAJA_CREAR = 'caja.caja.crear';

    public const CAJA_EDITAR = 'caja.caja.editar';

    public const CAJA_CAMBIAR_ESTADO = 'caja.caja.cambiar_estado';

    public const CAJA_DISPOSITIVOS = 'caja.caja.gestionar_dispositivos';

    public const DENOMINACION_VER = 'caja.denominacion.ver';

    public const DENOMINACION_GESTIONAR = 'caja.denominacion.gestionar';

    public const SESION_ABRIR = 'caja.sesion.abrir';

    public const SESION_VER = 'caja.sesion.ver';

    public const SESION_VER_OTRAS = 'caja.sesion.ver_otras';

    public const SESION_OPERAR_OTRAS = 'caja.sesion.operar_otras';

    public const SESION_AUTORIZAR_APERTURA = 'caja.sesion.autorizar_apertura';

    public const SESION_INICIAR_CORTE = 'caja.sesion.iniciar_corte';

    public const SESION_CERRAR = 'caja.sesion.cerrar';

    public const SESION_AUTORIZAR_CIERRE = 'caja.sesion.autorizar_cierre';

    public const SESION_CANCELAR = 'caja.sesion.cancelar';

    public const HISTORIAL_VER = 'caja.historial.ver';

    public const MOVIMIENTO_VER = 'caja.movimiento.ver';

    public const INGRESO_REGISTRAR = 'caja.ingreso.registrar';

    public const EGRESO_REGISTRAR = 'caja.egreso.registrar';

    public const EGRESO_AUTORIZAR = 'caja.egreso.autorizar';

    public const DEPOSITO_REGISTRAR = 'caja.deposito.registrar';

    public const MOVIMIENTO_REVERSAR = 'caja.movimiento.reversar';

    public const REVERSO_AUTORIZAR = 'caja.reverso.autorizar';

    public const TRANSFERENCIA_VER = 'caja.transferencia.ver';

    public const TRANSFERENCIA_ENVIAR = 'caja.transferencia.enviar';

    public const TRANSFERENCIA_RECIBIR = 'caja.transferencia.recibir';

    public const TRANSFERENCIA_RECHAZAR = 'caja.transferencia.rechazar';

    public const ARQUEO_VER = 'caja.arqueo.ver';

    public const ARQUEO_REGISTRAR = 'caja.arqueo.registrar';

    public const ARQUEO_SUPERVISAR = 'caja.arqueo.supervisar';

    public const CORTE_VER = 'caja.corte.ver';

    public const CORTE_REGISTRAR = 'caja.corte.registrar';

    public const DIFERENCIA_VER = 'caja.diferencia.ver';

    public const DIFERENCIA_REGISTRAR = 'caja.diferencia.registrar';

    public const DIFERENCIA_JUSTIFICAR = 'caja.diferencia.justificar';

    public const DIFERENCIA_AUTORIZAR = 'caja.diferencia.autorizar';

    public const COMPROBANTE_VER = 'caja.comprobante.ver';

    public const COMPROBANTE_REIMPRIMIR = 'caja.comprobante.reimprimir';

    /** Marca de rol que mueve efectivo (cajero, gestor, gestor volante, coordinadora). Sin él no se opera efectivo ni se necesita caja. */
    public const EFECTIVO_OPERAR = 'caja.efectivo.operar';

    public const ASIGNACION_VER = 'caja.asignacion.ver';

    public const ASIGNACION_GESTIONAR = 'caja.asignacion.gestionar';

    public const ENTREGA_REGISTRAR = 'caja.entrega.registrar';

    public const ENTREGA_RECIBIR = 'caja.entrega.recibir';

    public const ENTREGA_RECHAZAR = 'caja.entrega.rechazar';

    public const ENTREGA_VER = 'caja.entrega.ver';

    public const ENTREGA_EXPORTAR = 'caja.entrega.exportar';

    public const RESGUARDO_VER = 'caja.resguardo.ver';

    public const RESGUARDO_DESTINAR = 'caja.resguardo.destinar';

    public const BOVEDA_VER = 'caja.boveda.ver';

    public const BOVEDA_CREAR = 'caja.boveda.crear';

    public const BOVEDA_EDITAR = 'caja.boveda.editar';

    public const BOVEDA_ARQUEAR = 'caja.boveda.arquear';

    public const BOVEDA_TRASPASAR = 'caja.boveda.traspasar';

    public const BOVEDA_DEPOSITAR = 'caja.boveda.depositar';

    public const BOVEDA_EXPORTAR = 'caja.boveda.exportar';

    public const REGLAS_CONTABLES_INSTALAR = 'caja.reglas_contables.instalar';

    public static function definiciones(): array
    {
        return [
            self::CAJA_VER => ['descripcion' => 'Consultar cajas'],
            self::CAJA_CREAR => ['descripcion' => 'Crear cajas', 'sensible' => true],
            self::CAJA_EDITAR => ['descripcion' => 'Editar configuración de cajas (límites, políticas, cuenta contable)', 'sensible' => true],
            self::CAJA_CAMBIAR_ESTADO => ['descripcion' => 'Activar, suspender o inactivar cajas', 'sensible' => true],
            self::CAJA_DISPOSITIVOS => ['descripcion' => 'Autorizar dispositivos para operar una caja', 'sensible' => true],
            self::DENOMINACION_VER => ['descripcion' => 'Consultar catálogo de denominaciones'],
            self::DENOMINACION_GESTIONAR => ['descripcion' => 'Instalar o modificar denominaciones'],
            self::SESION_ABRIR => ['descripcion' => 'Abrir sesión de caja', 'sensible' => true],
            self::SESION_VER => ['descripcion' => 'Consultar sesiones de caja propias'],
            self::SESION_VER_OTRAS => ['descripcion' => 'Consultar sesiones de caja de otros usuarios'],
            self::SESION_OPERAR_OTRAS => ['descripcion' => 'Registrar movimientos en sesiones de otro usuario', 'sensible' => true],
            self::SESION_AUTORIZAR_APERTURA => ['descripcion' => 'Autorizar apertura con diferencia en el fondo inicial', 'sensible' => true, 'por_monto' => true],
            self::SESION_INICIAR_CORTE => ['descripcion' => 'Iniciar o cancelar el corte de una sesión'],
            self::SESION_CERRAR => ['descripcion' => 'Cerrar sesión de caja', 'sensible' => true],
            self::SESION_AUTORIZAR_CIERRE => ['descripcion' => 'Autorizar cierre con diferencia mayor a la tolerancia', 'sensible' => true, 'por_monto' => true],
            self::SESION_CANCELAR => ['descripcion' => 'Cancelar sesión de caja sin movimientos', 'sensible' => true],
            self::HISTORIAL_VER => ['descripcion' => 'Consultar historial de sesiones de una caja'],
            self::MOVIMIENTO_VER => ['descripcion' => 'Consultar movimientos de caja'],
            self::INGRESO_REGISTRAR => ['descripcion' => 'Registrar otros ingresos en caja', 'sensible' => true, 'por_monto' => true],
            self::EGRESO_REGISTRAR => ['descripcion' => 'Registrar egresos y retiros autorizados', 'sensible' => true, 'por_monto' => true],
            self::EGRESO_AUTORIZAR => ['descripcion' => 'Autorizar egresos y retiros de caja', 'sensible' => true, 'por_monto' => true],
            self::DEPOSITO_REGISTRAR => ['descripcion' => 'Registrar depósitos bancarios desde caja', 'sensible' => true, 'por_monto' => true],
            self::MOVIMIENTO_REVERSAR => ['descripcion' => 'Solicitar reverso de un movimiento de caja', 'sensible' => true, 'por_monto' => true],
            self::REVERSO_AUTORIZAR => ['descripcion' => 'Autorizar reversos de movimientos de caja', 'sensible' => true, 'por_monto' => true],
            self::TRANSFERENCIA_VER => ['descripcion' => 'Consultar transferencias entre cajas'],
            self::TRANSFERENCIA_ENVIAR => ['descripcion' => 'Enviar efectivo a otra caja', 'sensible' => true, 'por_monto' => true],
            self::TRANSFERENCIA_RECIBIR => ['descripcion' => 'Recibir transferencias de efectivo', 'sensible' => true],
            self::TRANSFERENCIA_RECHAZAR => ['descripcion' => 'Rechazar transferencias de efectivo', 'sensible' => true],
            self::ARQUEO_VER => ['descripcion' => 'Consultar arqueos'],
            self::ARQUEO_REGISTRAR => ['descripcion' => 'Registrar arqueos parciales'],
            self::ARQUEO_SUPERVISAR => ['descripcion' => 'Supervisar arqueos de otros cajeros'],
            self::CORTE_VER => ['descripcion' => 'Consultar cortes de caja'],
            self::CORTE_REGISTRAR => ['descripcion' => 'Registrar cortes parciales'],
            self::DIFERENCIA_VER => ['descripcion' => 'Consultar diferencias de caja'],
            self::DIFERENCIA_REGISTRAR => ['descripcion' => 'Registrar diferencias a partir de un arqueo', 'sensible' => true],
            self::DIFERENCIA_JUSTIFICAR => ['descripcion' => 'Justificar o aclarar diferencias de caja'],
            self::DIFERENCIA_AUTORIZAR => ['descripcion' => 'Autorizar y contabilizar diferencias de caja', 'sensible' => true, 'por_monto' => true],
            self::COMPROBANTE_VER => ['descripcion' => 'Consultar comprobantes de caja'],
            self::COMPROBANTE_REIMPRIMIR => ['descripcion' => 'Reimprimir comprobantes de caja (queda en bitácora)', 'sensible' => true],
            self::EFECTIVO_OPERAR => ['descripcion' => 'Operar efectivo con caja propia (roles de cajero, gestor, gestor volante, coordinadora)', 'sensible' => true],
            self::ASIGNACION_VER => ['descripcion' => 'Consultar encargados y suplentes de cajas'],
            self::ASIGNACION_GESTIONAR => ['descripcion' => 'Asignar o retirar encargado/suplente de una caja (solo con la caja cerrada)', 'sensible' => true],
            self::ENTREGA_REGISTRAR => ['descripcion' => 'Registrar la entrega del efectivo de cierre a una coordinadora', 'sensible' => true, 'por_monto' => true],
            self::ENTREGA_RECIBIR => ['descripcion' => 'Recibir (con conteo propio) entregas de efectivo de cajeros y gestores', 'sensible' => true, 'por_monto' => true],
            self::ENTREGA_RECHAZAR => ['descripcion' => 'Rechazar una entrega de efectivo con motivo', 'sensible' => true],
            self::ENTREGA_VER => ['descripcion' => 'Consultar entregas de efectivo'],
            self::ENTREGA_EXPORTAR => ['descripcion' => 'Exportar entregas de efectivo'],
            self::RESGUARDO_VER => ['descripcion' => 'Consultar efectivo en resguardo'],
            self::RESGUARDO_DESTINAR => ['descripcion' => 'Depositar o trasladar el efectivo resguardado de una entrega', 'sensible' => true, 'por_monto' => true],
            self::BOVEDA_VER => ['descripcion' => 'Consultar bóvedas y su saldo'],
            self::BOVEDA_CREAR => ['descripcion' => 'Crear bóvedas', 'sensible' => true],
            self::BOVEDA_EDITAR => ['descripcion' => 'Editar bóvedas (límite de resguardo, cuenta contable, ciclo diario)', 'sensible' => true],
            self::BOVEDA_ARQUEAR => ['descripcion' => 'Arquear bóvedas (encargado + testigo)', 'sensible' => true],
            self::BOVEDA_TRASPASAR => ['descripcion' => 'Traspasar efectivo de bóveda a cajas (fondeo de jornada)', 'sensible' => true, 'por_monto' => true],
            self::BOVEDA_DEPOSITAR => ['descripcion' => 'Depositar efectivo de bóveda en bancos', 'sensible' => true, 'por_monto' => true],
            self::BOVEDA_EXPORTAR => ['descripcion' => 'Exportar bóvedas y sus movimientos'],
            self::REGLAS_CONTABLES_INSTALAR => ['descripcion' => 'Instalar las reglas contables (plantilla) de los movimientos propios de Caja', 'sensible' => true],
        ];
    }
}
