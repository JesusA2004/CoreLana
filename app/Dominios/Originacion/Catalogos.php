<?php

namespace App\Dominios\Originacion;

/**
 * Listas cerradas del dominio (las mismas que los CHECK de las migraciones 2026_01_08_*).
 */
final class Catalogos
{
    public const ORIGENES_PROSPECTO = ['referido', 'campana', 'visita_campo', 'sucursal', 'web', 'app', 'telefono', 'otro'];

    public const CANALES = ['sucursal', 'campo', 'app', 'web', 'telefono'];

    public const DESTINOS = ['capital_trabajo', 'activo_fijo', 'consumo', 'vivienda', 'educacion', 'salud', 'pago_deudas', 'otro'];

    public const ORIGENES_CREDITO = ['nuevo', 'renovacion', 'reestructura', 'refinanciamiento', 'unificacion'];

    public const TIPOS_GARANTIA = ['prendaria', 'hipotecaria', 'liquida', 'fiduciaria', 'otra'];

    public const TIPOS_AVAL = ['aval', 'obligado_solidario'];

    public const TIPOS_VISITA = ['domicilio', 'negocio'];

    public const RESULTADOS_VISITA = ['positiva', 'negativa', 'no_localizado'];

    public const ORIGENES_UBICACION = ['gps_dispositivo', 'captura_manual'];

    public const TIPOS_EVIDENCIA = ['fotografia', 'documento', 'firma', 'audio', 'otro'];

    public const FUENTES_INGRESO = ['empleo', 'negocio_propio', 'pension', 'remesas', 'mixto', 'otro'];

    public const TIPOS_VIVIENDA = ['propia', 'rentada', 'familiar', 'hipotecada', 'otra'];

    public const RECOMENDACIONES = ['aprobar', 'rechazar', 'contraproponer'];

    public const ROLES_COMITE = ['presidente', 'secretario', 'vocal'];

    public const METODOS_FIRMA = ['autografa', 'electronica'];

    /** Instancia de niveles_autorizacion_producto que obliga a pasar por comité. */
    public const INSTANCIA_COMITE = 'comite';

    public const LEYENDA_PLANTILLA_EJEMPLO = 'Plantilla de ejemplo — requiere revisión legal';
}
