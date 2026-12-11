<?php

use App\Dominios\Productos\Acciones\ActualizarVersionBorrador;
use App\Dominios\Productos\Acciones\CambiarEstadoProducto;
use App\Dominios\Productos\Acciones\CrearVersionBorrador;
use App\Dominios\Productos\Acciones\EliminarHijoVersion;
use App\Dominios\Productos\Acciones\EliminarVersionBorrador;
use App\Dominios\Productos\Acciones\GuardarConceptoProducto;
use App\Dominios\Productos\Acciones\GuardarReglaTasa;
use App\Dominios\Productos\Acciones\RetirarVersion;
use App\Dominios\Productos\Enums\EstadoProducto;
use App\Dominios\Productos\Enums\EstadoVersion;
use App\Dominios\Productos\Excepciones\ErrorConfiguracionProducto;
use App\Dominios\Productos\Modelos\CargoProducto;
use App\Dominios\Productos\Modelos\SeguroProducto;
use App\Dominios\Productos\Modelos\VersionProducto;
use App\Dominios\Productos\Servicios\ConsultaConfiguracionProducto;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/ApoyoProductos.php';

beforeEach(function () {
    [$this->empresa, $this->usuario] = prepararProductos($this);
});

/**
 * Fotografía exacta en BD de una versión y todos sus hijos.
 *
 * @return array<string, mixed>
 */
function fotografiaVersion(int $versionId): array
{
    $json = fn (string $tabla, string $col) => DB::select("SELECT to_jsonb(t) - 'updated_at' AS j FROM {$tabla} t WHERE {$col} = ? ORDER BY id", [$versionId]);

    return [
        'version' => DB::selectOne("SELECT to_jsonb(v) - 'updated_at' - 'vigente_hasta' AS j FROM versiones_producto v WHERE id = ?", [$versionId])->j,
        'politica' => $json('politicas_producto', 'version_producto_id'),
        'niveles' => $json('niveles_autorizacion_producto', 'version_producto_id'),
        'reglas' => $json('reglas_tasa', 'version_producto_id'),
        'cargos' => $json('cargos_producto', 'version_producto_id'),
        'seguros' => $json('seguros_producto', 'version_producto_id'),
    ];
}

function agregarConceptos(VersionProducto $v): void
{
    app(GuardarConceptoProducto::class)->ejecutar($v, new CargoProducto, [
        'clave' => 'COM_APERTURA', 'nombre' => 'Comisión por apertura', 'tipo_concepto' => 'comision',
        'momento' => 'al_inicio', 'forma_cobro' => 'descontado_desembolso', 'tipo_calculo' => 'porcentaje_monto',
        'tasa' => '0.03', 'aplica_iva' => true, 'cuenta_contable_concepto' => 'ING.COM.APERTURA',
    ]);
    app(GuardarConceptoProducto::class)->ejecutar($v, new SeguroProducto, [
        'clave' => 'SEG_VIDA', 'nombre' => 'Seguro de vida', 'aseguradora' => 'Aseguradora Ejemplo',
        'momento' => 'periodico', 'forma_cobro' => 'en_cuotas', 'tipo_calculo' => 'monto_fijo',
        'monto' => '15.00', 'aplica_iva' => false, 'obligatorio' => true, 'cuenta_contable_concepto' => 'PAS.SEGUROS',
    ]);
    app(ActualizarVersionBorrador::class)->ejecutar($v, [
        'iva_sobre_comisiones' => true,
        'orden_prelacion' => ['iva_interes_moratorio', 'interes_moratorio', 'seguro', 'iva_interes_ordinario', 'interes_ordinario', 'capital'],
        'politicas' => ['edad_minima' => 18, 'edad_maxima' => 70, 'segmentos_permitidos' => ['A', 'B']],
        'niveles_autorizacion' => [
            ['nivel' => 1, 'monto_desde' => '0.00', 'monto_hasta' => '9999.99', 'instancia' => 'gerente_sucursal'],
            ['nivel' => 2, 'monto_desde' => '10000.00', 'monto_hasta' => null, 'instancia' => 'comite', 'aprobaciones_requeridas' => 3],
        ],
    ]);
}

it('publica la primera versión, activa el producto y la deja vigente', function () {
    [$producto, $v] = productoConBorrador();
    publicarVersion($v, $this->usuario);

    $producto->refresh();
    $v->refresh();
    expect($producto->estado)->toBe(EstadoProducto::Activo)
        ->and($producto->version_vigente_id)->toBe($v->id)
        ->and($v->estado)->toBe(EstadoVersion::Publicada)
        ->and($v->vigente_desde)->not->toBeNull()
        ->and($v->vigente_hasta)->toBeNull()
        ->and($v->publicada_por)->toBe($this->usuario->id);

    expect(DB::table('eventos_outbox')->where('tipo', 'productos.version_publicada')->count())->toBe(1)
        ->and(DB::table('bitacoras_auditoria')->where('accion', 'productos.version.publicada')->count())->toBe(1);
});

it('impide modificar una versión publicada desde los servicios', function () {
    [, $v] = productoConBorrador();
    $regla = reglaTasa($v, ['prioridad' => 1, 'monto_minimo' => '1000.00', 'monto_maximo' => '4999.99', 'tasa_anual' => '1.2']);
    agregarConceptos($v);
    publicarVersion($v, $this->usuario);
    $cargo = CargoProducto::query()->where('version_producto_id', $v->id)->firstOrFail();

    $intentos = [
        fn () => app(ActualizarVersionBorrador::class)->ejecutar($v, ['tasa_base_anual' => '0.5']),
        fn () => reglaTasa($v, ['prioridad' => 9, 'tasa_anual' => '0.1']),
        fn () => app(EliminarHijoVersion::class)->ejecutar($regla),
        fn () => app(EliminarHijoVersion::class)->ejecutar($cargo),
        fn () => app(EliminarVersionBorrador::class)->ejecutar($v),
    ];
    foreach ($intentos as $intento) {
        try {
            $intento();
            $this->fail('Se esperaba ErrorConfiguracionProducto');
        } catch (ErrorConfiguracionProducto $e) {
            expect($e->estadoHttp)->toBe(409);
        }
    }

    expect((string) $v->fresh()->tasa_base_anual)->toBe('0.960000000000');
});

it('la base de datos rechaza UPDATE/DELETE/INSERT sobre una versión publicada y sus hijos (SQL directo)', function () {
    [, $v] = productoConBorrador();
    reglaTasa($v, ['prioridad' => 1, 'monto_minimo' => '1000.00', 'monto_maximo' => '4999.99', 'tasa_anual' => '1.2']);
    agregarConceptos($v);
    publicarVersion($v, $this->usuario);

    $sentencias = [
        ['UPDATE versiones_producto SET tasa_base_anual = 0.5 WHERE id = ?', [$v->id]],
        ['UPDATE versiones_producto SET monto_maximo = 99999 WHERE id = ?', [$v->id]],
        ['UPDATE versiones_producto SET estado = \'borrador\' WHERE id = ?', [$v->id]],
        ['DELETE FROM versiones_producto WHERE id = ?', [$v->id]],
        ['UPDATE reglas_tasa SET tasa_anual = 0.01 WHERE version_producto_id = ?', [$v->id]],
        ['DELETE FROM reglas_tasa WHERE version_producto_id = ?', [$v->id]],
        ['INSERT INTO reglas_tasa (uuid, empresa_id, version_producto_id, prioridad, tasa_anual) VALUES (gen_random_uuid(), ?, ?, 50, 0.1)', [$this->empresa->id, $v->id]],
        ['UPDATE cargos_producto SET tasa = 0.5 WHERE version_producto_id = ?', [$v->id]],
        ['UPDATE seguros_producto SET monto = 1 WHERE version_producto_id = ?', [$v->id]],
        ['UPDATE politicas_producto SET edad_minima = 30 WHERE version_producto_id = ?', [$v->id]],
        ['DELETE FROM niveles_autorizacion_producto WHERE version_producto_id = ?', [$v->id]],
    ];

    foreach ($sentencias as [$sql, $params]) {
        try {
            DB::transaction(fn () => DB::statement($sql, $params));
            $this->fail("Se esperaba rechazo de: {$sql}");
        } catch (QueryException $e) {
            expect($e->getMessage())->toContain('inmutable');
        }
    }
});

it('solo permite publicada -> retirada y cerrar la vigencia una vez; una retirada es totalmente inmutable', function () {
    [, $v] = productoConBorrador();
    publicarVersion($v, $this->usuario);

    DB::update("UPDATE versiones_producto SET vigente_hasta = clock_timestamp(), estado = 'retirada', retirada_en = clock_timestamp() WHERE id = ?", [$v->id]);
    expect(VersionProducto::find($v->id)->estado)->toBe(EstadoVersion::Retirada);

    expect(fn () => DB::transaction(fn () => DB::update("UPDATE versiones_producto SET estado = 'publicada' WHERE id = ?", [$v->id])))
        ->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::update("UPDATE versiones_producto SET vigente_hasta = now() + interval '1 day' WHERE id = ?", [$v->id])))
        ->toThrow(QueryException::class);
});

it('publicar una nueva versión no altera la anterior ni sus hijos: solo cierra su vigencia', function () {
    [$producto, $v1] = productoConBorrador();
    reglaTasa($v1, ['nombre' => 'Montos bajos', 'prioridad' => 1, 'monto_minimo' => '1000.00', 'monto_maximo' => '4999.99', 'tasa_anual' => '1.2']);
    agregarConceptos($v1);
    publicarVersion($v1, $this->usuario);

    $antes = fotografiaVersion($v1->id);
    $configAntes = app(ConsultaConfiguracionProducto::class)->configuracion($v1->id);

    // Nueva versión: cambia tasa base, regla, cargos, políticas y niveles.
    $v2 = app(CrearVersionBorrador::class)->ejecutar($producto->fresh());
    app(ActualizarVersionBorrador::class)->ejecutar($v2, [
        'tasa_base_anual' => '0.84',
        'monto_maximo' => '30000.00',
        'politicas' => ['edad_minima' => 21],
        'niveles_autorizacion' => [['nivel' => 1, 'monto_desde' => '0.00', 'monto_hasta' => null, 'instancia' => 'comite']],
    ]);
    $regla2 = $v2->reglasTasa()->firstOrFail();
    app(GuardarReglaTasa::class)->ejecutar($v2, ['tasa_anual' => '1.1'], $regla2);
    $cargo2 = CargoProducto::query()->where('version_producto_id', $v2->id)->firstOrFail();
    app(GuardarConceptoProducto::class)->ejecutar($v2, $cargo2, ['tasa' => '0.025']);
    publicarVersion($v2, $this->usuario);

    // La versión 1 y todos sus hijos quedan idénticos (salvo vigente_hasta).
    expect(fotografiaVersion($v1->id))->toEqual($antes);

    $v1->refresh();
    $v2->refresh();
    expect($v1->estado)->toBe(EstadoVersion::Publicada)
        ->and($v1->vigente_hasta?->toIso8601String('microseconds'))->toBe($v2->vigente_desde?->toIso8601String('microseconds'))
        ->and($producto->fresh()->version_vigente_id)->toBe($v2->id);

    // Un crédito que referencia la versión 1 sigue leyendo exactamente su configuración.
    $configDespues = app(ConsultaConfiguracionProducto::class)->configuracion($v1->id);
    unset($configAntes['version']['vigente_hasta'], $configDespues['version']['vigente_hasta']);
    expect($configDespues)->toEqual($configAntes)
        ->and($configDespues['tasas']['tasa_base_anual'])->toBe('0.960000000000')
        ->and($configDespues['tasas']['reglas'][0]['tasa_anual'])->toBe('1.200000000000')
        ->and($configDespues['cargos'][0]['tasa'])->toBe('0.030000000000');

    // La consulta histórica por instante devuelve la versión correcta.
    $consulta = app(ConsultaConfiguracionProducto::class);
    expect($consulta->versionVigenteEn($producto, $v1->vigente_desde->addMicrosecond())?->id)->toBe($v1->id)
        ->and($consulta->versionVigente($producto->fresh())->id)->toBe($v2->id);
});

it('clonar crea una copia profunda con uuid nuevos sin tocar el origen', function () {
    [$producto, $v1] = productoConBorrador();
    reglaTasa($v1, ['nombre' => 'R1', 'prioridad' => 1, 'monto_minimo' => '1000.00', 'monto_maximo' => '4999.99', 'frecuencias' => ['semanal'], 'segmentos' => ['A'], 'tasa_anual' => '1.2']);
    reglaTasa($v1, ['nombre' => 'R2', 'prioridad' => 1, 'monto_minimo' => '5000.00', 'monto_maximo' => '20000.00', 'tasa_anual' => '0.96']);
    agregarConceptos($v1);
    publicarVersion($v1, $this->usuario);

    $v2 = app(CrearVersionBorrador::class)->ejecutar($producto->fresh(), $v1->fresh());

    expect($v2->numero_version)->toBe(2)
        ->and($v2->estado)->toBe(EstadoVersion::Borrador)
        ->and($v2->version_origen_id)->toBe($v1->id);

    $config1 = app(ConsultaConfiguracionProducto::class)->configuracion($v1->id);
    $config2 = app(ConsultaConfiguracionProducto::class)->configuracion($v2->id);
    $sinIdentidad = function (array $c): array {
        unset($c['version']);
        foreach (['cargos', 'seguros'] as $k) {
            $c[$k] = array_map(fn ($x) => array_diff_key($x, ['uuid' => 1]), $c[$k]);
        }
        $c['tasas']['reglas'] = array_map(fn ($x) => array_diff_key($x, ['uuid' => 1]), $c['tasas']['reglas']);

        return $c;
    };
    expect($sinIdentidad($config2))->toEqual($sinIdentidad($config1));

    // uuid distintos en todos los hijos
    expect(array_intersect(array_column($config1['tasas']['reglas'], 'uuid'), array_column($config2['tasas']['reglas'], 'uuid')))->toBe([])
        ->and($config2['cargos'][0]['uuid'])->not->toBe($config1['cargos'][0]['uuid'])
        ->and(count($config2['politicas']['autorizacion']['niveles']))->toBe(2);

    // Editar el clon no afecta al origen.
    $antes = fotografiaVersion($v1->id);
    app(ActualizarVersionBorrador::class)->ejecutar($v2, ['tasa_base_anual' => '0.5', 'politicas' => ['edad_minima' => 25]]);
    expect(fotografiaVersion($v1->id))->toEqual($antes);
});

it('solo admite un borrador por producto y no clona borradores', function () {
    [$producto, $v1] = productoConBorrador();

    expect(fn () => app(CrearVersionBorrador::class)->ejecutar($producto))
        ->toThrow(ErrorConfiguracionProducto::class, 'ya tiene una versión borrador');

    publicarVersion($v1, $this->usuario);
    $v2 = app(CrearVersionBorrador::class)->ejecutar($producto->fresh());
    app(EliminarVersionBorrador::class)->ejecutar($v2);
    $v3 = app(CrearVersionBorrador::class)->ejecutar($producto->fresh());

    expect(fn () => app(CrearVersionBorrador::class)->ejecutar($producto->fresh(), $v3))->toThrow(ErrorConfiguracionProducto::class);
    expect(VersionProducto::query()->where('id', $v2->id)->exists())->toBeFalse()
        ->and($v3->numero_version)->toBe(2);
});

it('retira versiones reemplazadas pero no la vigente; retirar el producto retira la vigente', function () {
    [$producto, $v1] = productoConBorrador();
    publicarVersion($v1, $this->usuario);

    expect(fn () => app(RetirarVersion::class)->ejecutar($v1, $this->usuario))
        ->toThrow(ErrorConfiguracionProducto::class, 'vigente');

    $v2 = app(CrearVersionBorrador::class)->ejecutar($producto->fresh());
    publicarVersion($v2, $this->usuario);
    app(RetirarVersion::class)->ejecutar($v1, $this->usuario);
    expect($v1->fresh()->estado)->toBe(EstadoVersion::Retirada);

    app(CambiarEstadoProducto::class)->ejecutar($producto->fresh(), EstadoProducto::Retirado, $this->usuario);
    expect($v2->fresh()->estado)->toBe(EstadoVersion::Retirada)
        ->and($v2->fresh()->vigente_hasta)->not->toBeNull()
        ->and($producto->fresh()->estado)->toBe(EstadoProducto::Retirado);

    expect(fn () => app(CrearVersionBorrador::class)->ejecutar($producto->fresh()))->toThrow(ErrorConfiguracionProducto::class);
});
