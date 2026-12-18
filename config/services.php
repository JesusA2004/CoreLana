<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    /*
    | People (RR. HH.): API de integración servidor-a-servidor (contrato people-integracion/1).
    | Token Bearer ppl_int_... emitido en People con `integraciones:clientes emitir`.
    | Habilidades requeridas: colaboradores:leer, catalogos:leer, colaboradores:identificacion.
    */
    'people' => [
        'base_url' => env('PEOPLE_API_URL', 'https://people.mr-lana.com/api/integracion/v1'),
        'token' => env('PEOPLE_API_TOKEN'),
        'timeout' => (int) env('PEOPLE_API_TIMEOUT', 15),
        'reintentos' => (int) env('PEOPLE_API_REINTENTOS', 3),
        'por_pagina' => (int) env('PEOPLE_API_POR_PAGINA', 200),
        // Tope de espera (s) al respetar Retry-After de un 429 de People.
        'espera_maxima_429' => (int) env('PEOPLE_API_ESPERA_MAXIMA_429', 60),
        'webhook_secreto' => env('PEOPLE_WEBHOOK_SECRETO'),
        'webhook_tolerancia_segundos' => (int) env('PEOPLE_WEBHOOK_TOLERANCIA', 300),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
