<?php

use App\Dominios\Contabilidad\Datos\DatosPoliza;
use App\Dominios\Contabilidad\Datos\EventoContable;
use App\Dominios\Contabilidad\Datos\TerceroContable;
use App\Dominios\Contabilidad\Enums\AccionPeriodo;
use App\Dominios\Contabilidad\Enums\EstadoPeriodo;
use App\Dominios\Contabilidad\Enums\TipoPoliza;
use App\Dominios\Contabilidad\Excepciones\ErrorContable;
use App\Dominios\Contabilidad\Excepciones\PeriodoNoDisponible;
use App\Dominios\Contabilidad\Modelos\CierreContable;
use App\Dominios\Contabilidad\Servicios\MotorContabilizacion;
use App\Dominios\Contabilidad\Servicios\ServicioPeriodos;
use App\Dominios\Contabilidad\Servicios\ServicioPolizas;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Contabilidad\Soporte\EscenarioContable as E;

beforeEach(function () {
    $this->empresa = E::empresaConCatalogo();
    $this->periodos = app(ServicioPeriodos::class);
});

it('abre periodos explícitamente con fechas del mes y no duplica', function () {
    $febrero = $this->periodos->abrir(2028, 2);

    expect($febrero->fecha_inicio->toDateString())->toBe('2028-02-01')
        ->and($febrero->fecha_fin->toDateString())->toBe('2028-02-29')
        ->and($febrero->estado)->toBe(EstadoPeriodo::Abierto);

    expect(fn () => $this->periodos->abrir(2028, 2))->toThrow(ErrorContable::class, 'ya existe');
    expect(fn () => $this->periodos->abrir(2028, 13))->toThrow(ErrorContable::class);
});

it('cierra un periodo: exige en_cierre, sin borradores y balanza cuadrada; guarda historial y totales', function () {
    E::polizaManual('2026-03-10', [['1.1.01', '2.3.05', '120.00']]);
    $borrador = E::polizaManual('2026-03-11', [['1.1.01', '2.3.05', '5.00']], contabilizar: false);
    $marzo = $this->periodos->obtenerParaFecha(E::fecha('2026-03-01'));

    expect(fn () => $this->periodos->cerrar($marzo))->toThrow(ErrorContable::class, 'debe estar en cierre');

    $marzo = $this->periodos->iniciarCierre($marzo);
    expect(fn () => $this->periodos->cerrar($marzo))->toThrow(ErrorContable::class, 'borrador');

    app(ServicioPolizas::class)->eliminarBorrador($borrador);
    $cerrado = $this->periodos->cerrar($marzo->refresh());

    expect($cerrado->estado)->toBe(EstadoPeriodo::Cerrado)
        ->and($cerrado->bloqueado_en)->not->toBeNull();

    $historial = CierreContable::query()->where('periodo_id', $marzo->id)->orderBy('id')->get();
    expect($historial->pluck('accion')->all())->toBe([AccionPeriodo::Apertura, AccionPeriodo::InicioCierre, AccionPeriodo::Cierre])
        ->and($historial->last()->totales['base'])->toEqual(['cargos' => '120.00', 'abonos' => '120.00'])
        ->and($historial->last()->totales['polizas'])->toBe(1);

    // Historial inmutable.
    expect(E::errorBd(fn () => DB::update("UPDATE cierres_contables SET motivo = 'x' WHERE periodo_id = ?", [$marzo->id])))->toContain('inmutable');
});

it('un periodo cerrado rechaza pólizas manuales y automáticas', function () {
    $marzo = $this->periodos->obtenerParaFecha(E::fecha('2026-03-01'));
    $this->periodos->cerrar($this->periodos->iniciarCierre($marzo));

    expect(fn () => app(ServicioPolizas::class)->crearBorrador(new DatosPoliza(TipoPoliza::Diario, E::fecha('2026-03-15'), 'x')))
        ->toThrow(PeriodoNoDisponible::class, 'cerrado');

    expect(fn () => app(MotorContabilizacion::class)->contabilizar(new EventoContable(
        $this->empresa->id, 'moratorio.devengado', (string) Str::uuid7(), '2026-03-15', ['moratorio' => '1.00'],
        terceros: ['principal' => new TerceroContable('credito', 1)],
    )))->toThrow(PeriodoNoDisponible::class);
});

it('no abre automáticamente un periodo anterior a uno ya cerrado', function () {
    $marzo = $this->periodos->obtenerParaFecha(E::fecha('2026-03-01'));
    $this->periodos->cerrar($this->periodos->iniciarCierre($marzo));

    expect(fn () => $this->periodos->obtenerParaFecha(E::fecha('2026-01-20')))->toThrow(PeriodoNoDisponible::class, 'posterior cerrado');
    expect($this->periodos->obtenerParaFecha(E::fecha('2026-04-20'))->mes)->toBe(4);
});

it('reabre solo el último periodo cerrado, con motivo, y queda auditado', function () {
    $marzo = $this->periodos->obtenerParaFecha(E::fecha('2026-03-01'));
    $abril = $this->periodos->obtenerParaFecha(E::fecha('2026-04-01'));
    $this->periodos->cerrar($this->periodos->iniciarCierre($marzo));
    $this->periodos->cerrar($this->periodos->iniciarCierre($abril));

    expect(fn () => $this->periodos->reabrir($marzo->refresh(), 'Ajuste de auditoría externa', 1))->toThrow(ErrorContable::class, 'último periodo cerrado')
        ->and(fn () => $this->periodos->reabrir($abril->refresh(), '   ', 1))->toThrow(ErrorContable::class, 'motivo');

    $user = User::factory()->create();
    $reabierto = $this->periodos->reabrir($abril->refresh(), 'Ajuste de auditoría externa', $user->id, $user->id);
    expect($reabierto->estado)->toBe(EstadoPeriodo::Abierto)
        ->and($reabierto->bloqueado_en)->toBeNull();

    $ultimo = CierreContable::query()->where('periodo_id', $abril->id)->orderByDesc('id')->firstOrFail();
    expect($ultimo->accion)->toBe(AccionPeriodo::Reapertura)
        ->and($ultimo->motivo)->toBe('Ajuste de auditoría externa')
        ->and($ultimo->autorizado_por)->toBe($user->id);

    expect(DB::table('bitacoras_auditoria')->where('accion', 'contabilidad.periodo.reapertura')->count())->toBe(1);

    // Tras reabrir se puede volver a contabilizar.
    expect(E::polizaManual('2026-04-15', [['1.1.01', '2.3.05', '1.00']])->estaContabilizada())->toBeTrue();
});

it('cancela el cierre y vuelve a abierto', function () {
    $marzo = $this->periodos->iniciarCierre($this->periodos->obtenerParaFecha(E::fecha('2026-03-01')));
    expect($this->periodos->cancelarCierre($marzo, motivo: 'faltan pólizas')->estado)->toBe(EstadoPeriodo::Abierto);
});

it('valida las transiciones en el enum', function () {
    expect(EstadoPeriodo::Abierto->puedeTransicionarA(EstadoPeriodo::Cerrado))->toBeFalse()
        ->and(EstadoPeriodo::EnCierre->puedeTransicionarA(EstadoPeriodo::Cerrado))->toBeTrue()
        ->and(EstadoPeriodo::Cerrado->puedeTransicionarA(EstadoPeriodo::EnCierre))->toBeFalse();
});
