<?php

/*
| Configuración del dominio Originación (ver docs/originacion.md).
*/
return [
    // Conexión para métricas (réplica de solo lectura).
    'conexion_metricas' => env('ORIGINACION_CONEXION_METRICAS', 'reportes'),

    'numero_contrato' => [
        // Letra por frecuencia del Motor (se combina sobre LetraFrecuenciaContrato::MAPA).
        'letras_frecuencia' => [],
        // Letra fija por producto (clave del producto => letra A-Z); Productos no tiene campo propio.
        'letra_por_producto' => [],
    ],
];
