<?php

use App\Dominios\Productos\Acciones\ActualizarVersionBorrador;
use App\Dominios\Productos\Acciones\CrearProducto;
use App\Dominios\Productos\Acciones\CrearVersionBorrador;
use App\Dominios\Productos\Acciones\GuardarConceptoProducto;
use App\Dominios\Productos\Acciones\SolicitarPublicacionVersion;
use App\Dominios\Productos\Enums\EstadoVersion;
use App\Dominios\Productos\Excepciones\ErrorConfiguracionProducto;
use App\Dominios\Productos\Modelos\CargoProducto;
use App\Dominios\Productos\Modelos\SeguroProducto;
use App\Dominios\Productos\Modelos\VersionProducto;
use App\Dominios\Productos\Permisos;
use App\Dominios\Productos\Servicios\ValidadorVersionProducto;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/ApoyoProductos.php';

beforeEach(function () {
    [$this->empresa, $this->usuario, $this->autorizador] = prepararProductos($this);
});

function erroresPublicacion(VersionProducto $v, User $u): array
{
    try {
        publicarVersion($v, $u);
    } catch (ErrorConfiguracionProducto $e) {
        return $e->errores;
    }

    return [];
}

it('un borrador vacío no se publica y reporta cada faltante', function () {
    $p = app(CrearProducto::class)->ejecutar(['clave' => 'VACIO', 'nombre' => 'Vacío', 'tipo' => 'grupal']);
    $v = app(CrearVersionBorrador::class)->ejecutar($p);

    $errores = erroresPublicacion($v, $this->usuario);

    expect($errores)->toHaveKeys(['monto_minimo', 'plazo_minimo', 'frecuencias', 'metodo_amortizacion', 'convencion_dias', 'tasa_base_anual', 'tipo_moratorio', 'orden_prelacion'])
        ->and($v->fresh()->estado)->toBe(EstadoVersion::Borrador);
});

it('rechaza al editar un monto mínimo mayor al máximo', function () {
    [, $v] = productoConBorrador();

    expect(fn () => app(ActualizarVersionBorrador::class)->ejecutar($v, ['monto_minimo' => '30000.00']))
        ->toThrow(ErrorConfiguracionProducto::class);
    expect((string) $v->fresh()->monto_minimo)->toBe('1000.00');
});

it('exige que la prelación incluya todos los conceptos presentes', function () {
    [, $v] = productoConBorrador(['orden_prelacion' => ['interes_ordinario', 'capital']]);
    app(GuardarConceptoProducto::class)->ejecutar($v, new SeguroProducto, [
        'clave' => 'SEG', 'nombre' => 'Seguro', 'aseguradora' => 'X', 'momento' => 'periodico', 'forma_cobro' => 'en_cuotas',
        'tipo_calculo' => 'monto_fijo', 'monto' => '10.00', 'aplica_iva' => true, 'cuenta_contable_concepto' => 'PAS.SEG',
    ]);
    app(GuardarConceptoProducto::class)->ejecutar($v, new CargoProducto, [
        'clave' => 'COB', 'nombre' => 'Gastos de cobranza', 'tipo_concepto' => 'cargo_adicional', 'momento' => 'eventual',
        'forma_cobro' => 'al_evento', 'tipo_calculo' => 'monto_fijo', 'monto' => '150.00', 'aplica_iva' => true, 'cuenta_contable_concepto' => 'ING.COB',
    ]);

    $faltantes = implode(' ', erroresPublicacion($v->fresh(), $this->usuario)['orden_prelacion'] ?? []);

    foreach (['interes_moratorio', 'iva_interes_ordinario', 'iva_interes_moratorio', 'seguro', 'iva_seguro', 'cargo_adicional', 'iva_cargo'] as $concepto) {
        expect($faltantes)->toContain("Falta el concepto {$concepto}");
    }
});

it('detecta inconsistencias: IVA de comisión sin bandera, descuentos que agotan el desembolso, opciones no soportadas por el motor', function () {
    [, $v] = productoConBorrador(['orden_prelacion' => ['iva_interes_moratorio', 'interes_moratorio', 'iva_interes_ordinario', 'interes_ordinario', 'capital', 'comision', 'iva_comision']]);
    $guardar = app(GuardarConceptoProducto::class);
    $guardar->ejecutar($v, new CargoProducto, [
        'clave' => 'APERTURA', 'nombre' => 'Apertura', 'tipo_concepto' => 'comision', 'momento' => 'al_inicio',
        'forma_cobro' => 'descontado_desembolso', 'tipo_calculo' => 'monto_fijo', 'monto' => '1000.00', 'aplica_iva' => true, 'cuenta_contable_concepto' => 'ING.COM',
    ]);
    $guardar->ejecutar($v, new CargoProducto, [
        'clave' => 'PRORRATEADO', 'nombre' => 'Prorrateado', 'tipo_concepto' => 'comision', 'momento' => 'al_inicio',
        'forma_cobro' => 'en_cuotas', 'tipo_calculo' => 'porcentaje_monto', 'tasa' => '0.01', 'aplica_iva' => false, 'cuenta_contable_concepto' => 'ING.COM',
    ]);

    $errores = erroresPublicacion($v->fresh(), $this->usuario);
    $texto = implode(' ', array_merge(...array_values($errores)));

    expect($texto)->toContain('no tiene IVA sobre comisiones')
        ->toContain('desembolso neto sería cero o negativo')
        ->toContain('prorrateado en cuotas aún no soportado');
});

it('rechaza combinaciones inválidas de cargo antes de llegar a la BD', function () {
    [, $v] = productoConBorrador();

    try {
        app(GuardarConceptoProducto::class)->ejecutar($v, new CargoProducto, [
            'clave' => 'X', 'nombre' => 'X', 'tipo_concepto' => 'cargo_inicial', 'momento' => 'periodico',
            'forma_cobro' => 'descontado_desembolso', 'tipo_calculo' => 'por_cuota', 'monto' => '5.00', 'cuenta_contable_concepto' => 'X',
        ]);
        $this->fail('Se esperaba error');
    } catch (ErrorConfiguracionProducto $e) {
        expect($e->errores)->toHaveKeys(['forma_cobro', 'tipo_concepto']);
    }
});

it('autorización dual: requiere solicitud previa, prohíbe que el solicitante publique y la edición anula la solicitud', function () {
    [$p, $v] = productoConBorrador([], ['requiere_autorizacion_dual' => true]);
    $aprobador = User::factory()->create();

    expect(fn () => publicarVersion($v, $aprobador))->toThrow(ErrorConfiguracionProducto::class, 'autorización dual');

    app(SolicitarPublicacionVersion::class)->ejecutar($v, $this->usuario);
    expect(fn () => publicarVersion($v, $this->usuario))->toThrow(AuthorizationException::class);

    // Editar tras la solicitud la invalida.
    app(ActualizarVersionBorrador::class)->ejecutar($v, ['notas' => 'cambio posterior']);
    expect($v->fresh()->publicacion_solicitada_por)->toBeNull();
    expect(fn () => publicarVersion($v, $aprobador))->toThrow(ErrorConfiguracionProducto::class, 'autorización dual');

    app(SolicitarPublicacionVersion::class)->ejecutar($v, $this->usuario);
    publicarVersion($v, $aprobador);

    $v->refresh();
    expect($v->estado)->toBe(EstadoVersion::Publicada)
        ->and($v->aprobada_por)->toBe($aprobador->id)
        ->and($v->publicacion_solicitada_por)->toBe($this->usuario->id);
});

it('API: validar devuelve errores sin publicar y publicar responde 422 con los mismos errores', function () {
    $p = app(CrearProducto::class)->ejecutar(['clave' => 'API1', 'nombre' => 'API', 'tipo' => 'personal']);
    $v = app(CrearVersionBorrador::class)->ejecutar($p);

    $this->postJson("/api/v1/versiones-producto/{$v->uuid}/validar")
        ->assertOk()
        ->assertJsonPath('data.publicable', false)
        ->assertJsonStructure(['data' => ['errores' => ['monto_minimo', 'frecuencias']]]);

    $this->postJson("/api/v1/versiones-producto/{$v->uuid}/publicar")
        ->assertStatus(422)
        ->assertJsonStructure(['message', 'errors' => ['monto_minimo']]);
});

it('API: publicar sin permiso responde 403 y no cambia nada', function () {
    [, $v] = productoConBorrador();
    $this->autorizador->denegados = [Permisos::VERSION_PUBLICAR];

    $this->postJson("/api/v1/versiones-producto/{$v->uuid}/publicar")->assertForbidden();
    expect($v->fresh()->estado)->toBe(EstadoVersion::Borrador);
});

it('API: flujo dual completo con dos usuarios', function () {
    [, $v] = productoConBorrador([], ['requiere_autorizacion_dual' => true]);

    $this->postJson("/api/v1/versiones-producto/{$v->uuid}/solicitar-publicacion")->assertOk()
        ->assertJsonPath('data.publicacion_solicitada', true);
    $this->postJson("/api/v1/versiones-producto/{$v->uuid}/publicar")->assertForbidden();

    Sanctum::actingAs(User::factory()->create());
    $this->postJson("/api/v1/versiones-producto/{$v->uuid}/publicar")->assertOk()
        ->assertJsonPath('data.estado', 'publicada');
});

it('el validador no reporta errores para una configuración completa', function () {
    [, $v] = productoConBorrador();

    expect(app(ValidadorVersionProducto::class)->errores($v->fresh()))->toBe([]);
});
