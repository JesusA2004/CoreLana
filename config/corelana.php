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

    'idempotencia' => [
        'horas_vigencia' => (int) env('CORELANA_IDEMPOTENCIA_HORAS', 72),
    ],

    'outbox' => [
        'tamano_lote' => (int) env('CORELANA_OUTBOX_LOTE', 200),
    ],

    'auditoria' => [
        // Meses hacia adelante para crear particiones de bitacoras_auditoria.
        'meses_particiones_futuras' => 3,
    ],
];
