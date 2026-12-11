<?php

/*
|--------------------------------------------------------------------------
| CoreLana — canales de log JSON DE REFERENCIA (agregar a config/logging.php 'channels')
|--------------------------------------------------------------------------
| Producción: LOG_CHANNEL=json_stderr (contenedor/journald -> Loki/Vector/Fluent Bit).
| Sin cambios de código también funciona: LOG_CHANNEL=stderr y
| LOG_STDERR_FORMATTER=Monolog\Formatter\JsonFormatter (el canal stderr estándar lo soporta).
|
| Correlación: el middleware App\Nucleo\Observabilidad\Correlacion agrega a Context
| 'id_correlacion' e 'instancia'; Laravel anexa los datos de Context a cada registro de log
| (campo "extra") y los serializa con los jobs, así que el mismo id aparece en web, colas y
| eventos outbox (columna eventos_outbox.id_correlacion). nginx registra el mismo id desde la
| cabecera de respuesta X-Correlation-Id (infra/nginx/corelana.conf, log_format corelana_json).
|
| Nunca registrar secretos ni PII completa (regla 7 de CLAUDE.md): usar procesador de
| enmascarado si se agregan campos de contexto con datos personales.
*/

use Monolog\Formatter\JsonFormatter;
use Monolog\Handler\StreamHandler;
use Monolog\Processor\PsrLogMessageProcessor;

return [

    'json_stderr' => [
        'driver' => 'monolog',
        'level' => env('LOG_LEVEL', 'info'),
        'handler' => StreamHandler::class,
        'handler_with' => [
            'stream' => 'php://stderr',
        ],
        'formatter' => JsonFormatter::class,
        'formatter_with' => [
            'batchMode' => JsonFormatter::BATCH_MODE_NEWLINES,
            'appendNewline' => true,
            'includeStacktraces' => true,
        ],
        'processors' => [
            PsrLogMessageProcessor::class,
        ],
    ],

    // Archivo JSON diario (VPS sin agente de logs en stdout)
    'json_diario' => [
        'driver' => 'daily',
        'path' => storage_path('logs/corelana.json.log'),
        'level' => env('LOG_LEVEL', 'info'),
        'days' => 14,
        'formatter' => JsonFormatter::class,
    ],

];
