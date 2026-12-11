<?php

return [

    /*
    | Identificador de instancia (servidor/contenedor) para logs y health checks.
    */
    'instancia' => env('CORELANA_INSTANCIA', gethostname() ?: 'desconocida'),

    /*
    | Row Level Security como defensa adicional. Desactivado hasta completar la
    | evaluación con PgBouncer (ver docs/adr/0003-aislamiento-multiempresa.md).
    */
    'rls_habilitado' => (bool) env('CORELANA_RLS', false),

    /*
    | Proxies de confianza (solo las subredes del balanceador). Ej.: "10.0.0.0/8,172.16.0.0/12".
    */
    'proxies_confianza' => array_values(array_filter(explode(',', (string) env('TRUSTED_PROXIES', '')))),

    'idempotencia' => [
        'horas_vigencia' => (int) env('CORELANA_IDEMPOTENCIA_HORAS', 72),
    ],

    'outbox' => [
        'tamano_lote' => (int) env('CORELANA_OUTBOX_LOTE', 200),
    ],

    'auditoria' => [
        // Meses hacia adelante para crear particiones de bitacoras_auditoria.
        'meses_particiones_futuras' => 3,
        // Consulta de bitácora: rango máximo de fechas (fuerza la poda de particiones).
        'rango_maximo_dias' => (int) env('CORELANA_AUDITORIA_RANGO_MAXIMO_DIAS', 93),
    ],
];
