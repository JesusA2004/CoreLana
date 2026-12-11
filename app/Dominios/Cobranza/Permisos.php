<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza;

use App\Nucleo\Seguridad\CatalogoPermisos;

/**
 * Catálogo de permisos del dominio Cobranza (gestiones, promesas, convenios, cola de trabajo, tareas del
 * volante, metas y efectividad, alertas). Toda acción tiene permiso, incluidas consultas y exportaciones.
 *
 * "propia" = solo lo del propio gestor (su cola, su efectividad); "equipo" = lo de otros dentro del ámbito
 * organizacional del usuario (sucursal → zona → región → empresa).
 */
final class Permisos implements CatalogoPermisos
{
    public const GESTION_REGISTRAR = 'cobranza.gestion.registrar';

    public const GESTION_VER = 'cobranza.gestion.ver';

    public const PROMESA_REGISTRAR = 'cobranza.promesa.registrar';

    public const PROMESA_CANCELAR = 'cobranza.promesa.cancelar';

    public const PROMESA_VER = 'cobranza.promesa.ver';

    public const CONVENIO_CREAR = 'cobranza.convenio.crear';

    public const CONVENIO_AUTORIZAR = 'cobranza.convenio.autorizar';

    public const CONVENIO_VER = 'cobranza.convenio.ver';

    public const CONVENIO_PDF = 'cobranza.convenio.pdf';

    public const CONVENIO_CANCELAR = 'cobranza.convenio.cancelar';

    public const CONVENIO_ESCALAR = 'cobranza.convenio.escalar';

    public const COLA_VER_PROPIA = 'cobranza.cola.ver_propia';

    public const COLA_VER_EQUIPO = 'cobranza.cola.ver_equipo';

    public const TAREA_ASIGNAR = 'cobranza.tarea.asignar';

    public const TAREA_VER = 'cobranza.tarea.ver';

    public const META_CONFIGURAR = 'cobranza.meta.configurar';

    public const META_VER = 'cobranza.meta.ver';

    public const PERIODO_CERRAR = 'cobranza.periodo.cerrar';

    public const EFECTIVIDAD_VER_PROPIA = 'cobranza.efectividad.ver_propia';

    public const EFECTIVIDAD_VER_EQUIPO = 'cobranza.efectividad.ver_equipo';

    public const EFECTIVIDAD_EXPORTAR = 'cobranza.efectividad.exportar';

    public const RESULTADO_VER = 'cobranza.resultado.ver';

    public const RESULTADO_CONFIGURAR = 'cobranza.resultado.configurar';

    public const ALERTA_VER = 'cobranza.alerta.ver';

    public const ALERTA_RECIBIR = 'cobranza.alerta.recibir';

    public const CONFIGURACION_VER = 'cobranza.configuracion.ver';

    public const CONFIGURACION_EDITAR = 'cobranza.configuracion.editar';

    public static function definiciones(): array
    {
        return [
            self::GESTION_REGISTRAR => ['descripcion' => 'Registrar gestiones de cobranza (visita, llamada, mensaje, oficina)'],
            self::GESTION_VER => ['descripcion' => 'Consultar la bitácora de gestiones de cobranza'],
            self::PROMESA_REGISTRAR => ['descripcion' => 'Registrar promesas de pago'],
            self::PROMESA_CANCELAR => ['descripcion' => 'Cancelar promesas de pago pendientes', 'sensible' => true],
            self::PROMESA_VER => ['descripcion' => 'Consultar promesas de pago'],
            self::CONVENIO_CREAR => ['descripcion' => 'Crear convenios de pago (sin reestructura)'],
            self::CONVENIO_AUTORIZAR => ['descripcion' => 'Autorizar convenios de pago', 'sensible' => true, 'por_monto' => true],
            self::CONVENIO_VER => ['descripcion' => 'Consultar convenios de pago'],
            self::CONVENIO_PDF => ['descripcion' => 'Generar y descargar el PDF del convenio de pago'],
            self::CONVENIO_CANCELAR => ['descripcion' => 'Cancelar convenios de pago', 'sensible' => true],
            self::CONVENIO_ESCALAR => ['descripcion' => 'Escalar un convenio a reestructura formal'],
            self::COLA_VER_PROPIA => ['descripcion' => 'Ver la cola de cobranza propia (cobros de hoy priorizados)'],
            self::COLA_VER_EQUIPO => ['descripcion' => 'Ver la cola de cobranza de los gestores del ámbito'],
            self::TAREA_ASIGNAR => ['descripcion' => 'Asignar o revocar cuentas temporales a un gestor volante', 'sensible' => true],
            self::TAREA_VER => ['descripcion' => 'Consultar las cuentas asignadas temporalmente a volantes'],
            self::META_CONFIGURAR => ['descripcion' => 'Abrir periodos de cobranza y generar sus metas'],
            self::META_VER => ['descripcion' => 'Consultar periodos y metas de cobranza'],
            self::PERIODO_CERRAR => ['descripcion' => 'Cerrar un periodo de cobranza (foto inmutable de efectividad)', 'sensible' => true],
            self::EFECTIVIDAD_VER_PROPIA => ['descripcion' => 'Consultar la efectividad de cobranza propia'],
            self::EFECTIVIDAD_VER_EQUIPO => ['descripcion' => 'Consultar la efectividad de cobranza por gestor, ruta y sucursal'],
            self::EFECTIVIDAD_EXPORTAR => ['descripcion' => 'Exportar la efectividad de cobranza (reporte asíncrono)'],
            self::RESULTADO_VER => ['descripcion' => 'Consultar el catálogo de resultados de gestión'],
            self::RESULTADO_CONFIGURAR => ['descripcion' => 'Configurar el catálogo de resultados de gestión'],
            self::ALERTA_VER => ['descripcion' => 'Consultar alertas de cobranza'],
            self::ALERTA_RECIBIR => ['descripcion' => 'Recibir alertas de cobranza de su ámbito (supervisor/gerente)'],
            self::CONFIGURACION_VER => ['descripcion' => 'Consultar la configuración de cobranza (puntaje, tolerancias)'],
            self::CONFIGURACION_EDITAR => ['descripcion' => 'Editar la configuración de cobranza', 'sensible' => true],
        ];
    }
}
