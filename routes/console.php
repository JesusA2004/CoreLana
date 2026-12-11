<?php

use App\Nucleo\Auditoria\ParticionesAuditoria;
use App\Nucleo\Outbox\RelevoOutbox;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

/*
|--------------------------------------------------------------------------
| Comandos del núcleo
|--------------------------------------------------------------------------
| Los comandos de cada dominio viven en app/Dominios/<Dominio>/Consola y se
| registran automáticamente (bootstrap/app.php). Las tareas programadas usan
| onOneServer() para coordinarse entre varios servidores (requiere caché compartida).
*/

Artisan::command('corelana:outbox:publicar {--lote=} {--continuo}', function (RelevoOutbox $relevo) {
    $lote = (int) ($this->option('lote') ?: config('corelana.outbox.tamano_lote'));

    do {
        $publicados = $relevo->publicarLote($lote);
        if ($publicados > 0) {
            $this->info("Eventos publicados: {$publicados}");
        }
        if ($this->option('continuo') && $publicados === 0) {
            usleep(500_000);
        }
    } while ($this->option('continuo'));
})->purpose('Publica eventos pendientes del outbox transaccional hacia la cola');

Artisan::command('corelana:auditoria:particiones {--meses=}', function () {
    $meses = (int) ($this->option('meses') ?: config('corelana.auditoria.meses_particiones_futuras'));

    // ParticionesAuditoria maneja también las filas que hayan caído en la partición DEFAULT.
    foreach (app(ParticionesAuditoria::class)->crear($meses) as $nombre) {
        $this->info("Partición creada: {$nombre}");
    }
})->purpose('Crea particiones mensuales futuras de la bitácora de auditoría');

Artisan::command('corelana:idempotencia:purgar', function () {
    $total = 0;
    do {
        $borradas = DB::delete('DELETE FROM claves_idempotencia WHERE id IN (SELECT id FROM claves_idempotencia WHERE expira_en < now() LIMIT 5000)');
        $total += $borradas;
    } while ($borradas > 0);
    $this->info("Claves de idempotencia expiradas eliminadas: {$total}");
})->purpose('Elimina claves de idempotencia vencidas por lotes');

Schedule::command('corelana:outbox:publicar')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('corelana:auditoria:particiones')->daily()->onOneServer();
// La purga de claves de idempotencia la hace la política de retención (corelana:retencion:ejecutar).

// Rutas y campo: particiones mensuales de puntos_rastreo + retención (minimización de datos).
Schedule::command('corelana:rutas:particiones --depurar')->daily()->onOneServer();

// Personas: altas/cambios/bajas de colaboradores desde People.
Schedule::command('corelana:people:sincronizar --todas')->hourly()->withoutOverlapping()->onOneServer();

// Riesgos: alertas tempranas de cartera y garantías cruzadas.
Schedule::command('corelana:riesgos:alertas --todas')->dailyAt('05:00')->withoutOverlapping()->onOneServer();

// Gastos: borradores de gastos recurrentes (idempotente por plantilla y periodo).
Schedule::command('corelana:gastos:generar-recurrentes')->dailyAt('05:00')->withoutOverlapping()->onOneServer();

// Sincronización: reintento de operaciones offline recibidas que quedaron sin aplicar.
Schedule::command('corelana:sincronizacion:reprocesar')->everyFiveMinutes()->withoutOverlapping()->onOneServer();

// Cortes y reportes: despacho con límite de concurrencia, expiración de archivos, particiones de
// snapshots y cierre diario de cortes (lo registrado después del cierre va al siguiente corte).
Schedule::command('corelana:reportes:despachar')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('corelana:reportes:limpiar-expirados')->hourly()->onOneServer();
Schedule::command('corelana:reportes:particiones --meses=3')->monthlyOn(1, '01:00')->onOneServer();
Schedule::command('corelana:cortes:cerrar --tipo=cartera,cobranza')->dailyAt('01:30')->withoutOverlapping()->onOneServer();

// Créditos: devengo diario de intereses/moratorios y traspaso a cartera vencida (antes del cierre de
// cortes), y verificación de que los saldos cuadren con sus movimientos.
Schedule::command('corelana:creditos:devengar')->dailyAt('00:05')->withoutOverlapping()->onOneServer();
Schedule::command('corelana:creditos:verificar-integridad')->dailyAt('04:30')->withoutOverlapping()->onOneServer();

// Créditos: aplicación automática de saldo a favor al vencimiento (según política de cartera).
Schedule::command('corelana:creditos:aplicar-saldo-a-favor')->dailyAt('00:45')->withoutOverlapping()->onOneServer();

// Cobranza: evaluación de promesas, recordatorios al cliente, alertas de mora, resumen a supervisores
// y vencimiento de tareas asignadas a volantes.
Schedule::command('corelana:cobranza:evaluar-promesas --todas')->dailyAt('00:45')->withoutOverlapping()->onOneServer();
Schedule::command('corelana:cobranza:recordatorios-promesas --todas')->dailyAt('08:00')->withoutOverlapping()->onOneServer();
Schedule::command('corelana:cobranza:alertas-mora --todas')->dailyAt('06:00')->withoutOverlapping()->onOneServer();
Schedule::command('corelana:cobranza:resumen-supervisores --todas')->dailyAt('18:00')->withoutOverlapping()->onOneServer();
Schedule::command('corelana:cobranza:vencer-tareas --todas')->hourly()->withoutOverlapping()->onOneServer();

// Comunicaciones: recordatorios programados (idempotentes por ocurrencia) y reintento de envíos diferidos.
Schedule::command('corelana:recordatorios:ejecutar')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('corelana:notificaciones:despachar-pendientes')->everyTenMinutes()->withoutOverlapping()->onOneServer();

// Retención de datos (docs/retencion-datos.md): depuración por lotes de tablas operativas y archivo
// mensual de particiones antiguas de auditoría (exporta + verifica + DETACH/DROP; nunca borra filas).
// Horario de bajo tráfico en la zona de operación.
Schedule::command('corelana:retencion:ejecutar --ejecutar')->dailyAt('03:30')->timezone('America/Mexico_City')->withoutOverlapping(180)->onOneServer();
Schedule::command('corelana:auditoria:archivar --ejecutar')->monthlyOn(3, '04:00')->timezone('America/Mexico_City')->withoutOverlapping(360)->onOneServer();
