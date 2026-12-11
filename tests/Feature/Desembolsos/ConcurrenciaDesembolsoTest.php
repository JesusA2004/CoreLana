<?php

use App\Dominios\Desembolsos\Modelos\Desembolso;
use App\Dominios\Desembolsos\Modelos\SolicitudDesembolso;
use App\Dominios\Desembolsos\Servicios\ServicioDesembolsos;
use App\Dominios\Desembolsos\Servicios\ServicioSolicitudesDesembolso;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Soporte/apoyo.php';

/*
 * Dos procesos PostgreSQL reales ejecutan la MISMA solicitud con Idempotency-Keys distintas. La ejecución
 * toma SELECT ... FOR UPDATE sobre la solicitud (y luego los créditos por id), así que se serializan:
 * exactamente un desembolso y una activación; el segundo ve la solicitud ejecutada y devuelve el mismo
 * desembolso. Sin el lock ambos activarían el crédito o violarían UNIQUE(solicitud_desembolso_id).
 */

/** @return array{0: resource, 1: resource} */
function desLanzarHijo(string $modo, int $empresaId, int $usuarioId, string $solicitud, int $espera): array
{
    $entorno = getenv();
    $entorno['DB_DATABASE'] = (string) config('database.connections.'.config('database.default').'.database');
    $entorno['APP_ENV'] = 'testing';
    $comando = [PHP_BINARY, __DIR__.'/Soporte/hijo_concurrencia.php', $modo, (string) $empresaId, (string) $usuarioId, $solicitud, (string) $espera];
    $proceso = proc_open($comando, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', storage_path('logs/desembolsos_concurrencia_hijo.log'), 'a']], $tuberias, base_path(), $entorno);
    if (! is_resource($proceso)) {
        throw new RuntimeException('No fue posible lanzar el proceso hijo.');
    }
    fclose($tuberias[0]);

    return [$proceso, $tuberias[1]];
}

function desLeer($stdout): string
{
    $l = fgets($stdout);

    return $l === false ? 'EOF' : trim($l);
}

/** @param  array<string, mixed>  $c */
function desSolicitudCheque(array $c): SolicitudDesembolso
{
    $s = solicitudDesembolso($c);
    app(ServicioSolicitudesDesembolso::class)->actualizarEntrega($s, ['metodo' => 'cheque', 'cuenta_bancaria' => cuentaBancariaDesembolsos()->uuid], $c['usuario']);

    return app(ServicioSolicitudesDesembolso::class)->autorizar($s->fresh(), $c['autorizador_usuario']);
}

it('serializa ejecuciones concurrentes de dos procesos: exactamente un desembolso y una activación', function () {
    if (! function_exists('proc_open')) {
        $this->markTestSkipped('proc_open no está disponible.');
    }
    $base = config('database.default');
    config(['database.connections.desembolsos_concurrencia' => config("database.connections.{$base}")]);
    DB::setDefaultConnection('desembolsos_concurrencia');

    $c = prepararDesembolsos($this);
    $empresaId = $c['empresa']->id;
    try {
        // 1) Un hijo ejecuta y retiene la transacción 1.5 s; el padre (otra clave) espera y recibe el mismo desembolso.
        $s = desSolicitudCheque($c);
        [$hijo, $stdout] = desLanzarHijo('retener', $empresaId, $c['cajero']->id, $s->uuid, 1500);
        expect(desLeer($stdout))->toBe('BLOQUEADO');
        $inicio = hrtime(true);
        $r = app(ServicioDesembolsos::class)->ejecutarDocumento($s, $c['cajero'], claveIdempotencia(), 'CHQ-PADRE', '2026-01-15');
        $espero = intdiv(hrtime(true) - $inicio, 1_000_000);
        $lineaHijo = desLeer($stdout);
        fclose($stdout);
        proc_close($hijo);
        expect($lineaHijo)->toBe('OK '.$r->desembolsoUuid)->and($espero)->toBeGreaterThanOrEqual(800)
            ->and(Desembolso::query()->where('solicitud_desembolso_id', $s->id)->count())->toBe(1)
            ->and(Desembolso::query()->where('solicitud_desembolso_id', $s->id)->value('referencia_bancaria'))->toBe('CHQ-CONC');

        // 2) Carrera: dos hijos ejecutan otra solicitud en el mismo instante.
        $s2 = desSolicitudCheque($c);
        $instante = (int) floor(microtime(true) * 1000) + 2500;
        $hijos = [desLanzarHijo('carrera', $empresaId, $c['cajero']->id, $s2->uuid, $instante), desLanzarHijo('carrera', $empresaId, $c['cajero']->id, $s2->uuid, $instante)];
        $resultados = [];
        foreach ($hijos as [$p, $out]) {
            $resultados[] = desLeer($out);
            fclose($out);
            proc_close($p);
        }
        expect($resultados[0])->toStartWith('OK ')->and($resultados[1])->toBe($resultados[0])
            ->and(Desembolso::query()->where('solicitud_desembolso_id', $s2->id)->count())->toBe(1)
            ->and(DB::table('movimientos_credito')->where('credito_id', $s2->credito_id)->where('tipo', 'desembolso')->count())->toBe(1)
            ->and(DB::table('polizas')->where('evento_tipo', 'desembolso.ejecutado')->count())->toBe(2);
    } finally {
        desLimpiarEmpresa($empresaId);
        DB::setDefaultConnection($base);
    }
});

/** Limpieza de los datos confirmados de la empresa (best effort; migrate:fresh también los elimina). */
function desLimpiarEmpresa(int $empresaId): void
{
    try {
        DB::transaction(function () use ($empresaId) {
            $tablas = DB::table('information_schema.columns as c')
                ->join('information_schema.tables as t', fn ($j) => $j->on('t.table_name', '=', 'c.table_name')->on('t.table_schema', '=', 'c.table_schema'))
                ->where('c.table_schema', 'public')->where('c.column_name', 'empresa_id')->where('t.table_type', 'BASE TABLE')
                ->pluck('c.table_name')->all();
            foreach ($tablas as $tabla) {
                DB::statement("ALTER TABLE \"{$tabla}\" DISABLE TRIGGER USER");
            }
            $checks = DB::select("SELECT conrelid::regclass::text AS tabla, conname, pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE contype = 'c' AND conrelid::regclass::text IN ('creditos', 'productos_crediticios')");
            foreach ($checks as $ck) {
                DB::statement("ALTER TABLE \"{$ck->tabla}\" DROP CONSTRAINT \"{$ck->conname}\"");
            }
            DB::table('creditos')->where('empresa_id', $empresaId)->update(['version_condiciones_vigente_id' => null, 'calendario_vigente_id' => null]);
            DB::table('productos_crediticios')->where('empresa_id', $empresaId)->update(['version_vigente_id' => null]);
            $pendientes = [...$tablas, 'empresas'];
            for ($pasada = 0; $pasada < 20 && $pendientes !== []; $pasada++) {
                foreach ($pendientes as $i => $tabla) {
                    try {
                        DB::transaction(fn () => $tabla === 'empresas' ? DB::table('empresas')->where('id', $empresaId)->delete() : DB::table($tabla)->where('empresa_id', $empresaId)->delete());
                        unset($pendientes[$i]);
                    } catch (Throwable) {
                    }
                }
            }
            foreach ($checks as $ck) {
                DB::statement("ALTER TABLE \"{$ck->tabla}\" ADD CONSTRAINT \"{$ck->conname}\" {$ck->def}");
            }
            foreach ($tablas as $tabla) {
                DB::statement("ALTER TABLE \"{$tabla}\" ENABLE TRIGGER USER");
            }
        });
    } catch (Throwable) {
    }
}
