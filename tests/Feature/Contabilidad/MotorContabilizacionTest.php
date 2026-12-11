<?php

use App\Dominios\Contabilidad\Datos\DimensionesContables;
use App\Dominios\Contabilidad\Datos\EventoContable;
use App\Dominios\Contabilidad\Datos\TerceroContable;
use App\Dominios\Contabilidad\Enums\TipoPoliza;
use App\Dominios\Contabilidad\Excepciones\ConflictoEventoContable;
use App\Dominios\Contabilidad\Excepciones\ErrorContable;
use App\Dominios\Contabilidad\Excepciones\ReglaContableNoEncontrada;
use App\Dominios\Contabilidad\Modelos\CentroCosto;
use App\Dominios\Contabilidad\Modelos\LineaReglaContabilizacion;
use App\Dominios\Contabilidad\Modelos\PartidaContable;
use App\Dominios\Contabilidad\Modelos\Poliza;
use App\Dominios\Contabilidad\Modelos\ReglaContabilizacion;
use App\Dominios\Contabilidad\Servicios\MotorContabilizacion;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Nucleo\Tenancy\ContextoEmpresa;
use App\Nucleo\Tenancy\SinContextoEmpresa;
use Illuminate\Support\Str;
use Tests\Feature\Contabilidad\Soporte\EscenarioContable as E;

beforeEach(function () {
    $this->empresa = E::empresaConCatalogo();
    $this->motor = app(MotorContabilizacion::class);
});

/**
 * Partidas como texto "cuenta[#tercero] C|A importe" en orden de línea.
 *
 * @return list<string>
 */
function contPartidasPorCuenta(Poliza $poliza): array
{
    return PartidaContable::query()->with('cuenta')->where('poliza_id', $poliza->id)->orderBy('numero_linea')->get()
        ->map(fn (PartidaContable $p) => $p->cuenta->codigo
            .($p->tercero_tipo ? "#{$p->tercero_tipo}:{$p->tercero_id}" : '')
            .($p->cargo->isPositive() ? " C {$p->cargo}" : " A {$p->abono}"))
        ->values()->all();
}

it('contabiliza un pago aplicado con la regla base y agrupa el medio de pago', function () {
    // Pago de 1,296.00 en caja: capital 1,000 + interés 200 + IVA interés 32 + moratorio 50 + IVA moratorio 8 + seguro 6.
    $poliza = $this->motor->contabilizar(E::eventoPago([
        'capital' => '1000.00', 'interes' => '200.00', 'iva_interes' => '32.00',
        'moratorio' => '50.00', 'iva_moratorio' => '8.00', 'seguro' => '6.00', 'comision' => '0',
    ]));

    expect($poliza->tipo)->toBe(TipoPoliza::Ingreso)
        ->and($poliza->folio)->toBe('I-2026-000001')
        ->and($poliza->estaContabilizada())->toBeTrue()
        ->and(contPartidasPorCuenta($poliza))->toBe([
            '1.1.01#caja:3 C 1296.00',
            '1.2.01#credito:15 A 1000.00',
            '1.2.02#credito:15 A 200.00',
            '1.2.04#credito:15 A 32.00',
            '1.2.03#credito:15 A 50.00',
            '2.2.01#credito:15 A 8.00',
            '2.3.01#credito:15 A 6.00',
        ]);
});

it('es idempotente por uuid de evento: la segunda llamada devuelve la misma póliza', function () {
    $uuid = (string) Str::uuid7();
    $primera = $this->motor->contabilizar(E::eventoPago(['capital' => '500.00'], uuid: $uuid));
    $segunda = $this->motor->contabilizar(E::eventoPago(['capital' => '500.00'], uuid: $uuid));

    expect($segunda->id)->toBe($primera->id)
        ->and(Poliza::query()->where('evento_uuid', $uuid)->count())->toBe(1)
        ->and(PartidaContable::query()->where('poliza_id', $primera->id)->count())->toBe(2);
});

it('rechaza reutilizar el uuid de un evento con importes distintos', function () {
    $uuid = (string) Str::uuid7();
    $this->motor->contabilizar(E::eventoPago(['capital' => '500.00'], uuid: $uuid));
    $this->motor->contabilizar(E::eventoPago(['capital' => '500.01'], uuid: $uuid));
})->throws(ConflictoEventoContable::class);

it('falla explícitamente si no hay regla para el evento', function () {
    $this->motor->contabilizar(new EventoContable($this->empresa->id, 'evento.inexistente', (string) Str::uuid7(), '2026-03-01', ['x' => '1.00']));
})->throws(ReglaContableNoEncontrada::class, 'evento.inexistente');

it('falla si el evento trae un concepto sin línea en la regla (no se omite en silencio)', function () {
    $this->motor->contabilizar(E::eventoPago(['capital' => '10.00', 'propina' => '1.00']));
})->throws(ReglaContableNoEncontrada::class, 'propina');

it('falla si falta la cuenta de la variable medio_pago', function () {
    $this->motor->contabilizar(new EventoContable(
        $this->empresa->id, 'pago.aplicado', (string) Str::uuid7(), '2026-03-01', ['capital' => '10.00'],
        terceros: ['principal' => new TerceroContable('credito', 1)],
    ));
})->throws(ReglaContableNoEncontrada::class, 'medio_pago');

it('falla si una cuenta con auxiliar no recibe tercero', function () {
    $this->motor->contabilizar(new EventoContable(
        $this->empresa->id, 'interes.devengado', (string) Str::uuid7(), '2026-03-01', ['interes' => '10.00'],
    ));
})->throws(ErrorContable::class, 'requiere auxiliar');

it('no crea nada si la regla no existe y la transacción del llamador revierte', function () {
    try {
        $this->motor->contabilizar(new EventoContable($this->empresa->id, 'evento.sin_regla', (string) Str::uuid7(), '2026-03-01', ['x' => '1.00']));
    } catch (ReglaContableNoEncontrada) {
    }

    expect(Poliza::query()->count())->toBe(0);
});

it('prefiere la regla de versión de producto, luego la de producto, luego la genérica', function () {
    $generica = ReglaContabilizacion::query()->where('evento', 'moratorio.devengado')->firstOrFail();
    $ingresoEspecial = E::cuenta('4.3.02');

    $crear = function (?int $producto, ?int $version) use ($ingresoEspecial) {
        $regla = ReglaContabilizacion::query()->create([
            'evento' => 'moratorio.devengado', 'producto_id' => $producto, 'version_producto_id' => $version,
            'tipo_poliza' => TipoPoliza::Diario, 'descripcion' => "Específica {$producto}/{$version}", 'vigente_desde' => '2026-01-01',
        ]);
        LineaReglaContabilizacion::query()->create([
            'regla_id' => $regla->id, 'concepto' => 'moratorio',
            'cuenta_cargo_id' => E::cuenta('1.2.03')->id, 'cuenta_abono_id' => $ingresoEspecial->id,
        ]);

        return $regla;
    };
    $deProducto = $crear(77, null);
    $deVersion = $crear(77, 701);

    $evento = fn (?int $producto, ?int $version) => new EventoContable(
        $this->empresa->id, 'moratorio.devengado', (string) Str::uuid7(), '2026-03-01', ['moratorio' => '1.00'],
        dimensiones: new DimensionesContables(productoId: $producto, versionProductoId: $version),
        terceros: ['principal' => new TerceroContable('credito', 1)],
    );

    expect($this->motor->resolverRegla($evento(77, 701))->id)->toBe($deVersion->id)
        ->and($this->motor->resolverRegla($evento(77, 702))->id)->toBe($deProducto->id)
        ->and($this->motor->resolverRegla($evento(78, null))->id)->toBe($generica->id)
        ->and($this->motor->resolverRegla($evento(null, null))->id)->toBe($generica->id);

    // Fuera de vigencia de la específica (antes de 2026) usa la genérica.
    $antes = new EventoContable($this->empresa->id, 'moratorio.devengado', (string) Str::uuid7(), '2025-12-31', ['moratorio' => '1.00'],
        dimensiones: new DimensionesContables(productoId: 77, versionProductoId: 701));
    expect($this->motor->resolverRegla($antes)->id)->toBe($generica->id);
});

it('usa roles de tercero distintos en la misma cuenta (reestructura)', function () {
    $poliza = $this->motor->contabilizar(new EventoContable(
        $this->empresa->id, 'reestructura.aplicada', (string) Str::uuid7(), '2026-05-10',
        ['capital' => '8000.00', 'interes_capitalizado' => '350.25'],
        terceros: ['credito_anterior' => new TerceroContable('credito', 10), 'credito_nuevo' => new TerceroContable('credito', 11)],
    ));

    expect(contPartidasPorCuenta($poliza))->toBe([
        '1.2.01#credito:11 C 8350.25',
        '1.2.01#credito:10 A 8000.00',
        '1.2.02#credito:10 A 350.25',
    ]);
});

it('aplica dimensiones y centro de costos a todas las partidas', function () {
    CentroCosto::factory()->create(['clave' => 'SUC-NORTE']);
    $poliza = $this->motor->contabilizar(new EventoContable(
        $this->empresa->id, 'desembolso.ejecutado', (string) Str::uuid7(), '2026-03-02',
        ['capital' => '5000.00', 'comision_apertura' => '100.00', 'iva_comision' => '16.00'],
        dimensiones: new DimensionesContables(sucursalId: 5, nodoId: 9, productoId: 3, centroCosto: 'SUC-NORTE'),
        terceros: ['principal' => new TerceroContable('credito', 40), 'medio_pago' => new TerceroContable('cuenta_bancaria', 2)],
        cuentas: ['medio_pago' => '1.1.02'],
    ));

    $partidas = PartidaContable::query()->where('poliza_id', $poliza->id)->get();
    expect($partidas->pluck('sucursal_id')->unique()->all())->toBe([5])
        ->and($partidas->pluck('nodo_id')->unique()->all())->toBe([9])
        ->and($partidas->pluck('producto_id')->unique()->all())->toBe([3])
        ->and($partidas->pluck('centro_costo_id')->filter()->count())->toBe($partidas->count())
        ->and($poliza->tipo)->toBe(TipoPoliza::Egreso);

    // Banco: abono 5000 (capital) y cargo 116 (comisión + IVA descontados del desembolso).
    expect(contPartidasPorCuenta($poliza))->toBe([
        '1.2.01#credito:40 C 5000.00',
        '1.1.02#cuenta_bancaria:2 C 116.00',
        '1.1.02#cuenta_bancaria:2 A 5000.00',
        '2.4.01#credito:40 A 100.00',
        '2.2.01#credito:40 A 16.00',
    ]);
});

it('contabiliza eventos en moneda extranjera con importe base por concepto (sin descuadre por redondeo)', function () {
    // 3 conceptos de 0.01 USD a TC 17.335 -> base 0.17 por concepto (0.17335 HalfUp); caja suma 0.51.
    $poliza = $this->motor->contabilizar(new EventoContable(
        $this->empresa->id, 'pago.aplicado', (string) Str::uuid7(), '2026-03-15',
        ['capital' => '0.01', 'interes' => '0.01', 'iva_interes' => '0.01'],
        moneda: 'USD', tipoCambio: '17.335',
        terceros: ['principal' => new TerceroContable('credito', 1)],
        cuentas: ['medio_pago' => '1.1.02'],
    ));

    $partidas = PartidaContable::query()->where('poliza_id', $poliza->id)->orderBy('numero_linea')->get();
    expect((string) $partidas[0]->importe_moneda_base)->toBe('0.51')
        ->and($partidas->filter(fn ($p) => $p->abono->isPositive())->map(fn ($p) => (string) $p->importe_moneda_base)->values()->all())->toBe(['0.17', '0.17', '0.17']);
});

it('valida que el evento pertenezca a la empresa del contexto', function () {
    $otra = Empresa::factory()->create();
    $this->motor->contabilizar(new EventoContable($otra->id, 'pago.aplicado', (string) Str::uuid7(), '2026-03-01', ['capital' => '1.00']));
})->throws(SinContextoEmpresa::class);

it('sin contexto, contabiliza en la empresa del evento', function () {
    $empresaId = $this->empresa->id;
    app(ContextoEmpresa::class)->limpiar();

    $poliza = $this->motor->contabilizar(new EventoContable($empresaId, 'moratorio.devengado', (string) Str::uuid7(), '2026-03-01', ['moratorio' => '3.00'],
        terceros: ['principal' => new TerceroContable('credito', 1)]));

    expect($poliza->empresa_id)->toBe($empresaId);
});

it('reversarPorOrigen revierte la póliza del evento una sola vez', function () {
    $evento = E::eventoPago(['capital' => '300.00']);
    $poliza = $this->motor->contabilizar($evento);

    $r1 = $this->motor->reversarPorOrigen('pago.aplicado', $evento->uuidOrigen, 'Cancelación técnica', fecha: E::fecha('2026-03-16'));
    $r2 = $this->motor->reversarPorOrigen('pago.aplicado', $evento->uuidOrigen, 'Cancelación técnica', fecha: E::fecha('2026-03-16'));

    expect($r1->id)->toBe($r2->id)
        ->and($r1->poliza_reversada_id)->toBe($poliza->id);
});
