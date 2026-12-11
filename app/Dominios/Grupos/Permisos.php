<?php

declare(strict_types=1);

namespace App\Dominios\Grupos;

use App\Nucleo\Seguridad\CatalogoPermisos;

/**
 * Catálogo de permisos del dominio Grupos (sincronizado por Seguridad). Toda acción de la API verifica su
 * permiso con Autorizador en el ámbito del grupo (empresa → sucursal → nodo).
 */
final class Permisos implements CatalogoPermisos
{
    public const GRUPO_VER = 'grupos.grupo.ver';

    public const GRUPO_FORMAR = 'grupos.grupo.formar';

    public const GRUPO_EDITAR = 'grupos.grupo.editar';

    public const GRUPO_CAMBIAR_ESTADO = 'grupos.grupo.cambiar_estado';

    public const GRUPO_VALIDAR = 'grupos.grupo.validar_elegibilidad';

    public const INTEGRANTE_VER = 'grupos.integrante.ver';

    public const INTEGRANTE_AGREGAR = 'grupos.integrante.agregar';

    public const INTEGRANTE_QUITAR = 'grupos.integrante.quitar';

    public const INTEGRANTE_CAMBIAR_CARGO = 'grupos.integrante.cambiar_cargo';

    public const CICLO_VER = 'grupos.ciclo.ver';

    public const CICLO_INICIAR = 'grupos.ciclo.iniciar';

    public const CICLO_CERRAR = 'grupos.ciclo.cerrar';

    public const POLITICA_VER = 'grupos.politica.ver';

    public const POLITICA_GESTIONAR = 'grupos.politica.gestionar';

    public static function definiciones(): array
    {
        return [
            self::GRUPO_VER => ['descripcion' => 'Consultar grupos solidarios, su reunión y conteos'],
            self::GRUPO_FORMAR => ['descripcion' => 'Formar (registrar) grupos solidarios'],
            self::GRUPO_EDITAR => ['descripcion' => 'Editar datos de reunión, promotor y coordinador del grupo'],
            self::GRUPO_CAMBIAR_ESTADO => ['descripcion' => 'Activar, suspender o disolver grupos', 'sensible' => true],
            self::GRUPO_VALIDAR => ['descripcion' => 'Validar la elegibilidad del grupo para un crédito'],
            self::INTEGRANTE_VER => ['descripcion' => 'Consultar integrantes del grupo'],
            self::INTEGRANTE_AGREGAR => ['descripcion' => 'Agregar integrantes al grupo'],
            self::INTEGRANTE_QUITAR => ['descripcion' => 'Dar de baja integrantes del grupo', 'sensible' => true],
            self::INTEGRANTE_CAMBIAR_CARGO => ['descripcion' => 'Cambiar el cargo de una integrante (mesa directiva)'],
            self::CICLO_VER => ['descripcion' => 'Consultar el historial de ciclos del grupo'],
            self::CICLO_INICIAR => ['descripcion' => 'Iniciar un ciclo del grupo', 'sensible' => true],
            self::CICLO_CERRAR => ['descripcion' => 'Cerrar o cancelar un ciclo del grupo', 'sensible' => true],
            self::POLITICA_VER => ['descripcion' => 'Consultar políticas de mínimo/máximo de integrantes'],
            self::POLITICA_GESTIONAR => ['descripcion' => 'Configurar políticas de mínimo/máximo de integrantes', 'sensible' => true],
        ];
    }
}
