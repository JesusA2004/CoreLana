<?php

use App\Dominios\Caja\Enums\EstadoSesionCaja;
use App\Dominios\Caja\Enums\TipoMovimientoCaja;
use App\Dominios\Caja\Excepciones\ErrorCaja;
use App\Dominios\Caja\Modelos\CorteCaja;
use App\Dominios\Caja\Modelos\MovimientoCaja;
use App\Dominios\Caja\Modelos\SesionCaja;
use App\Dominios\Caja\Servicios\ServicioCaja;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Caja\Soporte\EscenarioCaja as E;

/*
 * "Pago vs cierre": registrarMovimiento() y cerrar() toman SELECT ... FOR UPDATE sobre la fila de
 * sesiones_caja, así que se serializan. O el pago entra antes y el cierre lo incluye en el
 * esperado, o el cierre gana y el pago se rechaza (sesion_no_abierta). Nunca un pago "perdido"
 * fuera del corte.
 */

it('secuencial: un pago previo entra en el esperado y uno posterior al cierre se rechaza', function () {
    E::empresa();
    E::autorizador();
    $cajero = User::factory()->create();
    $sesion = E::abrir(E::caja(['fondo_fijo' => '500.00']), $cajero, '500.00');

    E::movimiento($sesion, $cajero, TipoMovimientoCaja::IngresoPago, '125.50');
    $corte = E::cerrar($sesion, $cajero, '625.50');

    expect((string) $corte->efectivo_esperado)->toBe('625.50');
    // ADR 0006: el cobro posterior al cierre no se pierde ni se rechaza: entra a continuidad.
    $posterior = E::movimiento($sesion, $cajero, TipoMovimientoCaja::IngresoPago, '1.00');
    expect($posterior->sesion_id)->not->toBe($sesion->id)
        ->and(SesionCaja::query()->findOrFail($posterior->sesion_id)->es_continuidad)->toBeTrue();
    expect(fn () => E::movimiento($sesion, $cajero, TipoMovimientoCaja::IngresoOtro, '1.00', extra: ['cuentaContrapartida' => '4.3.02']))
        ->toThrow(ErrorCaja::class, 'no admite movimientos');
    // fondo + pago + salida por la entrega a la coordinadora (ninguno posterior al cierre).
    expect(MovimientoCaja::query()->where('sesion_id', $sesion->id)->pluck('tipo')->map(fn ($t) => $t->value)->all())
        ->toBe(['fondo_inicial', 'ingreso_pago', 'entrega_salida']);
});

/**
 * Lanza el proceso hijo y devuelve [proceso, stdout].
 *
 * @return array{0: resource, 1: resource}
 */
function cajaLanzarHijo(string $modo, int $empresaId, string $sesionUuid, int $usuarioId, string $monto, int $esperaMs, string $bitacora): array
{
    $entorno = getenv();
    $entorno['DB_DATABASE'] = (string) config('database.connections.'.config('database.default').'.database');
    $entorno['APP_ENV'] = 'testing';

    $comando = [PHP_BINARY, __DIR__.'/Soporte/hijo_concurrencia.php', $modo, (string) $empresaId, $sesionUuid, (string) $usuarioId, $monto, (string) $esperaMs];
    $proceso = proc_open($comando, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['file', $bitacora, 'a']], $tuberias, base_path(), $entorno);
    if (! is_resource($proceso)) {
        throw new RuntimeException('No fue posible lanzar el proceso hijo.');
    }
    fclose($tuberias[0]);

    return [$proceso, $tuberias[1]];
}

function cajaLeerLinea($stdout): string
{
    $linea = fgets($stdout);

    return $linea === false ? 'EOF' : trim($linea);
}

it('real: dos procesos PostgreSQL compiten (pago vs cierre) y el lock de la sesión los serializa', function () {
    if (! function_exists('proc_open')) {
        $this->markTestSkipped('proc_open no está disponible.');
    }

    // Las conexiones de RefreshDatabase están en una transacción que el hijo no vería:
    // se usa una conexión clonada SIN transacción y los datos se confirman de verdad.
    $base = config('database.default');
    config(['database.connections.caja_concurrencia' => config("database.connections.{$base}")]);
    DB::setDefaultConnection('caja_concurrencia');
    $bitacora = storage_path('logs/caja_concurrencia_hijo.log');

    $empresa = E::empresa();
    E::autorizador();
    $cajero = User::factory()->create();
    $caja = E::caja(['fondo_fijo' => '1000.00']);
    [, $coordinadora] = E::boveda();

    try {
        // Escenario 1: el pago toma el lock primero; el cierre espera y lo incluye.
        $sesion = E::abrir($caja, $cajero, '1000.00');
        [$hijo, $stdout] = cajaLanzarHijo('retener', $empresa->id, $sesion->uuid, $cajero->id, '250.00', 1500, $bitacora);
        expect(cajaLeerLinea($stdout))->toBe('BLOQUEADO');

        $inicio = hrtime(true);
        $corte = E::cerrar($sesion, $cajero, '1250.00', null, $coordinadora);
        $esperoMs = intdiv(hrtime(true) - $inicio, 1_000_000);
        $resultadoHijo = cajaLeerLinea($stdout);
        fclose($stdout);
        proc_close($hijo);

        expect($resultadoHijo)->toStartWith('OK ')
            ->and($esperoMs)->toBeGreaterThanOrEqual(800)       // el cierre esperó el lock del pago
            ->and((string) $corte->efectivo_esperado)->toBe('1250.00')
            ->and((string) $corte->diferencia)->toBe('0.00');

        // Escenario 2: el cierre toma el lock primero; el pago espera y NO se pierde: entra a continuidad (ADR 0006).
        $sesion2 = E::abrir($caja, $cajero); // tras la entrega total la caja quedó en 0
        [$hijo, $stdout] = cajaLanzarHijo('intentar', $empresa->id, $sesion2->uuid, $cajero->id, '10.00', 700, $bitacora);

        DB::transaction(function () use ($sesion2, $cajero) {
            E::cerrar($sesion2, $cajero, '0.00');
            usleep(2_200_000); // retiene el lock de la sesión ya cerrada (sin confirmar)
        });

        expect(cajaLeerLinea($stdout))->toBe('INTENTANDO');
        $resultadoHijo = cajaLeerLinea($stdout);
        fclose($stdout);
        proc_close($hijo);

        [$estado, $movimientoUuid, $ms] = array_pad(explode(' ', $resultadoHijo), 3, '0');
        $movimiento = MovimientoCaja::query()->where('uuid', $movimientoUuid)->first();
        expect($estado)->toBe('OK')
            ->and($movimiento)->not->toBeNull()
            ->and(SesionCaja::query()->findOrFail($movimiento->sesion_id)->es_continuidad)->toBeTrue()
            ->and((int) $ms)->toBeGreaterThanOrEqual(500) // el pago esperó a que el cierre confirmara
            ->and($sesion2->fresh()->estado)->toBe(EstadoSesionCaja::Cerrada)
            ->and((string) app(ServicioCaja::class)->saldoEfectivo($sesion2))->toBe('0.00')
            ->and(MovimientoCaja::query()->where('sesion_id', $sesion2->id)->where('monto', '10.00')->exists())->toBeFalse();
    } finally {
        cajaLimpiarEmpresa($empresa->id, [$cajero->id, $coordinadora->id]);
        DB::setDefaultConnection($base);
    }
});

/**
 * Limpieza de los datos confirmados (best effort: migrate:fresh de la siguiente corrida también
 * los elimina). Desactiva los triggers de usuario (inmutabilidad) solo dentro de la transacción.
 *
 * @param  list<int>  $usuarios
 */
function cajaLimpiarEmpresa(int $empresaId, array $usuarios): void
{
    try {
        DB::transaction(function () use ($empresaId, $usuarios) {
            /** @var list<string> $tablas */
            $tablas = DB::table('information_schema.columns as c')
                ->join('information_schema.tables as t', fn ($j) => $j->on('t.table_name', '=', 'c.table_name')->on('t.table_schema', '=', 'c.table_schema'))
                ->where('c.table_schema', 'public')->where('c.column_name', 'empresa_id')->where('t.table_type', 'BASE TABLE')
                ->pluck('c.table_name')->all();
            foreach ($tablas as $tabla) {
                DB::statement("ALTER TABLE \"{$tabla}\" DISABLE TRIGGER USER"); // ALTER es transaccional
            }
            if (in_array('cajas', $tablas, true)) {
                DB::table('cajas')->where('empresa_id', $empresaId)->update(['sesion_vigente_id' => null, 'ultimo_evento_ciclo' => null, 'ultimo_numero_ciclo' => 0]); // FK circular caja ↔ sesión
            }
            // Borrado por pasadas: las FKs (triggers de sistema) siguen activas, se reintenta en orden.
            $pendientes = [...$tablas, 'empresas', 'users'];
            for ($pasada = 0; $pasada < 12 && $pendientes !== []; $pasada++) {
                foreach ($pendientes as $i => $tabla) {
                    try {
                        DB::transaction(fn () => match ($tabla) {
                            'empresas' => DB::table('empresas')->where('id', $empresaId)->delete(),
                            'users' => DB::table('users')->whereIn('id', $usuarios)->delete(),
                            default => DB::table($tabla)->where('empresa_id', $empresaId)->delete(),
                        });
                        unset($pendientes[$i]);
                    } catch (Throwable) {
                        // Restricción FK: se reintenta en la siguiente pasada.
                    }
                }
            }
            foreach ($tablas as $tabla) {
                DB::statement("ALTER TABLE \"{$tabla}\" ENABLE TRIGGER USER");
            }
        });
    } catch (Throwable) {
        // Sin privilegios de dueño de tabla: los datos quedan hasta el próximo migrate:fresh.
    }
}

/**
 * Lanza dos hijos que ejecutan la MISMA operación (abrir o cerrar) en el mismo instante.
 *
 * @return list<string> resultados
 */
function cajaCarrera(string $modo, int $empresaId, string $uuid, int $usuarioId, string $bitacora): array
{
    $instante = (int) floor(microtime(true) * 1000) + 1500;
    $hijos = [
        cajaLanzarHijo($modo, $empresaId, $uuid, $usuarioId, '0', $instante, $bitacora),
        cajaLanzarHijo($modo, $empresaId, $uuid, $usuarioId, '0', $instante, $bitacora),
    ];
    $resultados = [];
    foreach ($hijos as [$proceso, $stdout]) {
        $resultados[] = cajaLeerLinea($stdout);
        fclose($stdout);
        proc_close($proceso);
    }
    sort($resultados);

    return $resultados;
}

it('real: doble apertura y doble cierre concurrentes de la misma caja: solo uno gana', function () {
    if (! function_exists('proc_open')) {
        $this->markTestSkipped('proc_open no está disponible.');
    }
    $base = config('database.default');
    config(['database.connections.caja_concurrencia' => config("database.connections.{$base}")]);
    DB::setDefaultConnection('caja_concurrencia');
    $bitacora = storage_path('logs/caja_concurrencia_hijo.log');

    $empresa = E::empresa();
    E::autorizador();
    $cajero = User::factory()->create();
    $caja = E::caja(['fondo_fijo' => '0.00']);
    E::asignar($caja, $cajero);

    try {
        $aperturas = cajaCarrera('abrir', $empresa->id, $caja->uuid, $cajero->id, $bitacora);
        expect($aperturas[0])->toStartWith('OK ')
            ->and($aperturas[1])->toBe('RECHAZADO caja.sesion_ya_abierta');
        $sesion = SesionCaja::query()->where('caja_id', $caja->id)->sole();
        expect($sesion->numero_ciclo)->toBe(1);

        $cierres = cajaCarrera('cerrar', $empresa->id, $sesion->uuid, $cajero->id, $bitacora);
        expect($cierres[0])->toStartWith('OK ')
            ->and($cierres[1])->toBe('RECHAZADO caja.sesion_ya_cerrada')
            ->and($sesion->fresh()->estado)->toBe(EstadoSesionCaja::Cerrada)
            ->and(CorteCaja::query()->where('sesion_id', $sesion->id)->where('tipo', 'final')->count())->toBe(1)
            ->and($caja->fresh()->ultimo_evento_ciclo)->toBe('cierre');
    } finally {
        cajaLimpiarEmpresa($empresa->id, [$cajero->id]);
        DB::setDefaultConnection($base);
    }
});
