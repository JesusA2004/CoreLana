<?php

use App\Dominios\Creditos\Modelos\SaldoCredito;
use App\Dominios\Creditos\Servicios\VerificadorIntegridad;
use App\Dominios\Pagos\Modelos\AplicacionPago;
use App\Dominios\Pagos\Modelos\Pago;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Soporte/apoyo.php';

/*
 * Dos procesos PostgreSQL reales registran pagos al mismo tiempo:
 *  1) mismo origen offline (reintento simultáneo del dispositivo): un solo pago, el otro lo recibe como repetido;
 *  2) dos cobros distintos del mismo crédito: se serializan con el FOR UPDATE del crédito; la cuota 1
 *     (888.49) se paga una vez y el segundo cobro se adelanta a la cuota 2 (a mano: 2 × 888.49 = 1,776.98).
 */

/** @return array{0: resource, 1: resource} */
function pagLanzarHijo(int $empresaId, string $credito, string $monto, string $origen, int $instante): array
{
    $entorno = getenv();
    $entorno['DB_DATABASE'] = (string) config('database.connections.'.config('database.default').'.database');
    $entorno['APP_ENV'] = 'testing';
    $comando = [PHP_BINARY, __DIR__.'/Soporte/hijo_concurrencia.php', (string) $empresaId, $credito, $monto, $origen, (string) $instante];
    $proceso = proc_open($comando, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', storage_path('logs/pagos_concurrencia_hijo.log'), 'a']], $tuberias, base_path(), $entorno);
    if (! is_resource($proceso)) {
        throw new RuntimeException('No fue posible lanzar el proceso hijo.');
    }
    fclose($tuberias[0]);

    return [$proceso, $tuberias[1]];
}

function pagLeer($stdout): string
{
    $l = fgets($stdout);

    return $l === false ? 'EOF' : trim($l);
}

/** @param list<array{0: resource, 1: resource}> $hijos @return list<string> */
function pagEsperar(array $hijos): array
{
    $r = [];
    foreach ($hijos as [$p, $out]) {
        $r[] = pagLeer($out);
        fclose($out);
        proc_close($p);
    }

    return $r;
}

it('pagos concurrentes de dos procesos: idempotencia por origen y serialización por crédito', function () {
    if (! function_exists('proc_open')) {
        $this->markTestSkipped('proc_open no está disponible.');
    }
    $base = config('database.default');
    config(['database.connections.pagos_concurrencia' => config("database.connections.{$base}")]);
    DB::setDefaultConnection('pagos_concurrencia');

    $c = prepararPagos($this);
    $empresaId = $c['empresa']->id;
    try {
        $credito = creditoActivo($c);

        $origen = (string) Str::uuid7();
        $instante = (int) floor(microtime(true) * 1000) + 2500;
        $r = pagEsperar([pagLanzarHijo($empresaId, $credito->uuid, '888.49', $origen, $instante), pagLanzarHijo($empresaId, $credito->uuid, '888.49', $origen, $instante)]);
        expect($r[0])->toStartWith('OK ')->and($r[1])->toStartWith('OK ');
        [, $uuidA, , $repA] = explode(' ', $r[0]);
        [, $uuidB, , $repB] = explode(' ', $r[1]);
        expect($uuidA)->toBe($uuidB)->and([$repA, $repB])->toEqualCanonicalizing(['0', '1'])
            ->and(Pago::query()->count())->toBe(1);

        $instante = (int) floor(microtime(true) * 1000) + 2500;
        $r = pagEsperar([pagLanzarHijo($empresaId, $credito->uuid, '888.49', (string) Str::uuid7(), $instante), pagLanzarHijo($empresaId, $credito->uuid, '888.49', (string) Str::uuid7(), $instante)]);
        expect($r[0])->toContain(' aplicado ')->and($r[1])->toContain(' aplicado ');

        $s = SaldoCredito::query()->where('credito_id', $credito->id)->firstOrFail();
        expect(Pago::query()->count())->toBe(3)
            ->and((string) $s->total_pagado)->toBe('2665.47') // 3 × 888.49
            ->and($s->cuotas_pagadas)->toBe(3)
            ->and((string) AplicacionPago::query()->sum('monto'))->toBe('2665.47');
        expect(app(VerificadorIntegridad::class)->verificar())->toBe([]);
    } finally {
        pagLimpiarEmpresa($empresaId);
        DB::setDefaultConnection($base);
    }
});

/** Limpieza de datos confirmados (best effort; migrate:fresh también los elimina). */
function pagLimpiarEmpresa(int $empresaId): void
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
