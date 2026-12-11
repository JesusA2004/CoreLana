<?php

use App\Dominios\Productos\Acciones\GuardarReglaTasa;
use App\Dominios\Productos\Excepciones\ErrorConfiguracionProducto;
use App\Dominios\Productos\Modelos\ReglaTasa;
use App\Dominios\Productos\Modelos\VersionProducto;
use App\Dominios\Productos\Servicios\ValidadorVersionProducto;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/ApoyoProductos.php';

beforeEach(function () {
    [$this->empresa, $this->usuario] = prepararProductos($this);
    [$this->producto, $this->version] = productoConBorrador();
});

function erroresDeRegla(VersionProducto $v, array $datos): array
{
    try {
        reglaTasa($v, $datos);
    } catch (ErrorConfiguracionProducto $e) {
        return $e->errores;
    }

    return [];
}

it('acepta rangos contiguos con la misma prioridad (1,000.00–4,999.99 y 5,000.00–20,000.00)', function () {
    reglaTasa($this->version, ['prioridad' => 1, 'monto_minimo' => '1000.00', 'monto_maximo' => '4999.99', 'tasa_anual' => '1.20']);
    reglaTasa($this->version, ['prioridad' => 1, 'monto_minimo' => '5000.00', 'monto_maximo' => '20000.00', 'tasa_anual' => '0.96']);

    expect(ReglaTasa::query()->where('version_producto_id', $this->version->id)->count())->toBe(2);
});

it('rechaza reglas de la misma prioridad que comparten un extremo (rangos inclusivos)', function () {
    reglaTasa($this->version, ['prioridad' => 1, 'monto_minimo' => '1000.00', 'monto_maximo' => '5000.00', 'tasa_anual' => '1.20']);

    $errores = erroresDeRegla($this->version, ['prioridad' => 1, 'monto_minimo' => '5000.00', 'monto_maximo' => '20000.00', 'tasa_anual' => '0.96']);

    expect($errores)->toHaveKey('prioridad')
        ->and($errores['prioridad'][0])->toContain('se traslapa');
});

it('permite el mismo rango con distinta prioridad o en dimensiones disjuntas', function () {
    reglaTasa($this->version, ['prioridad' => 1, 'monto_minimo' => '1000.00', 'monto_maximo' => '20000.00', 'frecuencias' => ['semanal'], 'tasa_anual' => '1.20']);
    // misma prioridad, otra frecuencia: disjunta
    reglaTasa($this->version, ['prioridad' => 1, 'monto_minimo' => '1000.00', 'monto_maximo' => '20000.00', 'frecuencias' => ['mensual'], 'tasa_anual' => '0.90']);
    // misma prioridad, plazos disjuntos
    reglaTasa($this->version, ['prioridad' => 1, 'frecuencias' => ['quincenal'], 'plazo_minimo' => 4, 'plazo_maximo' => 12, 'tasa_anual' => '1.00']);
    reglaTasa($this->version, ['prioridad' => 1, 'frecuencias' => ['quincenal'], 'plazo_minimo' => 13, 'plazo_maximo' => 24, 'tasa_anual' => '0.95']);
    // distinta prioridad: puede traslapar (gana la menor)
    reglaTasa($this->version, ['prioridad' => 2, 'tasa_anual' => '0.80']);

    expect(ReglaTasa::query()->where('version_producto_id', $this->version->id)->count())->toBe(5);
});

it('una lista NULL (todas) traslapa con cualquier lista; las vigencias disjuntas no traslapan', function () {
    reglaTasa($this->version, ['prioridad' => 3, 'segmentos' => ['A'], 'tasa_anual' => '1.00']);
    expect(erroresDeRegla($this->version, ['prioridad' => 3, 'tasa_anual' => '0.90']))->toHaveKey('prioridad');

    reglaTasa($this->version, ['prioridad' => 4, 'vigente_desde' => '2026-01-01', 'vigente_hasta' => '2026-06-30', 'tasa_anual' => '1.00']);
    reglaTasa($this->version, ['prioridad' => 4, 'vigente_desde' => '2026-07-01', 'tasa_anual' => '0.90']);
    expect(erroresDeRegla($this->version, ['prioridad' => 4, 'vigente_desde' => '2026-06-30', 'vigente_hasta' => '2026-06-30', 'tasa_anual' => '0.70']))->toHaveKey('prioridad');
});

it('al modificar una regla no se compara consigo misma y sí detecta el nuevo traslape', function () {
    $a = reglaTasa($this->version, ['prioridad' => 1, 'monto_minimo' => '1000.00', 'monto_maximo' => '4999.99', 'tasa_anual' => '1.20']);
    reglaTasa($this->version, ['prioridad' => 1, 'monto_minimo' => '5000.00', 'monto_maximo' => '20000.00', 'tasa_anual' => '0.96']);

    app(GuardarReglaTasa::class)->ejecutar($this->version, ['tasa_anual' => '1.10'], $a);
    expect((string) $a->fresh()->tasa_anual)->toBe('1.100000000000');

    expect(fn () => app(GuardarReglaTasa::class)->ejecutar($this->version, ['monto_maximo' => '5000.00'], $a->fresh()))
        ->toThrow(ErrorConfiguracionProducto::class);
});

it('rechaza rangos invertidos en PHP y la BD los rechaza por CHECK', function () {
    expect(erroresDeRegla($this->version, ['prioridad' => 5, 'monto_minimo' => '5000.00', 'monto_maximo' => '1000.00', 'tasa_anual' => '1']))->toHaveKey('monto_minimo')
        ->and(erroresDeRegla($this->version, ['prioridad' => 5, 'plazo_minimo' => 10, 'plazo_maximo' => 4, 'tasa_anual' => '1']))->toHaveKey('plazo_minimo');

    expect(fn () => DB::transaction(fn () => DB::insert(
        'INSERT INTO reglas_tasa (uuid, empresa_id, version_producto_id, prioridad, monto_minimo, monto_maximo, tasa_anual) VALUES (gen_random_uuid(), ?, ?, 1, 10, 5, 0.1)',
        [$this->empresa->id, $this->version->id],
    )))->toThrow(QueryException::class, 'reglas_tasa_rangos_chk');
});

it('la validación de publicación detecta reglas inalcanzables o con frecuencias no permitidas', function () {
    reglaTasa($this->version, ['nombre' => 'Fuera', 'prioridad' => 1, 'monto_minimo' => '50000.00', 'tasa_anual' => '0.5']);
    reglaTasa($this->version, ['nombre' => 'Diaria', 'prioridad' => 2, 'frecuencias' => ['diaria'], 'tasa_anual' => '0.5']);

    $errores = app(ValidadorVersionProducto::class)->errores($this->version->fresh());

    expect(implode(' ', $errores['reglas_tasa']))->toContain('Fuera no es alcanzable')
        ->toContain('Diaria usa frecuencias no permitidas');
});
