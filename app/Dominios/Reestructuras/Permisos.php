<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras;

use App\Nucleo\Seguridad\CatalogoPermisos;

/**
 * Catálogo de permisos del dominio Reestructuras. Ámbito: sucursal del crédito principal.
 * Solicitar y autorizar son por tipo (reestructuras.<tipo>.solicitar|autorizar); autorizar es
 * por monto y la segregación (nadie autoriza lo propio) y la autorización dual se validan siempre.
 */
final class Permisos implements CatalogoPermisos
{
    public const SOLICITUD_VER = 'reestructuras.solicitud.ver';

    public const SOLICITUD_SIMULAR = 'reestructuras.solicitud.simular';

    public const SOLICITUD_ENVIAR = 'reestructuras.solicitud.enviar_autorizacion';

    public const SOLICITUD_RECHAZAR = 'reestructuras.solicitud.rechazar';

    public const SOLICITUD_APLICAR = 'reestructuras.solicitud.aplicar';

    public const SOLICITUD_CANCELAR = 'reestructuras.solicitud.cancelar';

    public const SOLICITUD_EXPORTAR = 'reestructuras.solicitud.exportar';

    public const CONVENIO_PDF = 'reestructuras.convenio.generar';

    public const SIMULACION_PDF = 'reestructuras.simulacion.imprimir';

    public const RELACION_VER = 'reestructuras.relacion.ver';

    public const LIQUIDACION_COTIZAR = 'reestructuras.liquidacion.cotizar';

    public const REGISTRO_VER = 'reestructuras.registro.ver';

    public const RECUPERACION_VER = 'reestructuras.recuperacion.ver';

    public const POLITICA_VER = 'reestructuras.politica.ver';

    public const POLITICA_CONFIGURAR = 'reestructuras.politica.configurar';

    public const TIPOS = ['reestructura', 'renovacion', 'refinanciamiento', 'unificacion', 'condonacion', 'castigo'];

    public static function definiciones(): array
    {
        $d = [
            self::SOLICITUD_VER => ['descripcion' => 'Consultar solicitudes de reestructura, simulaciones e historial'],
            self::SOLICITUD_SIMULAR => ['descripcion' => 'Simular una reestructura (comparativo antes/después y evaluación)'],
            self::SOLICITUD_ENVIAR => ['descripcion' => 'Enviar una solicitud simulada a autorización'],
            self::SOLICITUD_RECHAZAR => ['descripcion' => 'Rechazar una solicitud en autorización', 'sensible' => true],
            self::SOLICITUD_APLICAR => ['descripcion' => 'Aplicar una reestructura autorizada (mueve saldos)', 'sensible' => true],
            self::SOLICITUD_CANCELAR => ['descripcion' => 'Cancelar una solicitud no aplicada'],
            self::SOLICITUD_EXPORTAR => ['descripcion' => 'Exportar solicitudes y registros de reestructura'],
            self::CONVENIO_PDF => ['descripcion' => 'Generar el convenio de reestructura/renovación en PDF', 'sensible' => true],
            self::SIMULACION_PDF => ['descripcion' => 'Imprimir la simulación comparativa para el cliente'],
            self::RELACION_VER => ['descripcion' => 'Consultar relaciones e historial (árbol) entre créditos'],
            self::LIQUIDACION_COTIZAR => ['descripcion' => 'Cotizar la liquidación de créditos a renovar/unificar'],
            self::REGISTRO_VER => ['descripcion' => 'Consultar el registro regulatorio de créditos reestructurados'],
            self::RECUPERACION_VER => ['descripcion' => 'Consultar la recuperación de cartera castigada'],
            self::POLITICA_VER => ['descripcion' => 'Consultar la política de reestructuras de la empresa'],
            self::POLITICA_CONFIGURAR => ['descripcion' => 'Configurar la política de reestructuras (límites, capitalización, cláusulas)', 'sensible' => true],
        ];
        foreach (self::TIPOS as $tipo) {
            $d["reestructuras.{$tipo}.solicitar"] = ['descripcion' => "Capturar solicitudes de {$tipo}"];
            $d["reestructuras.{$tipo}.autorizar"] = [
                'descripcion' => "Autorizar solicitudes de {$tipo} (límite por monto; nunca las propias)",
                'sensible' => true,
                'por_monto' => true,
                // La autorización dual la decide politicas_reestructura (límites por monto) y la política
                // del producto (reestructura_requiere_comite), no la bandera genérica del catálogo.
            ];
        }

        return $d;
    }
}
