<?php

use App\Dominios\Productos\Acciones\ActualizarVersionBorrador;
use App\Dominios\Productos\Acciones\CambiarEstadoProducto;
use App\Dominios\Productos\Acciones\GuardarConceptoProducto;
use App\Dominios\Productos\Enums\EstadoProducto;
use App\Dominios\Productos\Modelos\CargoProducto;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Dominios\Productos\Modelos\SeguroProducto;
use App\Dominios\Productos\Modelos\VersionProducto;
use App\Models\User;

require_once __DIR__.'/ApoyoProductos.php';

beforeEach(function () {
    [$this->empresa, $this->usuario] = prepararProductos($this);
});

/**
 * Producto publicado sin IVA (para cifras verificables a mano) con políticas de elegibilidad.
 *
 * @param  array<string, mixed>  $config
 * @return array{0: ProductoCrediticio, 1: VersionProducto}
 */
function productoSimulable(User $usuario, array $config = [], ?callable $antesDePublicar = null): array
{
    [$p, $v] = productoConBorrador(array_merge([
        'iva_tasa' => '0',
        'iva_sobre_interes' => false,
        'iva_sobre_moratorios' => false,
        'orden_prelacion' => ['interes_moratorio', 'interes_ordinario', 'capital'],
        'tasa_base_anual' => '0.12',
    ], $config));
    app(ActualizarVersionBorrador::class)->ejecutar($v, ['politicas' => [
        'edad_minima' => 18, 'edad_maxima' => 70, 'ciclo_minimo' => 1, 'antiguedad_minima_meses' => 6,
        'ingreso_minimo_mensual' => '3000.00', 'segmentos_permitidos' => ['A', 'B'], 'max_exposicion' => '15000.00',
    ]]);
    if ($antesDePublicar !== null) {
        $antesDePublicar($v);
    }
    publicarVersion($v, $usuario);

    return [$p->fresh(), $v->fresh()];
}

it('simula con el motor y devuelve decimales como cadena (cuota nivelada verificable a mano)', function () {
    [$p, $v] = productoSimulable($this->usuario);

    // 10,000 a 12 meses, 12 % anual => i = 1 % mensual.
    // Cuota = 10000 × 0.01 / (1 − 1.01^−12) = 888.4878867… => 888.49 (HalfUp). Interés 1ª cuota = 100.00.
    $r = $this->postJson("/api/v1/productos/{$p->uuid}/simular", [
        'monto' => '10000.00', 'plazo' => 12, 'frecuencia' => 'mensual', 'fecha_desembolso' => '2026-01-15',
    ])->assertOk()->json('data');

    expect($r['version_uuid'])->toBe($v->uuid)
        ->and($r['regla_tasa_aplicada'])->toBe('base')
        ->and($r['tasa_anual'])->toBe('0.120000000000')
        ->and($r['tasa_moratoria_anual'])->toBe('0.180000000000') // factor 1.5 × 0.12
        ->and($r['tabla']['cuota_nivelada'])->toBe('888.49')
        ->and($r['tabla']['cuotas'])->toHaveCount(12)
        ->and($r['tabla']['cuotas'][0]['interes'])->toBe('100.00')
        ->and($r['tabla']['cuotas'][0]['fecha_vencimiento'])->toBe('2026-02-15')
        ->and($r['tabla']['totales']['capital'])->toBe('10000.00')
        ->and($r['tabla']['cuotas'][11]['saldo_final'])->toBe('0.00');

    array_walk_recursive($r, function ($valor) {
        expect(is_float($valor))->toBeFalse();
    });
});

it('aplica la regla según límites INCLUSIVOS de monto (4,999.99 / 5,000.00 / 20,000.00)', function () {
    $reglas = [];
    [$p] = productoSimulable($this->usuario, ['tasa_base_anual' => '0.5', 'monto_maximo' => '20000.00'], function ($v) use (&$reglas) {
        $reglas['bajo'] = reglaTasa($v, ['prioridad' => 1, 'monto_minimo' => '1000.00', 'monto_maximo' => '4999.99', 'tasa_anual' => '1.20'])->uuid;
        $reglas['alto'] = reglaTasa($v, ['prioridad' => 1, 'monto_minimo' => '5000.00', 'monto_maximo' => '20000.00', 'tasa_anual' => '0.96'])->uuid;
    });
    $simular = fn (string $monto) => $this->postJson("/api/v1/productos/{$p->uuid}/simular", [
        'monto' => $monto, 'plazo' => 10, 'frecuencia' => 'semanal', 'fecha_desembolso' => '2026-01-15',
    ])->assertOk()->json('data');

    expect($simular('1000.00')['regla_tasa_aplicada'])->toBe($reglas['bajo'])
        ->and($simular('4999.99')['tasa_anual'])->toBe('1.200000000000')
        ->and($simular('5000.00')['regla_tasa_aplicada'])->toBe($reglas['alto'])
        ->and($simular('5000.00')['tasa_anual'])->toBe('0.960000000000')
        ->and($simular('15000.00')['regla_tasa_aplicada'])->toBe($reglas['alto']);
});

it('aplica límites inclusivos de plazo y respeta la prioridad', function () {
    $reglas = [];
    [$p] = productoSimulable($this->usuario, ['tasa_base_anual' => '0.5'], function ($v) use (&$reglas) {
        $reglas['corto'] = reglaTasa($v, ['prioridad' => 2, 'plazo_minimo' => 4, 'plazo_maximo' => 12, 'tasa_anual' => '1.10'])->uuid;
        $reglas['largo'] = reglaTasa($v, ['prioridad' => 2, 'plazo_minimo' => 13, 'plazo_maximo' => 52, 'tasa_anual' => '0.90'])->uuid;
        $reglas['vip'] = reglaTasa($v, ['prioridad' => 1, 'segmentos' => ['A'], 'tasa_anual' => '0.70'])->uuid;
    });
    $simular = fn (int $plazo, ?string $segmento = null) => $this->postJson("/api/v1/productos/{$p->uuid}/simular", [
        'monto' => '2000.00', 'plazo' => $plazo, 'frecuencia' => 'semanal', 'fecha_desembolso' => '2026-01-15',
        'cliente' => array_filter(['segmento' => $segmento]),
    ])->assertOk()->json('data.regla_tasa_aplicada');

    expect($simular(12))->toBe($reglas['corto'])
        ->and($simular(13))->toBe($reglas['largo'])
        ->and($simular(52))->toBe($reglas['largo'])
        ->and($simular(12, 'A'))->toBe($reglas['vip'])
        ->and($simular(12, 'B'))->toBe($reglas['corto']);
});

it('rechaza montos, plazos, frecuencias y gracia fuera de la versión vigente', function (array $cuerpo, string $campo) {
    [$p] = productoSimulable($this->usuario);

    $this->postJson("/api/v1/productos/{$p->uuid}/simular", array_merge(['monto' => '5000.00', 'plazo' => 10, 'frecuencia' => 'semanal'], $cuerpo))
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => [$campo]]);
})->with([
    'monto bajo mínimo' => [['monto' => '999.99'], 'monto'],
    'monto sobre máximo' => [['monto' => '20000.01'], 'monto'],
    'monto sobre exposición máxima' => [['monto' => '15000.01'], 'monto'],
    'plazo bajo mínimo' => [['plazo' => 3], 'plazo'],
    'plazo sobre máximo' => [['plazo' => 53], 'plazo'],
    'frecuencia no permitida' => [['frecuencia' => 'diaria'], 'frecuencia'],
    'gracia no permitida' => [['periodos_gracia' => 1], 'periodos_gracia'],
    'primer pago antes del desembolso' => [['fecha_desembolso' => '2026-01-15', 'fecha_primer_pago' => '2026-01-10'], 'fecha_primer_pago'],
    'monto float' => [['monto' => 5000.5], 'monto'],
]);

it('valida la elegibilidad con los datos del cliente proporcionados', function (array $cliente, string $campo) {
    [$p] = productoSimulable($this->usuario);

    $this->postJson("/api/v1/productos/{$p->uuid}/simular", ['monto' => '5000.00', 'plazo' => 10, 'frecuencia' => 'semanal', 'cliente' => $cliente])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => [$campo]]);
})->with([
    'menor de edad mínima' => [['edad' => 17], 'cliente.edad'],
    'mayor de edad máxima' => [['edad' => 71], 'cliente.edad'],
    'segmento no elegible' => [['segmento' => 'C'], 'cliente.segmento'],
    'ingreso insuficiente' => [['ingreso_mensual' => '2999.99'], 'cliente.ingreso_mensual'],
    'antigüedad insuficiente' => [['antiguedad_meses' => 5], 'cliente.antiguedad_meses'],
]);

it('acepta un cliente elegible en los límites exactos', function () {
    [$p] = productoSimulable($this->usuario);

    $this->postJson("/api/v1/productos/{$p->uuid}/simular", [
        'monto' => '15000.00', 'plazo' => 52, 'frecuencia' => 'semanal',
        'cliente' => ['edad' => 70, 'segmento' => 'B', 'ingreso_mensual' => '3000.00', 'antiguedad_meses' => 6, 'ciclo' => 1],
    ])->assertOk();
});

it('no simula productos suspendidos o sin versión vigente', function () {
    [$p] = productoSimulable($this->usuario);
    app(CambiarEstadoProducto::class)->ejecutar($p, EstadoProducto::Suspendido, $this->usuario);

    $this->postJson("/api/v1/productos/{$p->uuid}/simular", ['monto' => '5000.00', 'plazo' => 10, 'frecuencia' => 'semanal'])->assertStatus(409);

    [$borrador] = productoConBorrador();
    $this->postJson("/api/v1/productos/{$borrador->uuid}/simular", ['monto' => '5000.00', 'plazo' => 10, 'frecuencia' => 'semanal'])->assertStatus(409);
});

it('incluye cargos y seguros configurados en la tabla del motor', function () {
    [$p] = productoSimulable($this->usuario, [
        'orden_prelacion' => ['interes_moratorio', 'seguro', 'comision', 'interes_ordinario', 'capital'],
    ], function ($v) {
        $g = app(GuardarConceptoProducto::class);
        $g->ejecutar($v, new CargoProducto, [
            'clave' => 'APERTURA', 'nombre' => 'Comisión por apertura', 'tipo_concepto' => 'comision', 'momento' => 'al_inicio',
            'forma_cobro' => 'descontado_desembolso', 'tipo_calculo' => 'porcentaje_monto', 'tasa' => '0.02', 'cuenta_contable_concepto' => 'ING.COM',
        ]);
        $g->ejecutar($v, new SeguroProducto, [
            'clave' => 'VIDA', 'nombre' => 'Vida', 'aseguradora' => 'X', 'momento' => 'periodico', 'forma_cobro' => 'en_cuotas',
            'tipo_calculo' => 'monto_fijo', 'monto' => '10.00', 'cuenta_contable_concepto' => 'PAS.SEG',
        ]);
    });

    $t = $this->postJson("/api/v1/productos/{$p->uuid}/simular", [
        'monto' => '10000.00', 'plazo' => 12, 'frecuencia' => 'mensual', 'fecha_desembolso' => '2026-01-15',
    ])->assertOk()->json('data.tabla');

    // 2 % de 10,000 = 200.00 descontado => desembolso neto 9,800.00; seguro 10.00 por cuota.
    expect($t['cargos_iniciales'][0]['monto'])->toBe('200.00')
        ->and($t['desembolso_neto'])->toBe('9800.00')
        ->and($t['cuotas'][0]['conceptos'][0]['codigo'])->toBe('VIDA')
        ->and($t['cuotas'][0]['conceptos'][0]['monto'])->toBe('10.00')
        ->and($t['cuotas'][0]['total'])->toBe('898.49');
});
