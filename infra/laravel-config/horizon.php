<?php

/*
|--------------------------------------------------------------------------
| CoreLana — config/horizon.php DE REFERENCIA (no instalado)
|--------------------------------------------------------------------------
| Requiere: composer require laravel/horizon  (pcntl/posix: SOLO Linux; en Windows local se
| sigue usando QUEUE_CONNECTION=database y `php artisan queue:work`).
| Al instalar, copiar este archivo a config/horizon.php y agregar en config/queue.php:
|
|   'redis' => [ 'driver' => 'redis', 'connection' => 'colas', 'queue' => 'default',
|                'retry_after' => 150, 'block_for' => 5, 'after_commit' => true ],
|   // Jobs largos: retry_after DEBE superar el timeout más largo de la conexión; si no,
|   // el job se re-entrega a otro worker mientras el primero sigue corriendo (duplicado).
|   'redis-largos' => [ 'driver' => 'redis', 'connection' => 'colas', 'queue' => 'reportes',
|                       'retry_after' => 1900, 'block_for' => 5, 'after_commit' => true ],
|
| y en config/database.php una conexión redis 'colas' (REDIS_COLAS_HOST, base 0) separada de
| 'default'/'cache' (instancia redis-cache). Ver infra/redis/*.conf y docs/redis.md.
|
| Reglas por cola (resumen en docs/arquitectura-distribuida.md):
|   financiero      pagos/aplicaciones/contabilidad derivada: prioridad máxima, concurrencia
|                   acotada (los locks de fila serializan por crédito: más procesos = más espera
|                   en lockForUpdate, no más rendimiento), sin autoescalado agresivo.
|   eventos         entrega de outbox (PublicarEventoOutbox, tries=10 en el job).
|   integraciones   buró, People, proveedores de pago (latencia externa, backoff largo).
|   conciliaciones  conciliación bancaria/pagos (lotes medianos).
|   notificaciones  push/correo/recordatorios.
|   documentos      PDF Browsershot (Chromium ~150–400 MB por proceso => pocos procesos).
|   geolocalizacion puntos GPS, alertas de geocerca.
|   analitica       snapshots/agregados no críticos.
|   reportes        Excel/PDF masivos: dedicado, réplica "reportes", timeout largo, memoria alta.
|   mantenimiento   purgas, particiones, limpieza.
*/

use Illuminate\Support\Str;

$prefijo = env('HORIZON_PREFIX', Str::slug((string) env('APP_NAME', 'corelana'), '_').'_horizon:');

return [

    'name' => env('HORIZON_NAME', 'CoreLana'),

    'domain' => env('HORIZON_DOMAIN'),
    'path' => env('HORIZON_PATH', 'horizon'),

    // Conexión redis de COLAS (instancia redis-colas, noeviction + AOF).
    'use' => 'colas',

    'prefix' => $prefijo,

    // Panel protegido: Gate viewHorizon -> permiso plataforma.horizon.ver (solo superadministrador).
    'middleware' => ['web', 'auth'],

    /*
    | Umbrales de espera (segundos) que disparan el evento LongWaitDetected.
    | Conectar a notificación (Horizon::routeMailNotificationsTo / Slack) y a Prometheus.
    */
    'waits' => [
        'redis:financiero' => 10,
        'redis:eventos' => 60,
        'redis:integraciones' => 120,
        'redis:conciliaciones' => 300,
        'redis:notificaciones' => 120,
        'redis:documentos' => 300,
        'redis:geolocalizacion' => 60,
        'redis:default' => 120,
        'redis-largos:reportes' => 1800,
        'redis-largos:analitica' => 900,
        'redis-largos:mantenimiento' => 1800,
    ],

    // Retención (minutos)
    'trim' => [
        'recent' => 60,
        'pending' => 60,
        'completed' => 60,
        'recent_failed' => 10080,
        'failed' => 20160,
        'monitored' => 10080,
    ],

    'silenced' => [
        // App\Nucleo\Outbox\PublicarEventoOutbox::class,  // muy frecuente; evaluar
    ],

    'silenced_tags' => [],

    'metrics' => [
        'trim_snapshots' => [
            'job' => 24,
            'queue' => 24,
        ],
    ],

    // Al terminar (deploy), Horizon espera a que los procesos acaben su job actual.
    'fast_termination' => false,

    // Memoria del proceso maestro (MB)
    'memory_limit' => 128,

    /*
    |--------------------------------------------------------------------------
    | Supervisores
    |--------------------------------------------------------------------------
    | timeout < retry_after de la conexión (150 en "redis", 1900 en "redis-largos").
    | stopwaitsecs de supervisor/systemd >= timeout más largo del nodo.
    | tries/backoff aquí son valores por defecto; los jobs pueden declarar $tries/$backoff.
    | Jobs financieros: tries bajos y fallos visibles (no reintentar a ciegas operaciones que no
    | sean idempotentes; todas las financieras lo son vía Idempotencia/ProcesadorIdempotente).
    */
    'defaults' => [

        'financiero' => [
            'connection' => 'redis',
            'queue' => ['financiero'],
            'balance' => false,           // procesos fijos
            'maxProcesses' => 4,
            'minProcesses' => 4,
            'tries' => 3,
            'backoff' => [5, 30, 120],
            'timeout' => 120,
            'memory' => 256,
            'maxTime' => 3600,
            'maxJobs' => 5000,
            'nice' => 0,
        ],

        'eventos' => [
            'connection' => 'redis',
            'queue' => ['eventos'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'size',
            'minProcesses' => 2,
            'maxProcesses' => 8,
            'balanceMaxShift' => 2,
            'balanceCooldown' => 3,
            'tries' => 10,
            'backoff' => [5, 15, 60, 300, 900],
            'timeout' => 60,
            'memory' => 256,
            'maxTime' => 3600,
            'nice' => 0,
        ],

        'operacion' => [
            'connection' => 'redis',
            // Orden = prioridad dentro del supervisor.
            'queue' => ['integraciones', 'conciliaciones', 'notificaciones', 'geolocalizacion', 'default'],
            'balance' => 'auto',
            'autoScalingStrategy' => 'time',
            'minProcesses' => 2,
            'maxProcesses' => 12,
            'balanceMaxShift' => 2,
            'balanceCooldown' => 5,
            'tries' => 5,
            'backoff' => [10, 60, 300, 900],
            'timeout' => 120,
            'memory' => 256,
            'maxTime' => 3600,
            'nice' => 5,
        ],

        'documentos' => [
            'connection' => 'redis',
            'queue' => ['documentos'],
            'balance' => 'simple',
            'minProcesses' => 1,
            'maxProcesses' => 3,          // cada PDF lanza un Chromium
            'tries' => 3,
            'backoff' => [30, 120, 600],
            'timeout' => 120,
            'memory' => 512,
            'maxJobs' => 200,             // reciclar por posibles fugas de Chromium/memoria
            'maxTime' => 3600,
            'nice' => 10,
        ],

        'reportes' => [
            'connection' => 'redis-largos',
            'queue' => ['reportes'],
            'balance' => false,
            'maxProcesses' => 2,          // protege la réplica; subir solo con evidencia
            'minProcesses' => 1,
            'tries' => 1,                 // un reporte fallido se re-solicita (estado visible), no se repite a ciegas
            'timeout' => 1800,
            'memory' => 1024,
            'maxJobs' => 20,
            'maxTime' => 7200,
            'nice' => 10,
        ],

        'segundo-plano' => [
            'connection' => 'redis-largos',   // timeout 900 > retry_after 150 de "redis"
            'queue' => ['analitica', 'mantenimiento'],
            'balance' => 'simple',
            'minProcesses' => 1,
            'maxProcesses' => 2,
            'tries' => 3,
            'backoff' => [60, 300, 900],
            'timeout' => 900,
            'memory' => 512,
            'maxTime' => 3600,
            'nice' => 15,
        ],
    ],

    'environments' => [
        'production' => [
            'financiero' => [],
            'eventos' => ['maxProcesses' => 12],
            'operacion' => ['maxProcesses' => 16],
            'documentos' => [],
            'reportes' => [],
            'segundo-plano' => [],
        ],

        'staging' => [
            'financiero' => ['maxProcesses' => 2, 'minProcesses' => 2],
            'eventos' => ['maxProcesses' => 4],
            'operacion' => ['maxProcesses' => 4],
            'documentos' => ['maxProcesses' => 1],
            'reportes' => ['maxProcesses' => 1],
            'segundo-plano' => ['maxProcesses' => 1],
        ],

        'local' => [
            'financiero' => ['maxProcesses' => 1, 'minProcesses' => 1],
            'eventos' => ['maxProcesses' => 2],
            'operacion' => ['maxProcesses' => 2],
            'documentos' => ['maxProcesses' => 1],
            'reportes' => ['maxProcesses' => 1],
            'segundo-plano' => ['maxProcesses' => 1],
        ],
    ],

    /*
    | Alertas (Prometheus, infra/observabilidad/prometheus/reglas/alertas.yml):
    |   financiero  backlog > 50 durante 2 min                     -> crítica
    |   eventos     backlog > 1000 durante 10 min / outbox > 300 s -> advertencia / crítica
    |   reportes    backlog > 20 durante 10 min                     -> advertencia (runbook cola-reportes-saturada)
    |   cualquier   jobs fallidos/hora > 0 en financiero            -> crítica
    |   horizon     estado != running                               -> crítica
    */
];
