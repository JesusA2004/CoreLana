<?php

declare(strict_types=1);

namespace App\Dominios\Revisiones;

use App\Nucleo\Seguridad\CatalogoPermisos;

/**
 * Catálogo de permisos de la bandeja de revisiones (mesa de control). La resolución de un caso exige
 * ADEMÁS el permiso del dominio dueño (lo verifica el adaptador de la fuente, p. ej. pagos.pago.aplicar_revision).
 */
final class Permisos implements CatalogoPermisos
{
    public const BANDEJA_VER_PROPIA = 'revisiones.bandeja.ver_propia';

    public const BANDEJA_VER_SUCURSAL = 'revisiones.bandeja.ver_sucursal';

    public const BANDEJA_VER_TODAS = 'revisiones.bandeja.ver_todas';

    public const CASO_ASIGNAR = 'revisiones.caso.asignar';

    public const CASO_TOMAR = 'revisiones.caso.tomar';

    public const CASO_RESOLVER = 'revisiones.caso.resolver';

    public const CASO_DESCARTAR = 'revisiones.caso.descartar';

    public const METRICAS_VER = 'revisiones.metricas.ver';

    public const BANDEJA_EXPORTAR = 'revisiones.bandeja.exportar';

    public const SLA_VER = 'revisiones.sla.ver';

    public const SLA_EDITAR = 'revisiones.sla.editar';

    public const INDICE_CONCILIAR = 'revisiones.indice.conciliar';

    public const ESCALAMIENTO_RECIBIR = 'revisiones.escalamiento.recibir';

    public static function definiciones(): array
    {
        return [
            self::BANDEJA_VER_PROPIA => ['descripcion' => 'Ver los casos de revisión asignados a mí'],
            self::BANDEJA_VER_SUCURSAL => ['descripcion' => 'Ver los casos de revisión de las sucursales de mi ámbito'],
            self::BANDEJA_VER_TODAS => ['descripcion' => 'Ver todos los casos de revisión de la empresa (incluye los sin sucursal)'],
            self::CASO_ASIGNAR => ['descripcion' => 'Asignar o reasignar casos de revisión a otra persona'],
            self::CASO_TOMAR => ['descripcion' => 'Tomar un caso de revisión abierto'],
            self::CASO_RESOLVER => ['descripcion' => 'Resolver casos de revisión (delegando en el dominio dueño, que aplica sus propios límites por monto)', 'sensible' => true],
            self::CASO_DESCARTAR => ['descripcion' => 'Descartar un caso de revisión con motivo (no modifica el origen)', 'sensible' => true],
            self::METRICAS_VER => ['descripcion' => 'Ver métricas de la bandeja (abiertos, antigüedad, tiempos de resolución)'],
            self::BANDEJA_EXPORTAR => ['descripcion' => 'Exportar la bandeja de revisiones (CSV)'],
            self::SLA_VER => ['descripcion' => 'Consultar las políticas de SLA por tipo de caso'],
            self::SLA_EDITAR => ['descripcion' => 'Configurar el SLA y escalamiento por tipo de caso', 'sensible' => true],
            self::INDICE_CONCILIAR => ['descripcion' => 'Reconstruir el índice de casos desde los dominios dueños'],
            self::ESCALAMIENTO_RECIBIR => ['descripcion' => 'Recibir escalamientos de casos vencidos (gerencia)'],
        ];
    }
}
