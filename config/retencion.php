<?php

/*
|--------------------------------------------------------------------------
| Retención de datos operativos (App\Nucleo\Retencion) — docs/retencion-datos.md
|--------------------------------------------------------------------------
| Políticas GLOBALES por tabla para que las tablas operativas no se saturen. Solo tablas
| desechables (notificaciones, colas, tokens, caché...). El ejecutor RECHAZA cualquier tabla
| con el trigger corelana_prohibir_modificacion() o que coincida con 'tablas_prohibidas':
| los registros financieros e inmutables nunca se borran fila por fila.
|
| Cada política:
|   tabla        tabla física
|   columna      columna de fecha que se compara contra el límite
|   tipo_columna 'timestamp' (timestamp/timestamptz) | 'epoch' (entero, segundos Unix)
|   dias         antigüedad mínima (0 = ya vencido respecto de ahora, p. ej. expiraciones)
|   condicion    SQL adicional opcional (constante, sin datos del usuario)
|   activa       false para desactivarla sin borrarla
*/

return [

    'lote' => (int) env('CORELANA_RETENCION_LOTE', 5000),

    // Pausa entre lotes para no saturar E/S ni réplicas (ms).
    'pausa_ms' => (int) env('CORELANA_RETENCION_PAUSA_MS', 200),

    // Límites por lote: transacciones cortas que nunca bloquean la operación en línea.
    'statement_timeout_ms' => 15000,
    'lock_timeout_ms' => 2000,

    // Tope de lotes por política y ejecución (lo restante se depura en la siguiente corrida).
    'max_lotes' => (int) env('CORELANA_RETENCION_MAX_LOTES', 400),

    // Defensa adicional al chequeo del trigger de inmutabilidad (patrones LIKE de PostgreSQL).
    'tablas_prohibidas' => [
        'movimientos_%', 'partidas_%', 'polizas', 'recibos', 'pagos', 'aplicaciones_pago', 'detalles_pago',
        'creditos', 'cuotas', 'devengos', 'saldos_credito', 'operaciones_offline', 'bitacoras_auditoria%',
        'registros_retencion', 'cortes_%', 'snapshots_%', 'desembolsos', 'arqueos_caja', 'sesiones_caja',
    ],

    'politicas' => [
        'notificaciones_leidas' => [
            'tabla' => 'notificaciones', 'columna' => 'created_at', 'tipo_columna' => 'timestamp', 'dias' => 60,
            'condicion' => 'leida_en IS NOT NULL',
            'descripcion' => 'Notificaciones leídas con más de 60 días (sus envíos se eliminan en cascada).',
        ],
        'notificaciones_no_leidas' => [
            'tabla' => 'notificaciones', 'columna' => 'created_at', 'tipo_columna' => 'timestamp', 'dias' => 90,
            'condicion' => 'leida_en IS NULL',
            'descripcion' => 'Notificaciones no leídas con más de 90 días.',
        ],
        'envios_notificacion' => [
            'tabla' => 'envios_notificacion', 'columna' => 'created_at', 'tipo_columna' => 'timestamp', 'dias' => 60,
            'condicion' => "estado IN ('enviado','fallido','descartado')",
            'descripcion' => 'Envíos terminados (nunca pendientes) con más de 60 días.',
        ],
        'eventos_outbox_publicados' => [
            'tabla' => 'eventos_outbox', 'columna' => 'publicado_en', 'tipo_columna' => 'timestamp', 'dias' => 30,
            'condicion' => 'publicado_en IS NOT NULL',
            'descripcion' => 'Eventos del outbox ya publicados hace más de 30 días (los pendientes nunca).',
        ],
        'eventos_procesados' => [
            'tabla' => 'eventos_procesados', 'columna' => 'procesado_en', 'tipo_columna' => 'timestamp', 'dias' => 45,
            'descripcion' => 'Marcas de idempotencia de consumidores: 45 días (más que el outbox, ningún evento vivo pierde su marca).',
        ],
        'claves_idempotencia' => [
            'tabla' => 'claves_idempotencia', 'columna' => 'expira_en', 'tipo_columna' => 'timestamp', 'dias' => 0,
            'descripcion' => 'Claves Idempotency-Key vencidas (expira_en < ahora; sustituye al retirado corelana:idempotencia:purgar).',
        ],
        'failed_jobs' => [
            'tabla' => 'failed_jobs', 'columna' => 'failed_at', 'tipo_columna' => 'timestamp', 'dias' => 30,
            'descripcion' => 'Trabajos fallidos con más de 30 días.',
        ],
        'job_batches' => [
            'tabla' => 'job_batches', 'columna' => 'created_at', 'tipo_columna' => 'epoch', 'dias' => 30,
            'condicion' => '(finished_at IS NOT NULL OR cancelled_at IS NOT NULL)',
            'descripcion' => 'Lotes de trabajos terminados o cancelados con más de 30 días.',
        ],
        'sessions' => [
            'tabla' => 'sessions', 'columna' => 'last_activity', 'tipo_columna' => 'epoch', 'dias' => 2,
            'descripcion' => 'Sesiones web sin actividad en 2 días (la vigencia es de horas).',
        ],
        'personal_access_tokens' => [
            'tabla' => 'personal_access_tokens', 'columna' => 'expires_at', 'tipo_columna' => 'timestamp', 'dias' => 30,
            'condicion' => 'expires_at IS NOT NULL',
            'descripcion' => 'Tokens de API vencidos hace más de 30 días (los revocados ya se eliminan al revocar).',
        ],
        'cache' => [
            'tabla' => 'cache', 'columna' => 'expiration', 'tipo_columna' => 'epoch', 'dias' => 0,
            'descripcion' => 'Entradas vencidas del almacén de caché database.',
        ],
        'cache_locks' => [
            'tabla' => 'cache_locks', 'columna' => 'expiration', 'tipo_columna' => 'epoch', 'dias' => 0,
            'descripcion' => 'Candados de caché vencidos.',
        ],
    ],

    /*
    | Archivo de la bitácora de auditoría (sin borrar filas): las particiones mensuales con más de
    | 'meses_en_linea' se exportan a NDJSON comprimido + manifiesto SHA-256, se verifican y solo
    | entonces se separan (DETACH) y eliminan (DROP). La conservación legal (5–10 años) la cubre
    | el archivo, no la tabla en línea.
    */
    'auditoria' => [
        'meses_en_linea' => (int) env('CORELANA_AUDITORIA_MESES_EN_LINEA', 24),
        'disco' => env('CORELANA_ARCHIVO_DISCO', 'local'),
        'ruta' => 'plataforma/archivo/auditoria',
        'lote_exportacion' => 5000,
    ],
];
