<?php

use App\Dominios\Contabilidad\Acciones\InstalarCatalogoBase;
use App\Dominios\Contabilidad\Datos\EventoContable;
use App\Dominios\Contabilidad\Datos\TerceroContable;
use App\Dominios\Contabilidad\Enums\NaturalezaCuenta;
use App\Dominios\Contabilidad\Enums\TipoCuenta;
use App\Dominios\Contabilidad\Excepciones\ErrorContable;
use App\Dominios\Contabilidad\Modelos\CatalogoContable;
use App\Dominios\Contabilidad\Modelos\CuentaContable;
use App\Dominios\Contabilidad\Modelos\LineaReglaContabilizacion;
use App\Dominios\Contabilidad\Modelos\ReglaContabilizacion;
use App\Dominios\Contabilidad\Servicios\MotorContabilizacion;
use App\Dominios\Contabilidad\Servicios\ServicioCatalogo;
use App\Dominios\Contabilidad\Servicios\ServicioPolizas;
use Illuminate\Support\Str;
use Tests\Feature\Contabilidad\Soporte\EscenarioContable as E;

beforeEach(function () {
    $this->empresa = E::empresaConCatalogo();
});

it('instala un catálogo plantilla jerárquico e idempotente', function () {
    $catalogo = CatalogoContable::vigente();
    $cuentas = CuentaContable::query()->count();

    expect($catalogo->es_plantilla)->toBeTrue()
        ->and($cuentas)->toBeGreaterThan(60)
        ->and(app(InstalarCatalogoBase::class)->ejecutar()->id)->toBe($catalogo->id)
        ->and(CuentaContable::query()->count())->toBe($cuentas);

    $capital = E::cuenta('1.2.01');
    expect($capital->nivel)->toBe(3)
        ->and($capital->requiere_auxiliar)->toBeTrue()
        ->and(E::cuenta('1.4.01')->naturaleza)->toBe(NaturalezaCuenta::Acreedora)
        ->and(E::cuenta('1.4.01')->tipo)->toBe(TipoCuenta::Activo)
        ->and(E::cuenta('1')->acepta_movimientos)->toBeFalse();
});

it('las reglas base cubren los eventos del core y solo apuntan a cuentas de detalle', function () {
    $eventos = ReglaContabilizacion::query()->pluck('evento')->all();
    expect($eventos)->toContain(
        'desembolso.ejecutado', 'pago.aplicado', 'interes.devengado', 'moratorio.devengado', 'pago.reversado',
        'reestructura.aplicada', 'castigo.aplicado', 'caja.diferencia', 'condonacion.aplicada', 'comision.cobrada',
        'seguro.cobrado', 'cargo.cobrado', 'iva.trasladado',
    );

    $lineas = LineaReglaContabilizacion::query()->with(['cuentaCargo', 'cuentaAbono'])->get();
    foreach ($lineas as $linea) {
        foreach ([$linea->cuentaCargo, $linea->cuentaAbono] as $cuenta) {
            if ($cuenta !== null) {
                expect($cuenta->acepta_movimientos)->toBeTrue();
            }
        }
    }
});

it('cada regla base produce una póliza cuadrada con todos sus conceptos', function () {
    $motor = app(MotorContabilizacion::class);

    foreach (InstalarCatalogoBase::REGLAS as $evento => [, , $lineas]) {
        $importes = [];
        $roles = ['principal', 'medio_pago'];
        $variables = ['medio_pago' => '1.1.02'];
        foreach ($lineas as $concepto => $linea) {
            $importes[$concepto] = '12.34';
            foreach ([$linea[0], $linea[1]] as $cuenta) {
                if (str_starts_with($cuenta, '@')) {
                    $variables[substr($cuenta, 1)] = '1.1.02';
                }
            }
            $roles[] = $linea[2] ?? 'principal';
            $roles[] = $linea[3] ?? 'principal';
        }
        $terceros = [];
        foreach (array_unique(array_filter($roles)) as $i => $rol) {
            $terceros[$rol] = new TerceroContable('tercero_'.$rol, $i + 1);
        }

        $poliza = $motor->contabilizar(new EventoContable(
            $this->empresa->id, $evento, (string) Str::uuid7(), '2026-03-15', $importes,
            terceros: $terceros, cuentas: $variables,
        ));

        expect($poliza->estaContabilizada())->toBeTrue("{$evento} no se contabilizó");
        app(ServicioPolizas::class)->validarCuadre($poliza);
    }
});

it('valida jerarquía al crear cuentas', function () {
    $servicio = app(ServicioCatalogo::class);

    $nueva = $servicio->crearCuenta(['codigo' => '5.3.02', 'nombre' => 'Papelería', 'padre' => '5.3']);
    expect($nueva->nivel)->toBe(3)
        ->and($nueva->tipo)->toBe(TipoCuenta::Gasto)
        ->and($nueva->naturaleza)->toBe(NaturalezaCuenta::Deudora);

    expect(fn () => $servicio->crearCuenta(['codigo' => '6.1', 'nombre' => 'x', 'padre' => '5.3']))->toThrow(ErrorContable::class, 'debe extender')
        ->and(fn () => $servicio->crearCuenta(['codigo' => '5.3.01.01', 'nombre' => 'x', 'padre' => '5.3.01']))->toThrow(ErrorContable::class, 'de detalle')
        ->and(fn () => $servicio->crearCuenta(['codigo' => '5.3.02', 'nombre' => 'x', 'padre' => '5.3']))->toThrow(ErrorContable::class, 'Ya existe')
        ->and(fn () => $servicio->crearCuenta(['codigo' => '9', 'nombre' => 'x']))->toThrow(ErrorContable::class, 'requiere tipo')
        ->and(fn () => $servicio->crearCuenta(['codigo' => '5.3.03', 'nombre' => 'x', 'padre' => '5.3', 'tipo' => 'activo']))->toThrow(ErrorContable::class, 'tipo de su padre');
});
