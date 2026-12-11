<?php

use App\Dominios\Creditos\Enums\EstrategiaExcedente;
use App\Dominios\Creditos\Modelos\SaldoCredito;
use App\Dominios\Creditos\Servicios\VerificadorIntegridad;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Soporte/apoyo.php';

/*
 * Dos procesos PostgreSQL reales aplican pagos al MISMO crédito. aplicarPago() toma
 * SELECT ... FOR UPDATE sobre la fila del crédito, así que se serializan: la cuota 1 (888.49) se
 * paga una sola vez y el segundo pago queda como saldo a favor (estrategia por defecto). Sin el
 * lock ambos verían la cuota con saldo y el segundo violaría saldo ≥ 0 o duplicaría la aplicación.
 */

/** @return array{0: resource, 1: resource} */
function credLanzarHijo(string $modo, int $empresaId, string $credito, string $monto, string $fecha, int $espera): array
{
    $entorno = getenv();
    $entorno['DB_DATABASE'] = (string) config('database.connections.'.config('database.default').'.database');
    $entorno['APP_ENV'] = 'testing';
    $comando = [PHP_BINARY, __DIR__.'/Soporte/hijo_concurrencia.php', $modo, (string) $empresaId, $credito, $monto, $fecha, (string) $espera];
    $proceso = proc_open($comando, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', storage_path('logs/creditos_concurrencia_hijo.log'), 'a']], $tuberias, base_path(), $entorno);
    if (! is_resource($proceso)) {
        throw new RuntimeException('No fue posible lanzar el proceso hijo.');
    }
    fclose($tuberias[0]);

    return [$proceso, $tuberias[1]];
}

function credLeer($stdout): string
{
    $l = fgets($stdout);

    return $l === false ? 'EOF' : trim($l);
}

it('serializa pagos concurrentes de dos procesos sobre el mismo crédito', function () {
    if (! function_exists('proc_open')) {
        $this->markTestSkipped('proc_open no está disponible.');
    }
    $base = config('database.default');
    config(['database.connections.creditos_concurrencia' => config("database.connections.{$base}")]);
    DB::setDefaultConnection('creditos_concurrencia');

    $c = prepararCreditos($this);
    $empresaId = $c['empresa']->id;
    try {
        $credito = creditoActivo($c);

        // 1) Un hijo retiene el lock 1.5 s; el pago del padre espera y se aplica después.
        [$hijo, $stdout] = credLanzarHijo('retener', $empresaId, $credito->uuid, '888.49', '2026-02-15', 1500);
        expect(credLeer($stdout))->toBe('BLOQUEADO');
        $inicio = hrtime(true);
        $r = pagar($credito, '888.49', '2026-02-15', estrategia: EstrategiaExcedente::SaldoAFavor);
        $espero = intdiv(hrtime(true) - $inicio, 1_000_000);
        expect(credLeer($stdout))->toStartWith('OK ');
        fclose($stdout);
        proc_close($hijo);
        expect($espero)->toBeGreaterThanOrEqual(800)->and($r->saldoAFavor)->toBe('888.49');

        // 2) Carrera: dos hijos pagan la cuota 2 en el mismo instante.
        $instante = (int) floor(microtime(true) * 1000) + 2000;
        $hijos = [credLanzarHijo('carrera', $empresaId, $credito->uuid, '888.49', '2026-03-15', $instante), credLanzarHijo('carrera', $empresaId, $credito->uuid, '888.49', '2026-03-15', $instante)];
        $resultados = [];
        foreach ($hijos as [$p, $out]) {
            $resultados[] = credLeer($out);
            fclose($out);
            proc_close($p);
        }
        expect($resultados[0])->toStartWith('OK ')->and($resultados[1])->toStartWith('OK ');

        $s = SaldoCredito::query()->where('credito_id', $credito->id)->firstOrFail();
        // cuotas 1 y 2 pagadas una vez; 2 × 888.49 a saldo a favor.
        expect((string) $s->total_pagado)->toBe('1776.98')->and((string) $s->saldo_a_favor)->toBe('1776.98')->and($s->cuotas_pagadas)->toBe(2);
        expect(app(VerificadorIntegridad::class)->verificar())->toBe([]);
    } finally {
        credLimpiarEmpresa($empresaId);
        DB::setDefaultConnection($base);
    }
});

/** Limpieza de datos confirmados (best effort; migrate:fresh también los elimina). */
function credLimpiarEmpresa(int $empresaId): void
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
            // FKs circulares (crédito ↔ calendario, producto ↔ versión): se suspenden los CHECK que exigen
            // el apuntador y se restauran con su definición original (ALTER es transaccional).
            $checks = DB::select("SELECT conrelid::regclass::text AS tabla, conname, pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE contype = 'c' AND conrelid::regclass::text IN ('creditos', 'productos_crediticios')");
            foreach ($checks as $ck) {
                DB::statement("ALTER TABLE \"{$ck->tabla}\" DROP CONSTRAINT \"{$ck->conname}\"");
            }
            DB::table('creditos')->where('empresa_id', $empresaId)->update(['version_condiciones_vigente_id' => null, 'calendario_vigente_id' => null]);
            DB::table('productos_crediticios')->where('empresa_id', $empresaId)->update(['version_vigente_id' => null]);
            $pendientes = [...$tablas, 'empresas'];
            for ($pasada = 0; $pasada < 15 && $pendientes !== []; $pasada++) {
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
