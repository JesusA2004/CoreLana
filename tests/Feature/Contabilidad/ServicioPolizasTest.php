<?php

use App\Dominios\Contabilidad\Datos\DatosPartida;
use App\Dominios\Contabilidad\Datos\DatosPoliza;
use App\Dominios\Contabilidad\Datos\TerceroContable;
use App\Dominios\Contabilidad\Enums\EstadoPoliza;
use App\Dominios\Contabilidad\Enums\TipoPoliza;
use App\Dominios\Contabilidad\Excepciones\ErrorContable;
use App\Dominios\Contabilidad\Excepciones\PeriodoNoDisponible;
use App\Dominios\Contabilidad\Excepciones\PolizaDescuadrada;
use App\Dominios\Contabilidad\Modelos\PartidaContable;
use App\Dominios\Contabilidad\Modelos\Poliza;
use App\Dominios\Contabilidad\Servicios\ReportesContables;
use App\Dominios\Contabilidad\Servicios\ServicioPeriodos;
use App\Dominios\Contabilidad\Servicios\ServicioPolizas;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Contabilidad\Soporte\EscenarioContable as E;

beforeEach(function () {
    $this->empresa = E::empresaConCatalogo();
    $this->servicio = app(ServicioPolizas::class);
});

it('el servicio rechaza contabilizar una póliza descuadrada y la deja en borrador', function () {
    $poliza = $this->servicio->crearBorrador(new DatosPoliza(TipoPoliza::Diario, E::fecha('2026-03-10'), 'Descuadrada'), [
        E::partida('1.1.01', '100.00', '0'),
        E::partida('2.3.05', '0', '99.99'),
    ]);

    expect(fn () => $this->servicio->contabilizar($poliza))->toThrow(PolizaDescuadrada::class, 'cargos 100.00 ≠ abonos 99.99');
    expect($poliza->refresh()->estado)->toBe(EstadoPoliza::Borrador)
        ->and($poliza->folio)->toBeNull();
});

it('exige al menos dos partidas', function () {
    $poliza = $this->servicio->crearBorrador(new DatosPoliza(TipoPoliza::Diario, E::fecha('2026-03-10'), 'Vacía'));

    expect(fn () => $this->servicio->contabilizar($poliza))->toThrow(PolizaDescuadrada::class, 'al menos dos partidas');
});

it('rechaza cuentas acumulativas y auxiliares faltantes antes de llegar a la base de datos', function () {
    expect(fn () => $this->servicio->crearBorrador(new DatosPoliza(TipoPoliza::Diario, E::fecha('2026-03-10'), 'x'), [
        new DatosPartida(E::cuenta('1.1')->id, '10.00', '0'),
        E::partida('2.3.05', '0', '10.00'),
    ]))->toThrow(ErrorContable::class, 'acumulativa');

    expect(fn () => $this->servicio->crearBorrador(new DatosPoliza(TipoPoliza::Diario, E::fecha('2026-03-10'), 'x'), [
        new DatosPartida(E::cuenta('1.1.01')->id, '10.00', '0'),
        E::partida('2.3.05', '0', '10.00'),
    ]))->toThrow(ErrorContable::class, 'requiere auxiliar');
});

it('asigna folios consecutivos por tipo y año, sin huecos por borradores eliminados', function () {
    $a = E::polizaManual('2026-03-01', [['1.1.01', '2.3.05', '1.00']]);
    $borrador = E::polizaManual('2026-03-02', [['1.1.01', '2.3.05', '1.00']], contabilizar: false);
    $this->servicio->eliminarBorrador($borrador);
    $b = E::polizaManual('2026-03-03', [['1.1.01', '2.3.05', '1.00']]);
    $ingreso = E::polizaManual('2026-03-03', [['1.1.01', '2.3.05', '1.00']], TipoPoliza::Ingreso);
    $siguienteAnio = E::polizaManual('2027-01-05', [['1.1.01', '2.3.05', '1.00']]);

    expect($a->folio)->toBe('D-2026-000001')
        ->and($b->folio)->toBe('D-2026-000002')
        ->and($ingreso->folio)->toBe('I-2026-000001')
        ->and($siguienteAnio->folio)->toBe('D-2027-000001')
        ->and(Poliza::query()->whereKey($borrador->id)->exists())->toBeFalse();
});

it('el reverso es el espejo exacto de la original y ambas permanecen', function () {
    $original = $this->servicio->crearBorrador(new DatosPoliza(TipoPoliza::Diario, E::fecha('2026-03-10'), 'Original'), [
        E::partida('1.1.01', '1160.00', '0', tercero: new TerceroContable('caja', 3)),
        E::partida('1.2.01', '0', '1000.00', tercero: new TerceroContable('credito', 15)),
        E::partida('1.2.02', '0', '100.00', tercero: new TerceroContable('credito', 15)),
        E::partida('2.2.01', '0', '60.00'),
    ]);
    $original = $this->servicio->contabilizar($original);

    $reverso = $this->servicio->reversar($original, 'Captura errónea', autorizadoPor: null, fecha: E::fecha('2026-04-02'));

    expect($reverso->tipo)->toBe(TipoPoliza::Reverso)
        ->and($reverso->poliza_reversada_id)->toBe($original->id)
        ->and($reverso->folio)->toBe('R-2026-000001')
        ->and($reverso->fecha_contable->toDateString())->toBe('2026-04-02')
        ->and($reverso->evento_tipo)->toBe('contabilidad.reverso')
        ->and($reverso->evento_uuid)->toBe($original->uuid);

    $orig = PartidaContable::query()->where('poliza_id', $original->id)->orderBy('numero_linea')->get();
    $esp = PartidaContable::query()->where('poliza_id', $reverso->id)->orderBy('numero_linea')->get();
    expect($esp)->toHaveCount(4);
    foreach ($orig as $i => $p) {
        expect($esp[$i]->cuenta_id)->toBe($p->cuenta_id)
            ->and((string) $esp[$i]->cargo)->toBe((string) $p->abono)
            ->and((string) $esp[$i]->abono)->toBe((string) $p->cargo)
            ->and((string) $esp[$i]->importe_moneda_base)->toBe((string) $p->importe_moneda_base)
            ->and($esp[$i]->tercero_tipo)->toBe($p->tercero_tipo)
            ->and($esp[$i]->tercero_id)->toBe($p->tercero_id);
    }

    // La original sigue intacta y contabilizada.
    expect($original->refresh()->estado)->toBe(EstadoPoliza::Contabilizada)
        ->and($original->concepto)->toBe('Original');

    // Saldo neto de todas las cuentas = 0 tras el reverso.
    $balanza = app(ReportesContables::class)->balanza(E::fecha('2026-01-01'), E::fecha('2026-12-31'));
    $conSaldo = array_filter($balanza['cuentas'], fn ($c) => $c['saldo_final'] !== '0.00');
    expect($conSaldo)->toBe([])
        ->and($balanza['totales']['cargos'])->toBe('2320.00')
        ->and($balanza['cuadrada'])->toBeTrue();
});

it('no revierte dos veces, ni un reverso, ni un borrador', function () {
    $original = E::polizaManual('2026-03-10', [['1.1.01', '2.3.05', '5.00']]);
    $reverso = $this->servicio->reversar($original, 'Error', fecha: E::fecha('2026-03-11'));

    expect(fn () => $this->servicio->reversar($original, 'otra vez', fecha: E::fecha('2026-03-11')))->toThrow(ErrorContable::class, 'ya fue revertida')
        ->and(fn () => $this->servicio->reversar($reverso, 'reverso del reverso', fecha: E::fecha('2026-03-11')))->toThrow(ErrorContable::class, 'no se revierte un reverso');

    $borrador = E::polizaManual('2026-03-10', [['1.1.01', '2.3.05', '5.00']], contabilizar: false);
    expect(fn () => $this->servicio->reversar($borrador, 'x'))->toThrow(ErrorContable::class, 'Solo se revierten');
});

it('el reverso de una póliza de un periodo cerrado se registra en un periodo abierto', function () {
    $periodos = app(ServicioPeriodos::class);
    $original = E::polizaManual('2026-03-10', [['1.1.01', '2.3.05', '5.00']]);
    $marzo = $original->periodo()->firstOrFail();
    $periodos->iniciarCierre($marzo);
    $periodos->cerrar($marzo->refresh());

    expect(fn () => $this->servicio->reversar($original, 'en periodo cerrado', fecha: E::fecha('2026-03-20')))->toThrow(PeriodoNoDisponible::class);

    $reverso = $this->servicio->reversar($original, 'en abril', fecha: E::fecha('2026-04-01'));
    expect($reverso->periodo()->firstOrFail()->mes)->toBe(4);
});

it('cuadra por moneda: partidas USD deben cuadrar entre sí además de en moneda base', function () {
    // Póliza en USD con tipo de cambio 17.5: base 100 USD = 1750.00 MXN.
    $usd = $this->servicio->crearBorrador(new DatosPoliza(TipoPoliza::Diario, E::fecha('2026-03-10'), 'USD', 'USD', BigDecimal::of('17.5')), [
        E::partida('1.1.02', '100.00', '0', tercero: new TerceroContable('cuenta_bancaria', 7)),
        E::partida('2.3.05', '0', '100.00'),
    ]);
    $usd = $this->servicio->contabilizar($usd);
    expect(PartidaContable::query()->where('poliza_id', $usd->id)->pluck('importe_moneda_base')->map(fn ($v) => (string) $v)->all())
        ->toBe(['1750.00', '1750.00']);

    // Base cuadra (1750 = 1750) pero por moneda no: USD 100 cargo vs MXN 1750 abono.
    $mixta = $this->servicio->crearBorrador(new DatosPoliza(TipoPoliza::Diario, E::fecha('2026-03-10'), 'Mixta'), [
        E::partida('1.1.02', '100.00', '0', 'USD', '17.5', new TerceroContable('cuenta_bancaria', 7)),
        E::partida('2.3.05', '0', '1750.00'),
    ]);
    expect(fn () => $this->servicio->contabilizar($mixta))->toThrow(PolizaDescuadrada::class, 'en MXN');

    // Por moneda cuadra pero en base no (importe base explícito distinto).
    $base = $this->servicio->crearBorrador(new DatosPoliza(TipoPoliza::Diario, E::fecha('2026-03-10'), 'Base', 'USD', BigDecimal::of('17.5')), [
        E::partida('1.1.02', '100.00', '0', tercero: new TerceroContable('cuenta_bancaria', 7)),
        new DatosPartida(E::cuenta('2.3.05')->id, '0', '100.00', importeMonedaBase: BigDecimal::of('1749.99')),
    ]);
    expect(fn () => $this->servicio->contabilizar($base))->toThrow(PolizaDescuadrada::class, 'moneda base');

    // La base de datos aplica la misma regla por moneda (verificación diferida).
    $mensaje = E::errorBd(function () use ($mixta) {
        DB::update("UPDATE polizas SET estado = 'contabilizada', folio = 'D-MX', contabilizada_en = now() WHERE id = ?", [$mixta->id]);
        DB::statement('SET CONSTRAINTS polizas_cuadre IMMEDIATE');
    });
    expect($mensaje)->toContain('descuadrada en');

    // Balanza en USD (importes originales) y en base.
    $reportes = app(ReportesContables::class);
    $enUsd = $reportes->balanza(E::fecha('2026-03-01'), E::fecha('2026-03-31'), 'USD');
    $bancos = collect($enUsd['cuentas'])->firstWhere('codigo', '1.1.02');
    expect($bancos['cargos'])->toBe('100.00')
        ->and($enUsd['cuadrada'])->toBeTrue();
    $enBase = $reportes->balanza(E::fecha('2026-03-01'), E::fecha('2026-03-31'));
    expect(collect($enBase['cuentas'])->firstWhere('codigo', '1.1.02')['cargos'])->toBe('1750.00');
});

it('una póliza en moneda base exige tipo de cambio 1', function () {
    expect(fn () => $this->servicio->crearBorrador(new DatosPoliza(TipoPoliza::Diario, E::fecha('2026-03-10'), 'x', 'MXN', BigDecimal::of('2'))))
        ->toThrow(ErrorContable::class, 'tipo de cambio 1');
});

it('en periodo en cierre solo se contabilizan pólizas de ajuste o cierre', function () {
    $borradorDiario = E::polizaManual('2026-03-10', [['1.1.01', '2.3.05', '5.00']], contabilizar: false);
    $borradorAjuste = E::polizaManual('2026-03-10', [['1.1.01', '2.3.05', '5.00']], TipoPoliza::Ajuste, contabilizar: false);
    app(ServicioPeriodos::class)->iniciarCierre($borradorDiario->periodo()->firstOrFail());

    expect(fn () => $this->servicio->contabilizar($borradorDiario))->toThrow(PeriodoNoDisponible::class, 'en_cierre');
    expect($this->servicio->contabilizar($borradorAjuste)->folio)->toBe('A-2026-000001');
});

it('registra auditoría al contabilizar y reversar', function () {
    $poliza = E::polizaManual('2026-03-10', [['1.1.01', '2.3.05', '5.00']]);
    $this->servicio->reversar($poliza, 'auditoría', fecha: E::fecha('2026-03-11'));

    $acciones = DB::table('bitacoras_auditoria')->where('empresa_id', $this->empresa->id)->pluck('accion')->all();
    expect($acciones)->toContain('contabilidad.poliza.crear', 'contabilidad.poliza.contabilizar', 'contabilidad.poliza.reversar');
});
