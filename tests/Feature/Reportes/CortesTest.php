<?php

use App\Dominios\Reportes\Enums\EstadoCorte;
use App\Dominios\Reportes\Enums\FormatoReporte;
use App\Dominios\Reportes\Enums\TipoCorte;
use App\Dominios\Reportes\Excepciones\ErrorReportes;
use App\Dominios\Reportes\Modelos\Corte;
use App\Dominios\Reportes\Permisos;
use App\Dominios\Reportes\Servicios\ServicioCortes;
use App\Dominios\Reportes\Servicios\ServicioKpi;
use App\Dominios\Reportes\Servicios\ServicioSolicitudesReporte;
use App\Models\User;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Reportes\Soporte\EscenarioReportes as R;
use Tests\Feature\Reportes\Soporte\FuenteMovimientosPrueba;
use Tests\Feature\Reportes\Soporte\ProveedorSnapshotPrueba;

/*
| ADR 0005. Movimientos (crédito, monto, registrado_en):
|  m1 (1, 100.00, 2026-12-10 09:00)  m2 (1, 50.00, 2026-12-10 10:30)  m3 (2, 70.00, 2026-12-10 10:59)
|  m4 (2, 30.00, 2026-12-10 11:30, fecha_valor 2026-12-10 → registrado DESPUÉS del cierre)
| Cierre del corte 2026-12-10 a las 11:00 → asigna m1..m3 (3); saldos: crédito 1 = 150.00, crédito 2 = 70.00.
| Corte 2026-12-11 → asigna m4 (extemporáneo) → crédito 2 = 100.00. El snapshot del 10 sigue igual.
*/
beforeEach(function () {
    $this->empresa = R::empresa();
    DB::statement('CREATE TEMP TABLE movs_prueba_corte (id bigserial PRIMARY KEY, empresa_id bigint NOT NULL, corte_id bigint, credito_id bigint NOT NULL, monto numeric(24,2) NOT NULL, fecha_valor date NOT NULL, registrado_en timestamptz NOT NULL)');
    $mov = fn (int $credito, string $monto, string $registrado, int $empresa = 0) => DB::table('movs_prueba_corte')->insert([
        'empresa_id' => $empresa ?: $this->empresa->id, 'credito_id' => $credito, 'monto' => $monto, 'fecha_valor' => '2026-12-10', 'registrado_en' => $registrado.'-06:00',
    ]);
    $mov(1, '100.00', '2026-12-10 09:00');
    $mov(1, '50.00', '2026-12-10 10:30');
    $mov(2, '70.00', '2026-12-10 10:59');
    $mov(2, '30.00', '2026-12-10 11:30');
    $this->otra = R::empresa();
    $mov(9, '999.00', '2026-12-10 09:00', $this->otra->id);
    app(ContextoEmpresa::class)->establecer($this->empresa->id);
    R::registrarFuente(new FuenteMovimientosPrueba(lote: 2));
    R::registrarProveedor(new ProveedorSnapshotPrueba);
    $this->servicio = app(ServicioCortes::class);
});

afterEach(function () {
    CarbonImmutable::setTestNow();
    Carbon::setTestNow();
});

function cerrarA(string $instante, string $fecha): Corte
{
    CarbonImmutable::setTestNow(CarbonImmutable::parse($instante.'-06:00'));
    Carbon::setTestNow(CarbonImmutable::parse($instante.'-06:00'));

    return app(ServicioCortes::class)->cerrar(TipoCorte::Cartera, CarbonImmutable::parse($fecha));
}

it('al cerrar asigna solo los movimientos registrados antes del instante de cierre (por lotes)', function () {
    $corte = cerrarA('2026-12-10 11:00', '2026-12-10');

    expect($corte->estado)->toBe(EstadoCorte::Cerrado)
        ->and($corte->resumen['movimientos']['movimientos_prueba'])->toBe(3)
        ->and(DB::table('movs_prueba_corte')->where('corte_id', $corte->id)->count())->toBe(3)
        ->and(DB::table('movs_prueba_corte')->whereNull('corte_id')->where('empresa_id', $this->empresa->id)->count())->toBe(1)
        // la otra empresa no se toca
        ->and(DB::table('movs_prueba_corte')->where('empresa_id', $this->otra->id)->whereNotNull('corte_id')->count())->toBe(0);

    $saldos = DB::table('snapshots_cartera')->where('corte_id', $corte->id)->orderBy('credito_id')->pluck('saldo_capital', 'credito_id')->all();
    expect($saldos)->toBe([1 => '150.00', 2 => '70.00'])
        ->and(DB::table('snapshots_corte')->where('corte_id', $corte->id)->value('filas'))->toBe(2)
        ->and(DB::table('agregados_corte_cartera')->where('corte_id', $corte->id)->value('saldo_capital'))->toBe('220.00')
        ->and(DB::table('historial_estados_corte')->where('corte_id', $corte->id)->pluck('estado_nuevo')->all())->toBe(['abierto', 'cerrando', 'cerrado'])
        ->and(DB::table('eventos_outbox')->where('tipo', 'reportes.corte_cerrado')->count())->toBe(1);
});

it('un movimiento registrado después del cierre (aunque su fecha valor sea anterior) cae en el siguiente corte', function () {
    $c1 = cerrarA('2026-12-10 11:00', '2026-12-10');
    $antes = DB::table('snapshots_cartera')->where('corte_id', $c1->id)->orderBy('credito_id')->get(['credito_id', 'saldo_capital'])->toArray();

    $c2 = cerrarA('2026-12-11 23:00', '2026-12-11');

    expect($c2->secuencia)->toBe(2)
        ->and($c2->desde->toDateString())->toBe('2026-12-11')
        ->and(DB::table('movs_prueba_corte')->where('corte_id', $c2->id)->pluck('monto')->all())->toBe(['30.00'])
        ->and(DB::table('snapshots_cartera')->where('corte_id', $c2->id)->orderBy('credito_id')->pluck('saldo_capital', 'credito_id')->all())->toBe([1 => '150.00', 2 => '100.00'])
        // reproducible: el snapshot del corte anterior no cambió
        ->and(DB::table('snapshots_cartera')->where('corte_id', $c1->id)->orderBy('credito_id')->get(['credito_id', 'saldo_capital'])->toArray())->toEqual($antes);
});

it('un corte cerrado es inmutable (trigger) y no se reabre ni se cierra con fecha anterior', function () {
    $corte = cerrarA('2026-12-10 11:00', '2026-12-10');

    expect(fn () => DB::transaction(fn () => DB::table('cortes')->where('id', $corte->id)->update(['estado' => 'abierto'])))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('cortes')->where('id', $corte->id)->update(['observaciones' => 'x'])))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('cortes')->where('id', $corte->id)->delete()))->toThrow(QueryException::class)
        ->and(fn () => DB::transaction(fn () => DB::table('snapshots_cartera')->where('corte_id', $corte->id)->update(['saldo_capital' => '1.00'])))->toThrow(QueryException::class);

    // Idempotente: volver a cerrar la misma fecha devuelve el mismo corte.
    expect(cerrarA('2026-12-10 12:00', '2026-12-10')->id)->toBe($corte->id)
        ->and(fn () => cerrarA('2026-12-10 12:00', '2026-12-09'))->toThrow(ErrorReportes::class);
});

it('el corte registra las versiones de KPI vigentes a su fecha', function () {
    $usuario = User::factory()->create();
    app(ServicioKpi::class)->instalarBase($usuario);
    $corte = cerrarA('2026-12-10 11:00', '2026-12-10');

    expect($corte->versiones_kpi['recuperacion'])->toBe(1)
        ->and(DB::table('definiciones_kpi')->where('clave', 'recuperacion')->value('parametros'))->toContain('"CRECE": "0.30"');
});

it('el comando corelana:cortes:cerrar cierra por empresa y fecha', function () {
    CarbonImmutable::setTestNow(CarbonImmutable::parse('2026-12-10 11:00-06:00'));
    Carbon::setTestNow(CarbonImmutable::parse('2026-12-10 11:00-06:00'));
    $codigo = Artisan::call('corelana:cortes:cerrar', ['--empresa' => $this->empresa->clave, '--tipo' => 'cartera', '--fecha' => '2026-12-10']);

    expect($codigo)->toBe(0)
        ->and(DB::table('cortes')->where('empresa_id', $this->empresa->id)->where('estado', 'cerrado')->count())->toBe(1);
});

it('la API de cortes exige permiso por acción y la Idempotency-Key', function () {
    $sin = usuarioConPermisos($this->empresa, [Permisos::CORTE_VER]);
    $this->postJson('/api/v1/reportes/cortes/cerrar', ['tipo' => 'cartera', 'fecha_corte' => '2026-12-10'], encabezadosApi($sin, $this->empresa) + ['Idempotency-Key' => 'k1'])->assertForbidden();
    olvidarAutenticacion();

    $con = usuarioConPermisos($this->empresa, [Permisos::CORTE_VER, Permisos::CORTE_CERRAR]);
    $this->postJson('/api/v1/reportes/cortes/cerrar', ['tipo' => 'cartera', 'fecha_corte' => '2026-12-10'], encabezadosApi($con, $this->empresa))->assertStatus(428);
    $r = $this->postJson('/api/v1/reportes/cortes/cerrar', ['tipo' => 'cartera', 'fecha_corte' => '2026-12-10'], encabezadosApi($con, $this->empresa) + ['Idempotency-Key' => 'k1'])->assertCreated();
    $this->postJson('/api/v1/reportes/cortes/cerrar', ['tipo' => 'cartera', 'fecha_corte' => '2026-12-10'], encabezadosApi($con, $this->empresa) + ['Idempotency-Key' => 'k1'])->assertOk()->assertHeader('Idempotent-Replayed', 'true');

    $uuid = $r->json('data.uuid');
    $this->getJson("/api/v1/reportes/cortes/{$uuid}", encabezadosApi($con, $this->empresa))->assertOk()->assertJsonPath('data.estado', 'cerrado')->assertJsonMissingPath('data.id');
});

it('el reporte de un corte pasado da siempre el mismo resultado aunque lleguen movimientos posteriores', function () {
    config(['filesystems.default' => 'local']);
    Storage::fake('local');
    R::compartirConexionReportes();
    $usuario = usuarioConPermisos($this->empresa, [Permisos::REPORTE_CARTERA_CORTE]);
    $c1 = cerrarA('2026-12-10 11:00', '2026-12-10');
    // Se solicita con el reloj real (las asignaciones de rol del usuario rigen desde ahora).
    $generar = function () use ($usuario, $c1) {
        CarbonImmutable::setTestNow();
        Carbon::setTestNow();

        return app(ServicioSolicitudesReporte::class)
            ->solicitar($usuario, 'cartera_corte', ['corte' => $c1->uuid], FormatoReporte::Csv)->fresh();
    };

    $antes = $generar();
    expect($antes->estado->value)->toBe('completado')->and($antes->procesados)->toBe(2);
    $csv = Storage::disk('local')->get($antes->archivo_ruta);
    expect($csv)->toContain('CR-1')->toContain('150.00');

    cerrarA('2026-12-11 23:00', '2026-12-11');
    $despues = $generar();
    expect($despues->id)->not->toBe($antes->id)
        ->and(Storage::disk('local')->get($despues->archivo_ruta))->toBe($csv);
});
