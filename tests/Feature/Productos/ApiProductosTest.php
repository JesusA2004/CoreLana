<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Productos\Acciones\GuardarCalendarioOperativo;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Dominios\Productos\Permisos;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/ApoyoProductos.php';

beforeEach(function () {
    [$this->empresa, $this->usuario, $this->autorizador] = prepararProductos($this);
});

/**
 * Busca recursivamente claves 'id' (identificadores internos) en una respuesta.
 */
function contieneIdInterno(mixed $datos): bool
{
    if (! is_array($datos)) {
        return false;
    }
    foreach ($datos as $clave => $valor) {
        if ($clave === 'id' || (is_string($clave) && str_ends_with($clave, '_id')) || contieneIdInterno($valor)) {
            return true;
        }
    }

    return false;
}

it('flujo completo por API: producto, borrador, parámetros, reglas, cargos, seguros y publicación', function () {
    $producto = $this->postJson('/api/v1/productos', [
        'clave' => 'MICRO-SEM', 'nombre' => 'Microcrédito semanal', 'tipo' => 'microcredito',
    ])->assertCreated()->assertJsonPath('data.estado', 'borrador')->json('data');

    $version = $this->postJson("/api/v1/productos/{$producto['uuid']}/versiones")
        ->assertCreated()->assertJsonPath('data.numero_version', 1)->json('data');

    $this->patchJson("/api/v1/versiones-producto/{$version['uuid']}", [
        ...configuracionValidaProducto(),
        'iva_sobre_comisiones' => true,
        'orden_prelacion' => ['iva_interes_moratorio', 'interes_moratorio', 'iva_comision', 'comision', 'seguro', 'iva_interes_ordinario', 'interes_ordinario', 'capital'],
        'politicas' => ['edad_minima' => 18, 'edad_maxima' => 70, 'max_exposicion' => '50000.00', 'renovacion_permitida' => true, 'renovacion_porcentaje_pagado_minimo' => '0.8'],
    ])->assertOk()
        ->assertJsonPath('data.configuracion.montos.minimo', '1000.00')
        ->assertJsonPath('data.configuracion.tasas.tasa_base_anual', '0.960000000000')
        ->assertJsonPath('data.configuracion.politicas.limites_cliente.max_exposicion', '50000.00');

    $this->postJson("/api/v1/versiones-producto/{$version['uuid']}/reglas-tasa", [
        'nombre' => 'Montos bajos', 'prioridad' => 1, 'monto_minimo' => '1000.00', 'monto_maximo' => '4999.99', 'tasa_anual' => '1.20',
    ])->assertCreated()->assertJsonPath('data.tasa_anual', '1.200000000000');
    $this->postJson("/api/v1/versiones-producto/{$version['uuid']}/reglas-tasa", [
        'nombre' => 'Montos altos', 'prioridad' => 1, 'monto_minimo' => '4000.00', 'monto_maximo' => '20000.00', 'tasa_anual' => '0.96',
    ])->assertStatus(422)->assertJsonStructure(['errors' => ['prioridad']]);

    $cargo = $this->postJson("/api/v1/versiones-producto/{$version['uuid']}/cargos", [
        'clave' => 'COM_APERTURA', 'nombre' => 'Comisión por apertura', 'tipo_concepto' => 'comision', 'momento' => 'periodico',
        'forma_cobro' => 'en_cuotas', 'tipo_calculo' => 'porcentaje_monto', 'tasa' => '0.005', 'aplica_iva' => true, 'cuenta_contable_concepto' => 'ING.COM',
    ])->assertCreated()->assertJsonPath('data.tasa', '0.005000000000')->json('data');
    $this->patchJson("/api/v1/cargos-producto/{$cargo['uuid']}", ['tasa' => '0.004'])->assertOk()->assertJsonPath('data.tasa', '0.004000000000');

    $this->postJson("/api/v1/versiones-producto/{$version['uuid']}/seguros", [
        'clave' => 'VIDA', 'nombre' => 'Seguro de vida', 'aseguradora' => 'Aseguradora X', 'momento' => 'periodico',
        'forma_cobro' => 'en_cuotas', 'tipo_calculo' => 'monto_fijo', 'monto' => '12.50', 'obligatorio' => true, 'cuenta_contable_concepto' => 'PAS.SEG',
    ])->assertCreated()->assertJsonPath('data.monto', '12.50')->assertJsonPath('data.aseguradora', 'Aseguradora X');

    $publicada = $this->postJson("/api/v1/versiones-producto/{$version['uuid']}/publicar")
        ->assertOk()->assertJsonPath('data.estado', 'publicada')->json();
    expect(contieneIdInterno($publicada))->toBeFalse();

    $this->getJson("/api/v1/productos/{$producto['uuid']}")
        ->assertOk()
        ->assertJsonPath('data.estado', 'activo')
        ->assertJsonPath('data.version_vigente.uuid', $version['uuid']);

    // Exportación (permiso propio + auditada)
    $this->getJson("/api/v1/versiones-producto/{$version['uuid']}/exportar")
        ->assertOk()->assertHeader('Content-Disposition')
        ->assertJsonPath('data.cargos.0.clave', 'COM_APERTURA');
    expect(DB::table('bitacoras_auditoria')->where('accion', 'productos.version.exportada')->count())->toBe(1);

    // Edición posterior a la publicación: 409
    $this->patchJson("/api/v1/versiones-producto/{$version['uuid']}", ['tasa_base_anual' => '0.5'])->assertStatus(409);
    $this->patchJson("/api/v1/cargos-producto/{$cargo['uuid']}", ['tasa' => '0.001'])->assertStatus(409);
    $this->deleteJson("/api/v1/versiones-producto/{$version['uuid']}")->assertStatus(409);
});

it('rechaza números JSON (float o entero) en cantidades financieras', function (string $ruta, array $cuerpo, string $campo) {
    [, $v] = productoConBorrador();
    $ruta = str_replace('{version}', $v->uuid, $ruta);

    $this->json(str_starts_with($ruta, 'PATCH ') ? 'PATCH' : 'POST', '/api/v1/'.preg_replace('/^(PATCH|POST) /', '', $ruta), $cuerpo)
        ->assertStatus(422)
        ->assertJsonValidationErrors([$campo]);
})->with([
    'monto float' => ['PATCH versiones-producto/{version}', ['monto_minimo' => 1000.5], 'monto_minimo'],
    'monto entero' => ['PATCH versiones-producto/{version}', ['monto_maximo' => 20000], 'monto_maximo'],
    'tasa float' => ['PATCH versiones-producto/{version}', ['tasa_base_anual' => 0.96], 'tasa_base_anual'],
    'iva float' => ['PATCH versiones-producto/{version}', ['iva_tasa' => 0.16], 'iva_tasa'],
    'regla tasa float' => ['POST versiones-producto/{version}/reglas-tasa', ['prioridad' => 1, 'tasa_anual' => 1.2], 'tasa_anual'],
    'regla monto float' => ['POST versiones-producto/{version}/reglas-tasa', ['prioridad' => 1, 'tasa_anual' => '1.2', 'monto_minimo' => 999.99], 'monto_minimo'],
    'política float' => ['PATCH versiones-producto/{version}', ['politicas' => ['max_exposicion' => 1.5]], 'politicas.max_exposicion'],
    'decimales de más' => ['PATCH versiones-producto/{version}', ['monto_minimo' => '1000.001'], 'monto_minimo'],
    'plazo como cadena' => ['PATCH versiones-producto/{version}', ['plazo_minimo' => '4'], 'plazo_minimo'],
]);

it('no habilita productos revolventes', function () {
    $this->postJson('/api/v1/productos', ['clave' => 'REV', 'nombre' => 'Revolvente', 'tipo' => 'revolvente'])
        ->assertStatus(422)->assertJsonPath('errors.tipo.0', fn ($m) => str_contains($m, 'revolvente'));
});

it('valida clave única por empresa pero permite la misma clave en otra empresa', function () {
    $this->postJson('/api/v1/productos', ['clave' => 'DUP', 'nombre' => 'A', 'tipo' => 'personal'])->assertCreated();
    $this->postJson('/api/v1/productos', ['clave' => 'DUP', 'nombre' => 'B', 'tipo' => 'personal'])->assertStatus(422);

    $otra = Empresa::factory()->create();
    app(ContextoEmpresa::class)->establecer($otra->id);
    $this->postJson('/api/v1/productos', ['clave' => 'DUP', 'nombre' => 'C', 'tipo' => 'personal'])->assertCreated();
});

it('aísla por empresa: no lista ni encuentra productos, versiones, reglas ni calendarios de otra empresa', function () {
    [$propio, $vPropia] = productoConBorrador();

    $otra = Empresa::factory()->create();
    $ajeno = app(ContextoEmpresa::class)->ejecutarEn($otra->id, function () {
        [$p, $v] = productoConBorrador();
        $r = reglaTasa($v, ['prioridad' => 1, 'tasa_anual' => '1']);
        $c = app(GuardarCalendarioOperativo::class)->ejecutar(['clave' => 'GEN', 'nombre' => 'General']);

        return ['producto' => $p->uuid, 'version' => $v->uuid, 'regla' => $r->uuid, 'calendario' => $c->uuid];
    });

    $lista = $this->getJson('/api/v1/productos')->assertOk()->json('data');
    expect(array_column($lista, 'uuid'))->toBe([$propio->uuid]);

    $this->getJson("/api/v1/productos/{$ajeno['producto']}")->assertNotFound();
    $this->getJson("/api/v1/versiones-producto/{$ajeno['version']}")->assertNotFound();
    $this->patchJson("/api/v1/versiones-producto/{$ajeno['version']}", ['notas' => 'x'])->assertNotFound();
    $this->patchJson("/api/v1/reglas-tasa/{$ajeno['regla']}", ['tasa_anual' => '0.1'])->assertNotFound();
    $this->getJson("/api/v1/calendarios-operativos/{$ajeno['calendario']}")->assertNotFound();
    $this->patchJson("/api/v1/versiones-producto/{$vPropia->uuid}", ['calendario_operativo' => $ajeno['calendario']])->assertStatus(422);
    $this->postJson("/api/v1/productos/{$ajeno['producto']}/simular", ['monto' => '1000.00', 'plazo' => 4, 'frecuencia' => 'semanal'])->assertNotFound();

    // La BD también impide mezclar empresas (FK compuesta version/empresa).
    expect(fn () => DB::transaction(fn () => DB::insert(
        'INSERT INTO reglas_tasa (uuid, empresa_id, version_producto_id, prioridad, tasa_anual) VALUES (gen_random_uuid(), ?, ?, 1, 0.1)',
        [$otra->id, $vPropia->id],
    )))->toThrow(QueryException::class);
});

it('deniega cada acción sin su permiso (403) sin efectos', function (string $permiso, string $metodo, string $ruta, array $cuerpo) {
    [$p, $v] = productoConBorrador();
    $regla = reglaTasa($v, ['prioridad' => 1, 'tasa_anual' => '1']);
    $this->autorizador->denegados = [$permiso];
    $ruta = str_replace(['{producto}', '{version}', '{regla}'], [$p->uuid, $v->uuid, $regla->uuid], $ruta);

    $antes = DB::table('bitacoras_auditoria')->count();
    $this->json($metodo, "/api/v1/{$ruta}", $cuerpo)->assertForbidden();
    expect(DB::table('bitacoras_auditoria')->count())->toBe($antes);
})->with([
    'ver productos' => [Permisos::PRODUCTO_VER, 'GET', 'productos', []],
    'ver producto' => [Permisos::PRODUCTO_VER, 'GET', 'productos/{producto}', []],
    'crear producto' => [Permisos::PRODUCTO_CREAR, 'POST', 'productos', ['clave' => 'X', 'nombre' => 'X', 'tipo' => 'personal']],
    'editar producto' => [Permisos::PRODUCTO_EDITAR, 'PATCH', 'productos/{producto}', ['nombre' => 'Y']],
    'retirar producto' => [Permisos::PRODUCTO_RETIRAR, 'POST', 'productos/{producto}/retirar', []],
    'ver versión' => [Permisos::VERSION_VER, 'GET', 'versiones-producto/{version}', []],
    'editar borrador' => [Permisos::VERSION_EDITAR_BORRADOR, 'PATCH', 'versiones-producto/{version}', ['notas' => 'x']],
    'regla (editar borrador)' => [Permisos::VERSION_EDITAR_BORRADOR, 'POST', 'versiones-producto/{version}/reglas-tasa', ['prioridad' => 2, 'tasa_anual' => '1']],
    'eliminar regla' => [Permisos::VERSION_EDITAR_BORRADOR, 'DELETE', 'reglas-tasa/{regla}', []],
    'eliminar borrador' => [Permisos::VERSION_ELIMINAR_BORRADOR, 'DELETE', 'versiones-producto/{version}', []],
    'validar' => [Permisos::VERSION_VALIDAR, 'POST', 'versiones-producto/{version}/validar', []],
    'solicitar publicación' => [Permisos::VERSION_SOLICITAR_PUBLICACION, 'POST', 'versiones-producto/{version}/solicitar-publicacion', []],
    'publicar' => [Permisos::VERSION_PUBLICAR, 'POST', 'versiones-producto/{version}/publicar', []],
    'exportar' => [Permisos::PRODUCTO_EXPORTAR, 'GET', 'versiones-producto/{version}/exportar', []],
    'simular' => [Permisos::SIMULACION_SIMULAR, 'POST', 'productos/{producto}/simular', ['monto' => '1000.00', 'plazo' => 4, 'frecuencia' => 'semanal']],
    'ver calendarios' => [Permisos::CALENDARIO_VER, 'GET', 'calendarios-operativos', []],
    'gestionar calendarios' => [Permisos::CALENDARIO_GESTIONAR, 'POST', 'calendarios-operativos', ['clave' => 'C', 'nombre' => 'C']],
]);

it('pagina por cursor sin exponer ids internos', function () {
    foreach (range(1, 5) as $i) {
        $this->postJson('/api/v1/productos', ['clave' => "P{$i}", 'nombre' => "Producto {$i}", 'tipo' => 'personal'])->assertCreated();
    }

    $pagina1 = $this->getJson('/api/v1/productos?por_pagina=2')->assertOk();
    $cursor = $pagina1->json('meta.next_cursor');
    expect($pagina1->json('data'))->toHaveCount(2)
        ->and($cursor)->not->toBeNull()
        ->and(base64_decode(strtr($cursor, '-_', '+/')))->not->toContain('"id"')
        ->and(contieneIdInterno($pagina1->json('data')))->toBeFalse();

    $pagina2 = $this->getJson('/api/v1/productos?por_pagina=2&cursor='.$cursor)->assertOk();
    $pagina3 = $this->getJson('/api/v1/productos?por_pagina=2&cursor='.$pagina2->json('meta.next_cursor'))->assertOk();
    $todos = array_merge(...array_map(fn ($r) => array_column($r->json('data'), 'uuid'), [$pagina1, $pagina2, $pagina3]));

    expect($todos)->toHaveCount(5)->and(array_unique($todos))->toHaveCount(5)
        ->and(ProductoCrediticio::query()->count())->toBe(5);
});

it('suspende y reactiva un producto activo; no permite activar un borrador manualmente', function () {
    [$p, $v] = productoConBorrador();
    $this->postJson("/api/v1/productos/{$p->uuid}/reactivar")->assertStatus(409);
    publicarVersion($v, $this->usuario);

    $this->postJson("/api/v1/productos/{$p->uuid}/suspender", ['motivo' => 'Revisión de tasas'])->assertOk()->assertJsonPath('data.estado', 'suspendido');
    $this->postJson("/api/v1/productos/{$p->uuid}/reactivar")->assertOk()->assertJsonPath('data.estado', 'activo');
    $this->patchJson("/api/v1/productos/{$p->uuid}", ['clave' => 'OTRA'])->assertStatus(422);
    $this->patchJson("/api/v1/productos/{$p->uuid}", ['nombre' => 'Nuevo nombre'])->assertOk()->assertJsonPath('data.nombre', 'Nuevo nombre');
});
