<?php

use App\Dominios\Contabilidad\Acciones\InstalarCatalogoBase;
use App\Dominios\Contabilidad\Modelos\CuentaContable;
use App\Dominios\Contabilidad\Modelos\PartidaContable;
use App\Dominios\Contabilidad\Modelos\Poliza;
use App\Dominios\Contabilidad\Servicios\ConciliacionContable;
use App\Dominios\Contabilidad\Servicios\MotorContabilizacion;
use App\Dominios\Contabilidad\Servicios\ReportesContables;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Nucleo\Tenancy\ContextoEmpresa;
use App\Nucleo\Tenancy\SinContextoEmpresa;
use Tests\Feature\Contabilidad\Soporte\EscenarioContable as E;

beforeEach(function () {
    $this->ctx = app(ContextoEmpresa::class);
    $this->a = E::empresaConCatalogo();
    $this->polizaA = app(MotorContabilizacion::class)->contabilizar(E::eventoPago(['capital' => '700.00']));

    $this->b = Empresa::factory()->create();
    $this->ctx->ejecutarEn($this->b->id, function () {
        app(InstalarCatalogoBase::class)->ejecutar();
        $this->polizaB = app(MotorContabilizacion::class)->contabilizar(E::eventoPago(['capital' => '25.00']));
    });
});

it('cada empresa ve solo sus cuentas, pólizas y partidas', function () {
    $totalCuentas = $this->ctx->ejecutarComoSistema(fn () => CuentaContable::query()->count());

    expect(CuentaContable::query()->count())->toBe($totalCuentas / 2)
        ->and(Poliza::query()->pluck('id')->all())->toBe([$this->polizaA->id])
        ->and(Poliza::query()->find($this->polizaB->id))->toBeNull()
        ->and(PartidaContable::query()->where('poliza_id', $this->polizaB->id)->count())->toBe(0);

    $this->ctx->ejecutarEn($this->b->id, function () {
        expect(Poliza::query()->pluck('id')->all())->toBe([$this->polizaB->id]);
    });
});

it('folios, reportes y conciliación son por empresa', function () {
    expect($this->polizaA->folio)->toBe('I-2026-000001')
        ->and($this->polizaB->folio)->toBe('I-2026-000001');

    $balanzaA = app(ReportesContables::class)->balanza(E::fecha('2026-03-01'), E::fecha('2026-03-31'));
    expect($balanzaA['totales']['cargos'])->toBe('700.00');

    $saldoB = $this->ctx->ejecutarEn($this->b->id, fn () => app(ConciliacionContable::class)->saldoAuxiliar('1.2.01', 'credito', 15));
    expect((string) $saldoB)->toBe('-25.00');
});

it('falla cerrado sin contexto de empresa', function () {
    $this->ctx->limpiar();
    Poliza::query()->count();
})->throws(SinContextoEmpresa::class);

it('el motor no permite contabilizar en otra empresa desde un contexto distinto', function () {
    $evento = $this->ctx->ejecutarEn($this->b->id, fn () => E::eventoPago(['capital' => '1.00']));
    app(MotorContabilizacion::class)->contabilizar($evento);
})->throws(SinContextoEmpresa::class);
