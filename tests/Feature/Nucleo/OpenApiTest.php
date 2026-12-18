<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Pagos\Permisos as PermisosPagos;
use App\Models\User;
use App\Nucleo\Api\OpenApi\GeneradorOpenApi;
use App\Nucleo\Api\Salud\ControladorSaludApi;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
| Generador OpenAPI (corelana:api:openapi) y salud operativa (/api/v1/salud).
| Los valores esperados se escriben a mano a partir de routes/api/v1/*.php y de las reglas de
| cada controlador, no se derivan del propio generador.
*/

function documentoOpenApi(): array
{
    static $documento = null;

    return $documento ??= json_decode(
        json_encode(app(GeneradorOpenApi::class)->generar(), JSON_THROW_ON_ERROR),
        true,
        flags: JSON_THROW_ON_ERROR,
    );
}

it('genera un documento OpenAPI 3.1 con seguridad Sanctum y componentes comunes', function () {
    $doc = documentoOpenApi();

    expect($doc['openapi'])->toBe('3.1.0')
        ->and($doc['components']['securitySchemes']['bearerAuth'])->toMatchArray(['type' => 'http', 'scheme' => 'bearer'])
        ->and($doc['components']['parameters']['IdempotencyKey'])->toMatchArray(['name' => 'Idempotency-Key', 'in' => 'header', 'required' => true])
        ->and($doc['paths'])->toHaveKey('/api/v1/pagos/caja')
        ->and(array_keys($doc['paths']))->each->toStartWith('/api/v1');
});

it('documenta POST /pagos/caja: permiso, Idempotency-Key, monto como cadena decimal y requeridos', function () {
    $op = documentoOpenApi()['paths']['/api/v1/pagos/caja']['post'];
    $esquema = $op['requestBody']['content']['application/json']['schema'];

    expect($op['operationId'])->toBe('pagos.caja')
        ->and($op['x-permiso'])->toBe(PermisosPagos::PAGO_REGISTRAR_CAJA)
        ->and($op['x-idempotente'])->toBeTrue()
        ->and($op['parameters'])->toContain(['$ref' => '#/components/parameters/IdempotencyKey'])
        ->and($op['security'])->toBe([['bearerAuth' => []]])
        ->and($esquema['required'])->toEqualCanonicalizing(['credito_uuid', 'monto'])
        ->and($esquema['properties']['monto'])->toMatchArray(['type' => 'string', 'format' => 'decimal'])
        ->and($esquema['properties']['credito_uuid'])->toMatchArray(['type' => 'string', 'format' => 'uuid'])
        ->and($esquema['properties']['fecha_valor'])->toMatchArray(['type' => ['string', 'null'], 'format' => 'date'])
        // Rule::enum(EstrategiaExcedente::class) => valores del enum (+ null por nullable).
        ->and($esquema['properties']['estrategia_excedente']['enum'])->toContain('pago_adelantado', 'saldo_a_favor', null);
});

it('documenta GET /pagos/{pago} con parámetro uuid y sin Idempotency-Key', function () {
    $op = documentoOpenApi()['paths']['/api/v1/pagos/{pago}']['get'];
    $ruta = collect($op['parameters'])->firstWhere('name', 'pago');

    expect($ruta)->toMatchArray(['in' => 'path', 'required' => true, 'schema' => ['type' => 'string', 'format' => 'uuid']])
        ->and($op['x-permiso'])->toBe(PermisosPagos::PAGO_VER)
        ->and($op)->not->toHaveKey('x-idempotente')
        ->and($op)->not->toHaveKey('requestBody');
});

it('convierte las reglas de un GET en parámetros de consulta con enums', function () {
    $parametros = collect(documentoOpenApi()['paths']['/api/v1/pagos']['get']['parameters'])->keyBy('name');

    expect($parametros['estado']['in'])->toBe('query')
        ->and($parametros['estado']['schema']['enum'])->toContain('aplicado', 'en_revision', 'reversado')
        ->and($parametros['por_pagina']['schema'])->toMatchArray(['minimum' => 1, 'maximum' => 200])
        ->and($parametros['desde']['schema']['format'])->toBe('date');
});

it('el inicio de sesión es público y su cuerpo anida el objeto dispositivo', function () {
    $op = documentoOpenApi()['paths']['/api/v1/autenticacion/token']['post'];
    $esquema = $op['requestBody']['content']['application/json']['schema'];

    expect($op['security'])->toBe([])
        ->and($esquema['required'])->toContain('correo', 'contrasena', 'dispositivo')
        ->and($esquema['properties']['correo']['format'])->toBe('email')
        ->and($esquema['properties']['dispositivo']['type'])->toBe('object')
        ->and($esquema['properties']['dispositivo']['required'])->toContain('identificador', 'plataforma')
        ->and($esquema['properties']['dispositivo']['properties']['plataforma']['enum'])->toContain('android', 'ios');
});

it('reconoce permisos escritos como literal y operaciones de caja idempotentes', function () {
    $paths = documentoOpenApi()['paths'];

    expect($paths['/api/v1/clientes']['get']['x-permiso'])->toBe('personas.cliente.buscar')
        ->and($paths['/api/v1/caja/sesiones/{sesion}/cerrar']['post']['x-idempotente'])->toBeTrue()
        ->and($paths['/api/v1/caja/cajas/{caja}/sesiones']['post']['x-idempotente'])->toBeTrue();
});

it('operationId único, parámetros de ruta declarados y ningún monto como number', function () {
    $ids = [];
    $montosNumericos = [];

    $revisar = function (array $esquema, string $donde) use (&$revisar, &$montosNumericos) {
        foreach ($esquema['properties'] ?? [] as $nombre => $hijo) {
            $tipo = (array) ($hijo['type'] ?? []);
            if (preg_match('/^(monto|importe|saldo)/', (string) $nombre) && array_intersect($tipo, ['number', 'integer']) !== []) {
                $montosNumericos[] = "{$donde}.{$nombre}";
            }
            $revisar($hijo, "{$donde}.{$nombre}");
        }
        if (isset($esquema['items']) && is_array($esquema['items'])) {
            $revisar($esquema['items'], "{$donde}[]");
        }
    };

    foreach (documentoOpenApi()['paths'] as $path => $metodos) {
        preg_match_all('/\{(\w+)\}/', $path, $m);
        foreach ($metodos as $verbo => $op) {
            $ids[] = $op['operationId'];
            $declarados = collect($op['parameters'])->where('in', 'path')->pluck('name')->all();
            expect($declarados)->toEqualCanonicalizing($m[1]);
            foreach ($op['requestBody']['content'] ?? [] as $contenido) {
                $revisar($contenido['schema'], "{$verbo} {$path}");
            }
        }
    }

    expect($ids)->toHaveCount(count(array_unique($ids)))
        ->and($montosNumericos)->toBe([]);
});

it('el comando escribe el archivo y --verificar detecta si está desactualizado', function () {
    $archivo = storage_path('framework/testing/openapi-'.uniqid().'.json');

    $this->artisan('corelana:api:openapi', ['--salida' => $archivo])->assertSuccessful();
    expect(json_decode((string) file_get_contents($archivo), true)['openapi'])->toBe('3.1.0');

    $this->artisan('corelana:api:openapi', ['--salida' => $archivo, '--verificar' => true])->assertSuccessful();

    file_put_contents($archivo, '{}');
    $this->artisan('corelana:api:openapi', ['--salida' => $archivo, '--verificar' => true])->assertFailed();

    @unlink($archivo);
});

it('/api/v1/salud sin autenticación solo informa el estado', function () {
    $respuesta = $this->getJson('/api/v1/salud')->assertOk();

    expect($respuesta->json())->toHaveKey('estado')
        ->and($respuesta->json())->not->toHaveKey('componentes')
        ->and($respuesta->json())->not->toHaveKey('instancia');
});

it('/api/v1/salud da detalle al superadministrador y mide el atraso del outbox y del scheduler', function () {
    $empresa = Empresa::factory()->create();
    $sa = usuarioConPermisos($empresa, []);
    DB::table('users')->where('id', $sa->id)->update(['es_superadministrador' => true]);
    $sa->refresh();

    // Evento pendiente desde hace 10 min (umbral 5 min) y latido del scheduler reciente.
    DB::table('eventos_outbox')->insert([
        'uuid' => (string) Str::uuid7(), 'empresa_id' => $empresa->id, 'tipo' => 'prueba.evento_ocurrido',
        'agregado_tipo' => 'prueba', 'agregado_id' => 1, 'carga' => '{}', 'ocurrido_en' => now()->subMinutes(10),
    ]);
    Cache::put(ControladorSaludApi::LLAVE_LATIDO_SCHEDULER, now()->subSeconds(30)->toIso8601String());

    $r = $this->withHeaders(encabezadosApi($sa, $empresa))->getJson('/api/v1/salud')->assertOk();

    expect($r->json('estado'))->toBe('degradado')
        ->and($r->json('componentes.base_datos.estado'))->toBe('ok')
        ->and($r->json('componentes.outbox.estado'))->toBe('atrasado')
        ->and($r->json('componentes.outbox.pendientes'))->toBe(1)
        ->and($r->json('componentes.outbox.atraso_segundos'))->toBeGreaterThanOrEqual(600)
        ->and($r->json('componentes.scheduler.estado'))->toBe('ok')
        ->and($r->json('componentes.colas'))->toHaveKey('fallidos_24h');
});

it('/api/v1/salud no da detalle a un usuario autenticado sin rol de plataforma', function () {
    $empresa = Empresa::factory()->create();
    $usuario = usuarioConPermisos($empresa, ['pagos.pago.ver']);

    $r = $this->withHeaders(encabezadosApi($usuario, $empresa))->getJson('/api/v1/salud')->assertOk();

    expect($r->json())->toBe(['estado' => $r->json('estado')]);
    expect(User::query()->whereKey($usuario->id)->value('es_superadministrador'))->toBeFalse();
});
