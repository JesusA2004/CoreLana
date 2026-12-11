<?php

/*
| Generación de documentos PDF (app/Nucleo/Documentos). Ver docs/originacion.md §PDF.
*/
return [
    // Disco donde se guardan los PDF generados (S3-compatible en producción).
    'disco' => env('DOCUMENTOS_DISCO', env('FILESYSTEM_DISK', 'local')),

    // Vigencia de las URL temporales de descarga.
    'minutos_url_temporal' => (int) env('DOCUMENTOS_MINUTOS_URL', 10),

    // Cola de generación por lotes (job GenerarDocumentoPdf).
    'cola' => env('DOCUMENTOS_COLA', 'documentos'),

    'browsershot' => [
        // Rutas opcionales; si están vacías Browsershot usa `node` del PATH y el Chrome de puppeteer.
        'node' => env('BROWSERSHOT_NODE_BINARY'),
        'npm' => env('BROWSERSHOT_NPM_BINARY'),
        'chrome' => env('BROWSERSHOT_CHROME_PATH'),
        'timeout' => (int) env('BROWSERSHOT_TIMEOUT', 60),
        // En contenedores sin usuario sin privilegios Chrome requiere --no-sandbox.
        'sin_sandbox' => (bool) env('BROWSERSHOT_SIN_SANDBOX', false),
    ],
];
