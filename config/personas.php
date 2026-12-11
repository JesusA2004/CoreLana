<?php

return [

    /*
    | Clave HMAC para hashes deterministas de PII (CURP, RFC, identificaciones,
    | contactos). Cambiarla invalida los hashes existentes (requiere re-hash).
    | La sal por empresa/corporativo se deriva de su uuid con esta misma clave.
    */
    'pii' => [
        'clave_hash' => env('PERSONAS_CLAVE_HASH', env('APP_KEY')),
    ],

    'invitaciones' => [
        'horas_vigencia' => (int) env('PERSONAS_INVITACION_HORAS', 72),
        'max_intentos_fallidos' => (int) env('PERSONAS_INVITACION_MAX_INTENTOS', 5),
        // Deep link que abre la app del cliente; recibe token y empresa.
        'url_registro' => env('PERSONAS_URL_REGISTRO', 'corelana://registro'),
    ],

    'documentos' => [
        'disco' => env('PERSONAS_DISCO_DOCUMENTOS', env('FILESYSTEM_DISK', 'local')),
        'max_kb' => (int) env('PERSONAS_DOCUMENTO_MAX_KB', 10240),
        'mimes' => ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'heic'],
        'minutos_url_temporal' => 10,
    ],

    'duplicados' => [
        'umbral_similitud' => 0.55,
    ],
];
