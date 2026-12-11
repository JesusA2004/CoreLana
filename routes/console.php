<?php

use App\Nucleo\Outbox\RelevoOutbox;
use Illuminate\Support\Carbon;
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
    $inicio = Carbon::now()->startOfMonth();

    for ($i = 0; $i <= $meses; $i++) {
        $desde = $inicio->copy()->addMonths($i);
        $hasta = $desde->copy()->addMonth();
        $nombre = 'bitacoras_auditoria_'.$desde->format('Y_m');

        $existe = DB::selectOne('SELECT to_regclass(?) AS t', [$nombre])->t !== null;
        if ($existe) {
            continue;
        }

        // Nota: si la partición DEFAULT ya contiene filas del rango, PostgreSQL rechaza
        // la creación; en ese caso se debe mover esas filas (ver docs/runbooks/auditoria.md).
        DB::statement(sprintf(
            "CREATE TABLE %s PARTITION OF bitacoras_auditoria FOR VALUES FROM ('%s') TO ('%s')",
            $nombre,
            $desde->toDateString(),
            $hasta->toDateString(),
        ));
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
Schedule::command('corelana:idempotencia:purgar')->hourly()->withoutOverlapping()->onOneServer();

// Rutas y campo: particiones mensuales de puntos_rastreo + retención (minimización de datos).
Schedule::command('corelana:rutas:particiones --depurar')->daily()->onOneServer();

// Personas: altas/cambios/bajas de colaboradores desde People.
Schedule::command('corelana:people:sincronizar --todas')->hourly()->withoutOverlapping()->onOneServer();

// Riesgos: alertas tempranas de cartera y garantías cruzadas.
Schedule::command('corelana:riesgos:alertas --todas')->dailyAt('05:00')->withoutOverlapping()->onOneServer();

// Gastos: borradores de gastos recurrentes (idempotente por plantilla y periodo).
Schedule::command('corelana:gastos:generar-recurrentes')->dailyAt('05:00')->withoutOverlapping()->onOneServer();

// Comunicaciones: recordatorios programados (idempotentes por ocurrencia) y reintento de envíos diferidos.
Schedule::command('corelana:recordatorios:ejecutar')->everyMinute()->withoutOverlapping()->onOneServer();
Schedule::command('corelana:notificaciones:despachar-pendientes')->everyTenMinutes()->withoutOverlapping()->onOneServer();
