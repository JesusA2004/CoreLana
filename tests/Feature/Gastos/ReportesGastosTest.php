<?php

use App\Dominios\Gastos\Datos\DatosPagoGasto;
use App\Dominios\Gastos\Enums\MedioPagoGasto;
use App\Dominios\Gastos\Servicios\ConsultasGastos;
use App\Dominios\Gastos\Servicios\GeneradorRelacionGastos;
use App\Dominios\Gastos\Servicios\ServicioGastos;
use App\Models\User;
use App\Nucleo\Documentos\GeneradorPdf;
use App\Nucleo\Documentos\GeneradorPdfFalso;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Caja\Soporte\EscenarioCaja as C;
use Tests\Feature\Gastos\Soporte\EscenarioGastos as E;

/*
| Reportes: totales OPEX/EBITDA, resumen agrupado y exportación compatible Lendus.
|
| Datos (rango 2026-12-01 a 2026-12-31), esperados calculados a mano:
|  #1 A combustible       1000.00 + 160.00 = 1160.00  pagado en efectivo   → OPEX y EBITDA
|  #2 A renta de local    5000.00 + 800.00 = 5800.00  pagado banco         → OPEX y EBITDA
|  #3 B préstamo intersuc 20000.00                    pagado banco         → excluido (fondeo)
|  #4 B pago finiquito    3000.00                     pagado banco         → no OPEX, sí EBITDA
|  #5 A papelería         200.00 + 32.00 = 232.00     solicitado           → no aplicado
|  #6 A combustible       100.00                      borrador             → fuera de todo
|  #7 B combustible       400.00 + 64.00 = 464.00, empleado 64.00 (empresa 400.00) pagado banco → OPEX
|  #8 A combustible       300.00 fecha 2026-11-15     pagado banco         → fuera de rango
|  OPEX = 1160 + 5800 + 400 = 7360.00; EBITDA = 7360 + 3000 = 10360.00; excluido = 23000.00; total = 30360.00
*/

beforeEach(function () {
    $this->empresa = E::empresa(['razon_social' => 'Financiera Ejemplo SA de CV']);
    $this->autorizador = C::autorizador();
    $this->a = E::sucursal();
    $this->a->forceFill(['nombre' => 'A Centro'])->save();
    $this->b = E::sucursal();
    $this->b->forceFill(['nombre' => 'B Norte'])->save();
    $this->solicitante = User::factory()->create(['name' => 'Ana Solicitante']);
    $this->gerente = User::factory()->create(['name' => 'Gerardo Gerente']);
    $this->cajero = User::factory()->create();
    $this->cuenta = E::cuentaBancaria();
    C::abrir(C::caja(['fondo_fijo' => '2000.00', 'limite_efectivo' => '10000.00'], $this->a), $this->cajero, '2000.00');
    $servicio = app(ServicioGastos::class);

    $nuevo = function ($sucursal, string $sub, string $iva, string $cat, string $hasta, array $extra = [], MedioPagoGasto $medio = MedioPagoGasto::Transferencia) use ($servicio) {
        if ($medio !== MedioPagoGasto::EfectivoCaja) {
            $extra['cuenta_bancaria'] = $this->cuenta->id;
        }
        $g = E::gasto($this->solicitante, $sucursal, $sub, $iva, $cat, $medio, $extra);
        if ($hasta === 'borrador') {
            return $g;
        }
        $servicio->solicitar($g, $this->solicitante);
        if ($hasta === 'solicitado') {
            return $g->fresh();
        }
        $servicio->autorizar($g, $this->gerente);

        return $servicio->pagar($g->fresh(), $this->cajero, new DatosPagoGasto(fechaPago: $medio === MedioPagoGasto::EfectivoCaja ? null : '2026-12-10'));
    };

    $this->g1 = $nuevo($this->a, '1000.00', '160.00', 'combustible', 'pagado', ['observacion' => '=HYPERLINK("x")'], MedioPagoGasto::EfectivoCaja);
    $this->g2 = $nuevo($this->a, '5000.00', '800.00', 'renta_local', 'pagado', ['concepto' => 'Renta diciembre']);
    $this->g3 = $nuevo($this->b, '20000.00', '0.00', 'prestamos_intersucursales', 'pagado');
    $this->g4 = $nuevo($this->b, '3000.00', '0.00', 'pago_finiquito', 'pagado');
    $this->g5 = $nuevo($this->a, '200.00', '32.00', 'papeleria', 'solicitado');
    $this->g6 = $nuevo($this->a, '100.00', '0.00', 'combustible', 'borrador');
    $this->g7 = $nuevo($this->b, '400.00', '64.00', 'combustible', 'pagado', ['monto_empleado' => '64.00']);
    $this->g8 = $nuevo($this->a, '300.00', '0.00', 'combustible', 'pagado', ['fecha' => '2026-11-15']);

    $this->desde = CarbonImmutable::parse('2026-12-01');
    $this->hasta = CarbonImmutable::parse('2026-12-31');
    $this->consultas = app(ConsultasGastos::class);
});

it('calcula OPEX, EBITDA y excluidos con las banderas de la clasificación', function () {
    expect($this->consultas->totalesKpi($this->desde, $this->hasta))->toBe([
        'opex' => '7360.00',
        'ebitda' => '10360.00',
        'excluido_opex' => '23000.00',
        'total' => '30360.00',
        'por_tipo_kpi' => ['fondeo_intersucursal' => '20000.00', 'nomina_empleado' => '3000.00', 'opex' => '7360.00'],
    ]);

    // Solo sucursal B: OPEX 400.00, EBITDA 3400.00.
    $b = $this->consultas->totalesKpi($this->desde, $this->hasta, [$this->b->id]);
    expect($b['opex'])->toBe('400.00')->and($b['ebitda'])->toBe('3400.00')->and($b['total'])->toBe('23400.00');
});

it('resume por sucursal con totales y reparto empleado/empresa', function () {
    $filas = $this->consultas->resumen($this->desde, $this->hasta, ['sucursal']);

    expect(array_map(fn ($f) => [$f['s_nombre'], $f['gastos'], $f['total'], $f['monto_empresa'], $f['monto_empleado'], $f['iva']], $filas))->toBe([
        ['A Centro', 2, '6960.00', '6960.00', '0.00', '960.00'],
        ['B Norte', 3, '23464.00', '23400.00', '64.00', '64.00'],
    ]);

    // Incluyendo no aplicados (solicitado #5; el borrador #6 también entra por estado ≠ aplicado).
    $todos = collect($this->consultas->resumen($this->desde, $this->hasta, ['sucursal'], null, false))->keyBy('s_nombre');
    expect($todos['A Centro']['total'])->toBe('7292.00'); // 6960 + 232 + 100
});

it('produce las filas Lendus con las 13 columnas en orden, estatus y categoría padre', function () {
    $filas = iterator_to_array($this->consultas->filasLendus($this->desde, $this->hasta), false);

    expect($filas)->toHaveCount(6)
        ->and(array_slice(array_keys($filas[0]), 0, 13))->toBe(ConsultasGastos::ENCABEZADOS_LENDUS);

    $porFolio = collect($filas)->keyBy('Folio');
    $f1 = $porFolio[$this->g1->folio];
    expect($f1['Empleado'])->toBe('Ana Solicitante')
        ->and($f1['Categoría'])->toBe('Gastos Operativos')
        ->and($f1['Concepto'])->toBe('Combustible')
        ->and($f1['Estatus'])->toBe('APLICADO')
        ->and($f1['Fecha Creación'])->toBe('2026-12-10')
        ->and($f1['Monto Gasto'])->toBe('1160.00')
        ->and($f1['Monto pagado empresa'])->toBe('1160.00')
        ->and($f1['Monto aplicado en caja'])->toBe('1160.00')
        ->and($f1['Autorizado por'])->toBe('Gerardo Gerente')
        ->and($f1['Observación'])->toBe("'=HYPERLINK(\"x\")");

    $f2 = $porFolio[$this->g2->folio];
    expect($f2['Categoría'])->toBe('Pagos y Servicios')->and($f2['Concepto'])->toBe('Renta de local')
        ->and($f2['Monto aplicado en caja'])->toBe('0.00');

    $f5 = $porFolio[$this->g5->folio];
    expect($f5['Estatus'])->toBe('PENDIENTE')->and($f5['Fecha de autorización'])->toBeNull();

    $f7 = $porFolio[$this->g7->folio];
    expect($f7['Monto pagado empleado'])->toBe('64.00')->and($f7['Monto pagado empresa'])->toBe('400.00');

    expect($porFolio->has($this->g6->folio))->toBeFalse()->and($porFolio->has($this->g8->folio))->toBeFalse();
    expect($this->consultas->encabezadoLendus($this->desde, $this->hasta)[2])->toBe('REPORTE DE GASTOS DEL PERIODO: DEL 2026-12-01 AL 2026-12-31');
});

it('genera la relación de gastos en PDF agrupada por sucursal', function () {
    Storage::fake('local');
    config(['documentos.disco' => 'local']);
    $pdf = new GeneradorPdfFalso;
    app()->instance(GeneradorPdf::class, $pdf);

    $datos = app(GeneradorRelacionGastos::class)->datos($this->desde, $this->hasta);
    // Suma de no cancelados: A 1160 + 5800 + 232 = 7192.00; B 20000 + 3000 + 464 = 23464.00.
    expect($datos['gastos'])->toBe(6)
        ->and($datos['total'])->toBe('$30,656.00')
        ->and(array_column($datos['grupos'], 'total', 'sucursal'))->toBe(['A Centro' => '$7,192.00', 'B Norte' => '$23,464.00']);

    $doc = app(GeneradorRelacionGastos::class)->generar($this->desde, $this->hasta, null, $this->gerente);
    expect($pdf->ultimaLlamada()['vista'])->toBe('pdf.gastos.relacion')
        ->and($pdf->ultimaLlamada()['html'])->toContain('A Centro')->toContain('$30,656.00')
        ->and($doc->ruta)->toStartWith("empresas/{$this->empresa->uuid}/gastos/relaciones/");
});
