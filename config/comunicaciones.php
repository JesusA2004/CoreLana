<?php

/*
|--------------------------------------------------------------------------
| Comunicaciones (push, enlaces profundos) — ver docs/comunicaciones.md
|--------------------------------------------------------------------------
| La cuenta de servicio de Firebase se configura POR EMPRESA (cifrada, PUT
| /api/v1/comunicaciones/configuracion/fcm). Esta configuración global es el respaldo de la
| plataforma cuando una empresa no tiene la suya: solo se usa con FCM_HABILITADO=true. El JSON de la
| cuenta de servicio vive FUERA del repositorio (ruta absoluta en el servidor); nunca se versiona.
| En pruebas el canal push nunca sale a Google: Http::fake / simulador.
*/

return [
    'fcm' => [
        'habilitado' => (bool) env('FCM_HABILITADO', false),
        'project_id' => env('FCM_PROJECT_ID'),
        'credenciales_ruta' => env('FCM_CREDENCIALES_RUTA'),
        // Canal Android de alta importancia que declara la app (defaultChannel en app.json).
        'canal_android' => env('FCM_CANAL_ANDROID', 'avisos'),
        'timeout_segundos' => (int) env('FCM_TIMEOUT', 10),
        // El access token OAuth2 se guarda (cifrado) a lo más este tiempo.
        'minutos_cache_token' => 50,
    ],

    // Reintentos del canal push (por envío): 3 intentos con espera exponencial.
    'push' => [
        'max_intentos' => 3,
        'esperas_segundos' => [15, 60, 240],
    ],

    // Esquema de enlace profundo de cada app (ResolutorDestinoApp). Solo ids: la app vuelve a autorizar.
    'apps' => [
        'gestor' => env('APP_GESTOR_ESQUEMA', 'corelana-gestor'),
        'cliente' => env('APP_CLIENTE_ESQUEMA', 'corelana-cliente'),
        'ejecutivo' => env('APP_EJECUTIVO_ESQUEMA', 'corelana-ejecutivo'),
        'supervisor' => env('APP_SUPERVISOR_ESQUEMA', 'corelana-supervisor'),
    ],
];
