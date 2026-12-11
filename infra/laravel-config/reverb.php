<?php

/*
|--------------------------------------------------------------------------
| CoreLana — config/reverb.php DE REFERENCIA (no instalado)
|--------------------------------------------------------------------------
| Requiere: composer require laravel/reverb  (php artisan install:broadcasting).
| Uso previsto: avance de reportes/exportaciones, alertas de geocerca al gerente, tablero de
| caja en vivo. NUNCA para confirmar operaciones financieras (la confirmación es la respuesta
| HTTP de la operación idempotente; el WebSocket solo notifica).
|
| Escalamiento horizontal: varios nodos Reverb con REVERB_SCALING_ENABLED=true comparten
| mensajes por pub/sub de Redis (usar la instancia redis-cache: pub/sub no persiste nada).
| HAProxy enruta /app y /apps a los nodos Reverb (infra/haproxy/haproxy.cfg). Conexiones por
| nodo: subir ulimit -n (LimitNOFILE en systemd) y usar ext-uv/ev si > ~1000 conexiones.
|
| Canales privados SIEMPRE con empresa: private-empresa.{uuid}.reportes.{usuario_uuid}
| y autorización en routes/channels.php validando contexto de empresa + permiso.
*/

return [

    'default' => env('REVERB_SERVER', 'reverb'),

    'servers' => [

        'reverb' => [
            'host' => env('REVERB_SERVER_HOST', '0.0.0.0'),
            'port' => env('REVERB_SERVER_PORT', 8080),
            'path' => env('REVERB_SERVER_PATH', ''),
            'hostname' => env('REVERB_HOST'),
            'options' => [
                'tls' => [],          // TLS termina en HAProxy
            ],
            'max_request_size' => env('REVERB_MAX_REQUEST_SIZE', 10_000),
            'scaling' => [
                'enabled' => env('REVERB_SCALING_ENABLED', false),
                'channel' => env('REVERB_SCALING_CHANNEL', 'corelana_reverb'),
                'server' => [
                    'url' => env('REDIS_URL'),
                    'host' => env('REDIS_HOST', '127.0.0.1'),
                    'port' => env('REDIS_PORT', '6379'),
                    'username' => env('REDIS_USERNAME'),
                    'password' => env('REDIS_PASSWORD'),
                    'database' => env('REDIS_DB', '0'),
                    'timeout' => env('REDIS_TIMEOUT', 60),
                ],
            ],
            'pulse_ingest_interval' => env('REVERB_PULSE_INGEST_INTERVAL', 15),
            'telescope_ingest_interval' => env('REVERB_TELESCOPE_INGEST_INTERVAL', 15),
        ],

    ],

    'apps' => [

        'provider' => 'config',

        'apps' => [
            [
                'key' => env('REVERB_APP_KEY'),
                'secret' => env('REVERB_APP_SECRET'),
                'app_id' => env('REVERB_APP_ID'),
                'options' => [
                    'host' => env('REVERB_HOST'),
                    'port' => env('REVERB_PORT', 443),
                    'scheme' => env('REVERB_SCHEME', 'https'),
                    'useTLS' => env('REVERB_SCHEME', 'https') === 'https',
                ],
                // Restringir orígenes en producción (dominio del panel).
                'allowed_origins' => array_filter(explode(',', (string) env('REVERB_ORIGENES', '*'))),
                'ping_interval' => env('REVERB_APP_PING_INTERVAL', 60),
                'activity_timeout' => env('REVERB_APP_ACTIVITY_TIMEOUT', 30),
                'max_connections' => env('REVERB_APP_MAX_CONNECTIONS'),
                'max_message_size' => env('REVERB_APP_MAX_MESSAGE_SIZE', 10_000),
            ],
        ],

    ],

];
