<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos;

use App\Nucleo\Seguridad\CatalogoPermisos;

/**
 * Catálogo de permisos del dominio Riesgos y buró (sincronizado por Seguridad). Toda acción de la API
 * verifica su permiso con Autorizador en el ámbito de la empresa.
 */
final class Permisos implements CatalogoPermisos
{
    public const PROVEEDOR_VER = 'riesgos.proveedor.ver';

    public const PROVEEDOR_CONFIGURAR = 'riesgos.proveedor.configurar';

    public const CONSULTA_SOLICITAR = 'riesgos.consulta.solicitar';

    public const CONSULTA_FORZAR = 'riesgos.consulta.forzar';

    public const CONSULTA_VER = 'riesgos.consulta.ver';

    public const CONSULTA_DESCARGAR_REPORTE = 'riesgos.consulta.descargar_reporte';

    public const POLITICA_VER = 'riesgos.politica.ver';

    public const POLITICA_CREAR = 'riesgos.politica.crear';

    public const POLITICA_EDITAR = 'riesgos.politica.editar';

    public const POLITICA_PUBLICAR = 'riesgos.politica.publicar';

    public const POLITICA_RETIRAR = 'riesgos.politica.retirar';

    public const EVALUACION_EJECUTAR = 'riesgos.evaluacion.ejecutar';

    public const EVALUACION_VER = 'riesgos.evaluacion.ver';

    public const ALERTA_VER = 'riesgos.alerta.ver';

    public const ALERTA_ATENDER = 'riesgos.alerta.atender';

    public const LISTA_VER = 'riesgos.lista.ver';

    public const LISTA_IMPORTAR = 'riesgos.lista.importar';

    public const LISTA_CRIBAR = 'riesgos.lista.cribar';

    public const COINCIDENCIA_VER = 'riesgos.coincidencia.ver';

    public const COINCIDENCIA_REVISAR = 'riesgos.coincidencia.revisar';

    public static function definiciones(): array
    {
        return [
            self::PROVEEDOR_VER => ['descripcion' => 'Ver proveedores de buró y configuraciones (sin credenciales)'],
            self::PROVEEDOR_CONFIGURAR => ['descripcion' => 'Configurar proveedor de buró y sus credenciales', 'sensible' => true],
            self::CONSULTA_SOLICITAR => ['descripcion' => 'Solicitar consulta a buró de crédito', 'sensible' => true],
            self::CONSULTA_FORZAR => ['descripcion' => 'Forzar una nueva consulta a buró dentro de la ventana de reutilización', 'sensible' => true],
            self::CONSULTA_VER => ['descripcion' => 'Ver resultado resumido de consultas a buró'],
            self::CONSULTA_DESCARGAR_REPORTE => ['descripcion' => 'Descargar el reporte completo del buró (auditado)', 'sensible' => true],
            self::POLITICA_VER => ['descripcion' => 'Ver políticas de riesgo'],
            self::POLITICA_CREAR => ['descripcion' => 'Crear políticas de riesgo y nuevas versiones'],
            self::POLITICA_EDITAR => ['descripcion' => 'Editar políticas de riesgo en borrador'],
            self::POLITICA_PUBLICAR => ['descripcion' => 'Publicar una versión de política de riesgo', 'sensible' => true],
            self::POLITICA_RETIRAR => ['descripcion' => 'Retirar una política de riesgo publicada', 'sensible' => true],
            self::EVALUACION_EJECUTAR => ['descripcion' => 'Evaluar el riesgo de una persona con la política vigente'],
            self::EVALUACION_VER => ['descripcion' => 'Ver evaluaciones de riesgo'],
            self::ALERTA_VER => ['descripcion' => 'Ver alertas de riesgo'],
            self::ALERTA_ATENDER => ['descripcion' => 'Atender o descartar alertas de riesgo'],
            self::LISTA_VER => ['descripcion' => 'Ver listas de control PLD'],
            self::LISTA_IMPORTAR => ['descripcion' => 'Importar listas de control PLD (CSV)', 'sensible' => true],
            self::LISTA_CRIBAR => ['descripcion' => 'Cribar una persona contra las listas de control'],
            self::COINCIDENCIA_VER => ['descripcion' => 'Ver coincidencias con listas de control'],
            self::COINCIDENCIA_REVISAR => ['descripcion' => 'Revisar coincidencias (descartar o confirmar y bloquear)', 'sensible' => true],
        ];
    }
}
