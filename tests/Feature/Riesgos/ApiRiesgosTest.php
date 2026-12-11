<?php

use App\Dominios\Riesgos\Enums\TipoConsultaBuro;
use App\Dominios\Riesgos\Modelos\CatalogoProveedorBuro;
use App\Dominios\Riesgos\Modelos\ConfiguracionBuroEmpresa;
use App\Dominios\Riesgos\Modelos\ConsultaBuro;
use App\Dominios\Riesgos\Permisos;
use App\Dominios\Riesgos\Servicios\ServicioConsultasBuro;
use App\Models\User;
use App\Nucleo\Idempotencia\Idempotencia;
use App\Nucleo\Idempotencia\ResultadoOperacion;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;

require_once __DIR__.'/Soporte/ayudantes.php';

/*
 * API v1 de Riesgos con la pila completa (token Sanctum, contexto de empresa y Autorizador REAL).
 */
beforeEach(function () {
    Storage::fake('local');
    Sleep::fake();
    Http::preventStrayRequests();
    $this->empresa = riesgosEmpresa();
    $this->analista = usuarioConPermisos($this->empresa, permisosRiesgos());
    $this->h = encabezadosApi($this->analista, $this->empresa);
    $this->persona = personaRiesgo();
});

function cuerpoConsulta($persona, $consentimiento, array $extra = []): array
{
    return $extra + ['persona_uuid' => $persona->uuid, 'consentimiento_uuid' => $consentimiento->uuid, 'tipo' => 'informe_completo'];
}

it('consulta buró por API con Idempotency-Key: misma clave no repite la consulta ni el costo', function () {
    configurarSimulador();
    $c = consentimientoBuro($this->persona);
    $h = $this->h + ['Idempotency-Key' => 'consulta-1'];

    $r1 = $this->withHeaders($h)->postJson('/api/v1/riesgos/consultas-buro', cuerpoConsulta($this->persona, $c))->assertCreated();
    $r2 = $this->withHeaders($h)->postJson('/api/v1/riesgos/consultas-buro', cuerpoConsulta($this->persona, $c))->assertOk();

    expect($r1->json('data.uuid'))->toBe($r2->json('data.uuid'))
        ->and($r1->json('data.resumen.score'))->toBe(593)
        ->and($r1->json('data.resumen.saldo_total'))->toBe('97580.00')
        ->and($r1->json('data.reutilizada'))->toBeFalse()
        ->and($r1->json('data'))->not->toHaveKey('id')->not->toHaveKey('reporte_ruta')
        ->and(ConsultaBuro::count())->toBe(1);

    $this->flushHeaders()->withHeaders($this->h)->postJson('/api/v1/riesgos/consultas-buro', cuerpoConsulta($this->persona, $c))->assertStatus(428);
    $this->withHeaders($h)->postJson('/api/v1/riesgos/consultas-buro', cuerpoConsulta($this->persona, $c, ['tipo' => 'score']))->assertStatus(409);
});

it('reutilización por API devuelve 200 con reutilizada=true; forzar exige su propio permiso', function () {
    configurarSimulador();
    $c = consentimientoBuro($this->persona);
    $this->withHeaders($this->h + ['Idempotency-Key' => 'a'])->postJson('/api/v1/riesgos/consultas-buro', cuerpoConsulta($this->persona, $c))->assertCreated();
    $this->withHeaders($this->h + ['Idempotency-Key' => 'b'])->postJson('/api/v1/riesgos/consultas-buro', cuerpoConsulta($this->persona, $c))
        ->assertOk()->assertJsonPath('data.reutilizada', true);

    $sinForzar = usuarioConPermisos($this->empresa, [Permisos::CONSULTA_SOLICITAR, Permisos::CONSULTA_VER]);
    $h = encabezadosApi($sinForzar, $this->empresa);
    $this->withHeaders($h + ['Idempotency-Key' => 'c'])->postJson('/api/v1/riesgos/consultas-buro', cuerpoConsulta($this->persona, $c, ['forzar' => true]))
        ->assertForbidden();

    olvidarAutenticacion();
    $this->withHeaders($this->h + ['Idempotency-Key' => 'd'])->postJson('/api/v1/riesgos/consultas-buro', cuerpoConsulta($this->persona, $c, ['forzar' => true]))
        ->assertCreated()->assertJsonPath('data.forzada', true);
    expect(ConsultaBuro::count())->toBe(2);
});

it('sin consentimiento válido la API responde 422 con código estable', function () {
    configurarSimulador();
    $c = consentimientoBuro($this->persona, now()->toImmutable()->subYears(4));

    $this->withHeaders($this->h + ['Idempotency-Key' => 'x'])->postJson('/api/v1/riesgos/consultas-buro', cuerpoConsulta($this->persona, $c))
        ->assertStatus(422)->assertJsonPath('error.codigo', 'riesgos.consentimiento_vencido');
    $this->withHeaders($this->h + ['Idempotency-Key' => 'y'])->postJson('/api/v1/riesgos/consultas-buro', ['persona_uuid' => $this->persona->uuid, 'tipo' => 'score'])
        ->assertStatus(422);
});

it('el límite diario responde 429', function () {
    configurarSimulador(['limite_consultas_dia' => 1]);
    $c = consentimientoBuro($this->persona);
    $this->withHeaders($this->h + ['Idempotency-Key' => '1'])->postJson('/api/v1/riesgos/consultas-buro', cuerpoConsulta($this->persona, $c, ['forzar' => true]))->assertCreated();
    $this->withHeaders($this->h + ['Idempotency-Key' => '2'])->postJson('/api/v1/riesgos/consultas-buro', cuerpoConsulta($this->persona, $c, ['forzar' => true]))
        ->assertStatus(429)->assertJsonPath('error.codigo', 'riesgos.limite_diario_excedido');
});

it('ver resumen y descargar el reporte completo son permisos distintos; la descarga se audita', function () {
    configurarSimulador();
    $c = consentimientoBuro($this->persona);
    $uuid = $this->withHeaders($this->h + ['Idempotency-Key' => 'r'])->postJson('/api/v1/riesgos/consultas-buro', cuerpoConsulta($this->persona, $c))->json('data.uuid');

    $lector = usuarioConPermisos($this->empresa, [Permisos::CONSULTA_VER]);
    $h = encabezadosApi($lector, $this->empresa);
    $this->withHeaders($h)->getJson("/api/v1/riesgos/consultas-buro/{$uuid}")->assertOk()->assertJsonPath('data.resumen.mop_maximo', '04');
    $this->withHeaders($h)->get("/api/v1/riesgos/consultas-buro/{$uuid}/reporte")->assertForbidden();

    olvidarAutenticacion();
    $r = $this->withHeaders($this->h)->get("/api/v1/riesgos/consultas-buro/{$uuid}/reporte")->assertOk();
    expect(json_decode($r->getContent(), true)['score']['valor'])->toBe(593)
        ->and($r->headers->get('Cache-Control'))->toContain('no-store')
        ->and(DB::table('bitacoras_auditoria')->where('accion', 'riesgos.consulta.reporte_descargado')->count())->toBe(1);
});

it('las credenciales del proveedor nunca aparecen en respuestas, auditoría, logs ni en claro en la base', function () {
    $logs = [];
    Event::listen(MessageLogged::class, function (MessageLogged $e) use (&$logs) {
        $logs[] = $e->message.json_encode($e->context);
    });
    $secretos = ['clave-api-SUPERSECRETA-987', 'Contrasena-Ultra-Secreta!', 'usuario-otorgante-xyz'];

    $r = $this->withHeaders($this->h)->postJson('/api/v1/riesgos/configuraciones-buro', [
        'proveedor' => 'buro_de_credito',
        'ambiente' => 'sandbox',
        'endpoint_base' => 'https://apigateway.burodecredito.com.mx',
        'credenciales' => ['api_key' => $secretos[0], 'contrasena' => $secretos[1], 'usuario' => $secretos[2]],
        'limite_consultas_dia' => 50,
        'costo_consulta' => '42.00',
    ])->assertCreated();
    $uuid = $r->json('data.uuid');
    $this->withHeaders($this->h)->patchJson("/api/v1/riesgos/configuraciones-buro/{$uuid}", ['credenciales' => ['api_key' => $secretos[0].'-v2']])->assertOk();

    // Una consulta real (falsa por Http::fake) con esas credenciales.
    Http::fake(['apigateway.burodecredito.com.mx/*' => Http::response(['respuesta' => ['persona' => ['scoreBuroCredito' => [['valorScore' => 600]], 'cuentas' => []]]])]);
    $c = consentimientoBuro($this->persona);
    $consulta = $this->withHeaders($this->h + ['Idempotency-Key' => 'k'])->postJson('/api/v1/riesgos/consultas-buro', cuerpoConsulta($this->persona, $c))->assertCreated();

    $respuestas = $r->getContent().$consulta->getContent()
        .$this->withHeaders($this->h)->getJson('/api/v1/riesgos/configuraciones-buro')->getContent()
        .$this->withHeaders($this->h)->getJson("/api/v1/riesgos/configuraciones-buro/{$uuid}")->getContent();
    $auditoria = json_encode(DB::table('bitacoras_auditoria')->get());
    $outbox = json_encode(DB::table('eventos_outbox')->get());
    $columna = (string) DB::table('configuraciones_buro_empresa')->value('credenciales_cifradas');

    foreach ($secretos as $s) {
        expect($respuestas)->not->toContain($s)
            ->and($auditoria)->not->toContain($s)
            ->and($outbox)->not->toContain($s)
            ->and($columna)->not->toContain($s)
            ->and(implode("\n", $logs))->not->toContain($s);
    }
    expect($r->json('data.credenciales_capturadas.api_key'))->toBeTrue()
        ->and(ConfiguracionBuroEmpresa::query()->first()->credencial('api_key'))->toBe($secretos[0].'-v2')
        ->and($consulta->json('data.resumen.score'))->toBe(600);
});

it('rechaza endpoints fuera de la allowlist (anti-SSRF) y el simulador sin endpoint', function () {
    foreach (['http://apigateway.burodecredito.com.mx', 'https://evil.example.com', 'https://169.254.169.254/latest/meta-data', 'https://user:pass@apigateway.burodecredito.com.mx'] as $url) {
        $this->withHeaders($this->h)->postJson('/api/v1/riesgos/configuraciones-buro', [
            'proveedor' => 'buro_de_credito', 'ambiente' => 'sandbox', 'endpoint_base' => $url, 'credenciales' => ['api_key' => 'k'],
        ])->assertStatus(422)->assertJsonPath('error.codigo', 'riesgos.endpoint_no_permitido');
    }

    $this->withHeaders($this->h)->postJson('/api/v1/riesgos/configuraciones-buro', ['proveedor' => 'simulador', 'ambiente' => 'sandbox', 'endpoint_base' => 'https://evil.example.com'])
        ->assertCreated()->assertJsonPath('data.endpoint_base', null);
});

it('aislamiento por empresa: otra empresa no ve ni descarga consultas ajenas', function () {
    configurarSimulador();
    $c = consentimientoBuro($this->persona);
    $uuid = $this->withHeaders($this->h + ['Idempotency-Key' => 't'])->postJson('/api/v1/riesgos/consultas-buro', cuerpoConsulta($this->persona, $c))->json('data.uuid');

    $otra = riesgosEmpresa();
    $ajeno = usuarioConPermisos($otra, permisosRiesgos());
    $h = encabezadosApi($ajeno, $otra);
    $this->withHeaders($h)->getJson("/api/v1/riesgos/consultas-buro/{$uuid}")->assertNotFound();
    $this->withHeaders($h)->get("/api/v1/riesgos/consultas-buro/{$uuid}/reporte")->assertNotFound();
    expect($this->withHeaders($h)->getJson('/api/v1/riesgos/consultas-buro')->json('data'))->toBe([]);
    // Usar la persona de otra empresa tampoco es posible.
    $this->withHeaders($h + ['Idempotency-Key' => 'z'])->postJson('/api/v1/riesgos/consultas-buro', cuerpoConsulta($this->persona, $c))->assertNotFound();
});

it('cada acción exige su permiso', function () {
    $sin = usuarioConPermisos($this->empresa, ['personas.persona.ver']);
    $h = encabezadosApi($sin, $this->empresa);
    $rutas = [
        ['get', '/api/v1/riesgos/proveedores-buro'],
        ['get', '/api/v1/riesgos/configuraciones-buro'],
        ['post', '/api/v1/riesgos/configuraciones-buro'],
        ['get', '/api/v1/riesgos/consultas-buro'],
        ['post', '/api/v1/riesgos/consultas-buro'],
        ['get', '/api/v1/riesgos/politicas'],
        ['post', '/api/v1/riesgos/politicas'],
        ['post', '/api/v1/riesgos/evaluaciones'],
        ['get', '/api/v1/riesgos/alertas'],
        ['get', '/api/v1/riesgos/listas-control'],
        ['post', '/api/v1/riesgos/listas-control'],
        ['get', '/api/v1/riesgos/coincidencias'],
        ['post', "/api/v1/riesgos/personas/{$this->persona->uuid}/cribado"],
    ];
    foreach ($rutas as [$metodo, $ruta]) {
        $this->withHeaders($h + ['Idempotency-Key' => 'p'])->json($metodo, $ruta, [])->assertForbidden();
    }
    expect(User::count())->toBeGreaterThan(1);
});

function configBuroHttp(): ConfiguracionBuroEmpresa
{
    return ConfiguracionBuroEmpresa::create([
        'proveedor_buro_id' => CatalogoProveedorBuro::query()->where('clave', 'buro_de_credito')->value('id'),
        'ambiente' => 'sandbox',
        'endpoint_base' => 'https://apigateway.burodecredito.com.mx',
        'credenciales_cifradas' => ['api_key' => 'k', 'usuario' => 'u', 'contrasena' => 'c'],
        'limite_consultas_dia' => 100,
        'costo_consulta' => '20.00',
        'ventana_reutilizacion_dias' => 30,
    ]);
}

it('ADR 0006: el proveedor se llama fuera de transacción; un timeout deja la consulta fallida sin locks retenidos', function () {
    configBuroHttp();
    $c = consentimientoBuro($this->persona);
    $base = DB::transactionLevel();
    $observado = [];
    Http::fake(function () use (&$observado) {
        $observado[] = [
            'nivel' => DB::transactionLevel(),
            'pendiente' => ConsultaBuro::query()->where('estado', 'pendiente')->count(),
            // Ningún lock de fila tomado por esta sesión mientras se espera al proveedor.
            'locks' => (int) DB::selectOne("SELECT count(*) AS n FROM pg_locks WHERE pid = pg_backend_pid() AND locktype = 'tuple'")->n,
        ];
        throw new ConnectionException('cURL error 28: timed out');
    });

    $r = $this->withHeaders($this->h + ['Idempotency-Key' => 'to'])->postJson('/api/v1/riesgos/consultas-buro', cuerpoConsulta($this->persona, $c))
        ->assertCreated()->assertJsonPath('data.estado', 'fallida')->assertJsonPath('data.codigo_error', 'timeout');

    expect($observado)->toHaveCount(3)
        ->and(collect($observado)->pluck('nivel')->unique()->all())->toBe([$base])
        ->and(collect($observado)->pluck('pendiente')->unique()->all())->toBe([1])
        ->and(collect($observado)->pluck('locks')->unique()->all())->toBe([0])
        ->and($r->json('data.costo'))->toBe('0.00');

    // Repetir la misma clave devuelve el resultado sin volver a llamar.
    $this->withHeaders($this->h + ['Idempotency-Key' => 'to'])->postJson('/api/v1/riesgos/consultas-buro', cuerpoConsulta($this->persona, $c))
        ->assertOk()->assertJsonPath('data.estado', 'fallida');
    Http::assertSentCount(0); // las excepciones de conexión no cuentan como enviadas
    expect($observado)->toHaveCount(3)->and(ConsultaBuro::count())->toBe(1);
});

it('la misma clave con la consulta en curso responde 202 sin llamar dos veces; vencida se reintenta una sola vez', function () {
    configBuroHttp();
    $c = consentimientoBuro($this->persona);
    Http::fake(['apigateway.burodecredito.com.mx/*' => Http::response(['respuesta' => ['persona' => ['scoreBuroCredito' => [['valorScore' => 640]], 'cuentas' => []]]])]);
    $cuerpo = cuerpoConsulta($this->persona, $c);

    // Simula un proceso que registró la fase 1 y cayó antes de llamar al proveedor.
    app(Idempotencia::class)->ejecutar('riesgos.consulta_buro', 'en-curso', $cuerpo, function () use ($c) {
        $r = app(ServicioConsultasBuro::class)->preparar($this->persona, $c->id, TipoConsultaBuro::InformeCompleto, $this->analista);

        return new ResultadoOperacion(['consulta_uuid' => $r->consulta->uuid, 'reutilizada' => false], 'consulta_buro', $r->consulta->id);
    }, $this->analista->id);

    $this->withHeaders($this->h + ['Idempotency-Key' => 'en-curso'])->postJson('/api/v1/riesgos/consultas-buro', $cuerpo)
        ->assertStatus(202)->assertJsonPath('data.estado', 'pendiente');
    Http::assertSentCount(0);

    $this->travel(6)->minutes();
    $this->withHeaders($this->h + ['Idempotency-Key' => 'en-curso'])->postJson('/api/v1/riesgos/consultas-buro', $cuerpo)
        ->assertOk()->assertJsonPath('data.estado', 'exitosa')->assertJsonPath('data.resumen.score', 640);
    $this->withHeaders($this->h + ['Idempotency-Key' => 'en-curso'])->postJson('/api/v1/riesgos/consultas-buro', $cuerpo)->assertOk();

    Http::assertSentCount(1);
    expect(ConsultaBuro::count())->toBe(1)->and(ConsultaBuro::query()->first()->intentos)->toBe(2)
        ->and(DB::table('bitacoras_auditoria')->where('accion', 'riesgos.consulta.reintentada')->count())->toBe(1);
});

it('el servicio rehúsa llamar al proveedor dentro de una transacción', function () {
    configurarSimulador();
    $c = consentimientoBuro($this->persona);
    $svc = app(ServicioConsultasBuro::class);

    expect(fn () => DB::transaction(fn () => $svc->consultar($this->persona, $c->id, TipoConsultaBuro::Score, $this->analista)))
        ->toThrow(LogicException::class);
});
