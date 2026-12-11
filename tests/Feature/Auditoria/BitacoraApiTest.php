<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Models\User;
use App\Nucleo\Auditoria\ConsultaBitacora;
use App\Nucleo\Auditoria\FiltrosBitacora;
use App\Nucleo\Auditoria\ParticionesAuditoria;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Inserta una fila de bitácora con fecha explícita (las filas reales las escribe Auditoria::registrar
 * con now(); aquí se fija creado_en para probar rangos, orden y poda).
 *
 * @param  array<string, mixed>  $extra
 */
function filaBitacora(int $empresaId, string $creadoEn, string $accion, array $extra = []): void
{
    DB::insert(
        'INSERT INTO bitacoras_auditoria (creado_en, empresa_id, usuario_id, accion, recurso_tipo, recurso_uuid, valores_antes, valores_despues, ip, id_correlacion)
         VALUES (?::timestamptz, ?, ?, ?, ?, ?, ?::jsonb, ?::jsonb, ?::inet, ?)',
        [
            $creadoEn, $empresaId, $extra['usuario_id'] ?? null, $accion,
            $extra['recurso_tipo'] ?? null, $extra['recurso_uuid'] ?? null,
            isset($extra['antes']) ? json_encode($extra['antes']) : null,
            isset($extra['despues']) ? json_encode($extra['despues']) : null,
            $extra['ip'] ?? null, $extra['correlacion'] ?? null,
        ]
    );
}

beforeEach(function () {
    $this->empresa = Empresa::factory()->create();
    $this->otra = Empresa::factory()->create();
    $this->auditor = usuarioConPermisos($this->empresa, ['auditoria.bitacora.ver', 'auditoria.bitacora.ver_detalle']);
    $this->actor = User::factory()->create();

    $e = $this->empresa->id;
    filaBitacora($e, '2026-03-01 10:00:00+00', 'creditos.credito.aprobado', ['usuario_id' => $this->actor->id, 'ip' => '10.1.2.3', 'correlacion' => 'corr-1']);
    filaBitacora($e, '2026-03-02 10:00:00+00', 'caja.sesion.abierta', ['ip' => '192.168.0.9']);
    filaBitacora($e, '2026-03-03 10:00:00+00', 'creditos.credito.desembolsado', [
        'recurso_tipo' => User::class, 'recurso_uuid' => $this->actor->uuid,
        'antes' => ['estado' => 'aprobado', 'monto' => '1000.00', 'rfc' => '*********0A1'],
        'despues' => ['estado' => 'vigente', 'monto' => '1000.00', 'rfc' => '*********0A1', 'meta' => ['sucursal' => 'S1']],
    ]);
    filaBitacora($e, '2026-05-15 10:00:00+00', 'creditos.credito.liquidado'); // fuera del rango de marzo
    filaBitacora($this->otra->id, '2026-03-02 12:00:00+00', 'creditos.credito.aprobado'); // otra empresa

    $this->h = fn (?User $u = null) => encabezadosApi($u ?? $this->auditor, $this->empresa);
});

it('exige rango de fechas y limita su amplitud', function () {
    $this->withHeaders(($this->h)())->getJson('/api/v1/auditoria/bitacora')
        ->assertStatus(422)->assertJsonPath('error.codigo', 'validacion');

    $this->withHeaders(($this->h)())->getJson('/api/v1/auditoria/bitacora?desde=2026-01-01&hasta=2026-06-30')
        ->assertStatus(422)->assertJsonPath('error.codigo', 'rango_excedido');

    $this->withHeaders(($this->h)())->getJson('/api/v1/auditoria/bitacora?desde=2026-03-05&hasta=2026-03-01')
        ->assertStatus(422)->assertJsonPath('error.codigo', 'rango_invalido');
});

it('busca solo en la empresa del contexto, dentro del rango y en orden descendente', function () {
    $r = $this->withHeaders(($this->h)())->getJson('/api/v1/auditoria/bitacora?desde=2026-02-25&hasta=2026-03-31')->assertOk();

    expect(collect($r->json('data'))->pluck('accion')->all())->toBe([
        'creditos.credito.desembolsado', 'caja.sesion.abierta', 'creditos.credito.aprobado',
    ])
        ->and($r->json('data.0'))->not->toHaveKey('id')
        ->and($r->json('data.0.entidad'))->toBe(['tipo' => 'user', 'uuid' => $this->actor->uuid])
        ->and($r->json('data.2.usuario.uuid'))->toBe($this->actor->uuid)
        ->and($r->json('data.0.tiene_cambios'))->toBeTrue();
});

it('pagina por cursor sin repetir ni perder filas', function () {
    $p1 = $this->withHeaders(($this->h)())->getJson('/api/v1/auditoria/bitacora?desde=2026-02-25&hasta=2026-03-31&por_pagina=2')->assertOk();
    $cursor = $p1->json('meta.siguiente');
    expect($cursor)->toBeString()->and($p1->json('data'))->toHaveCount(2);

    olvidarAutenticacion();
    $p2 = $this->withHeaders(($this->h)())->getJson('/api/v1/auditoria/bitacora?desde=2026-02-25&hasta=2026-03-31&por_pagina=2&cursor='.urlencode($cursor))->assertOk();

    expect($p2->json('data'))->toHaveCount(1)
        ->and($p2->json('data.0.accion'))->toBe('creditos.credito.aprobado')
        ->and($p2->json('meta.siguiente'))->toBeNull();

    olvidarAutenticacion();
    $this->withHeaders(($this->h)())->getJson('/api/v1/auditoria/bitacora?desde=2026-02-25&hasta=2026-03-31&cursor=manipulado')
        ->assertStatus(422)->assertJsonPath('error.codigo', 'cursor_invalido');
});

it('filtra por prefijo de acción, usuario, red IP y correlación', function () {
    $base = '/api/v1/auditoria/bitacora?desde=2026-02-25&hasta=2026-03-31';
    $acciones = function (string $q) use ($base) {
        olvidarAutenticacion();

        return collect($this->withHeaders(($this->h)())->getJson($base.$q)->assertOk()->json('data'))->pluck('accion')->all();
    };

    expect($acciones('&accion=creditos.'))->toBe(['creditos.credito.desembolsado', 'creditos.credito.aprobado'])
        ->and($acciones('&accion=creditos%25'))->toBe([]) // el comodín se escapa
        ->and($acciones('&usuario='.$this->actor->uuid))->toBe(['creditos.credito.aprobado'])
        ->and($acciones('&ip=192.168.0.0/16'))->toBe(['caja.sesion.abierta'])
        ->and($acciones('&correlacion=corr-1'))->toBe(['creditos.credito.aprobado'])
        ->and($acciones('&entidad_tipo=user&entidad_uuid='.$this->actor->uuid))->toBe(['creditos.credito.desembolsado']);
});

it('muestra el detalle con antes/después enmascarados y sus diferencias', function () {
    $lista = $this->withHeaders(($this->h)())->getJson('/api/v1/auditoria/bitacora?desde=2026-03-03&hasta=2026-03-03')->assertOk();
    $ref = $lista->json('data.0.referencia');

    olvidarAutenticacion();
    $d = $this->withHeaders(($this->h)())->getJson('/api/v1/auditoria/bitacora/'.urlencode($ref))->assertOk();

    expect($d->json('data.valores_antes.rfc'))->toBe('*********0A1')
        ->and($d->json('data.diferencias'))->toBe([
            ['campo' => 'estado', 'antes' => 'aprobado', 'despues' => 'vigente'],
            ['campo' => 'meta.sucursal', 'antes' => null, 'despues' => 'S1'],
        ]);
});

it('no revela registros de otra empresa ni referencias manipuladas', function () {
    $ref = enEmpresa($this->otra, fn () => app(ConsultaBitacora::class)->buscar(new FiltrosBitacora(
        $this->otra->id, CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-04-01'),
    ))['filas'][0]['referencia']);

    $this->withHeaders(($this->h)())->getJson('/api/v1/auditoria/bitacora/'.urlencode($ref))->assertNotFound();
    olvidarAutenticacion();
    $this->withHeaders(($this->h)())->getJson('/api/v1/auditoria/bitacora/no-es-una-referencia')->assertNotFound();
});

it('exige permisos: ver para buscar y ver_detalle para el detalle', function () {
    $sinNada = usuarioConPermisos($this->empresa, ['personas.persona.ver']);
    $soloVer = usuarioConPermisos($this->empresa, ['auditoria.bitacora.ver']);

    $this->withHeaders(($this->h)($sinNada))->getJson('/api/v1/auditoria/bitacora?desde=2026-03-01&hasta=2026-03-31')->assertForbidden();

    $ref = app(ConsultaBitacora::class)->buscar(new FiltrosBitacora($this->empresa->id, CarbonImmutable::parse('2026-03-01'), CarbonImmutable::parse('2026-04-01')))['filas'][0]['referencia'];
    $this->withHeaders(($this->h)($soloVer))->getJson('/api/v1/auditoria/bitacora/'.urlencode($ref))->assertForbidden();
});

it('devuelve el historial de una entidad sin exigir rango', function () {
    filaBitacora($this->empresa->id, '2025-11-20 08:00:00+00', 'seguridad.usuario.creado', ['recurso_tipo' => User::class, 'recurso_uuid' => $this->actor->uuid]);
    filaBitacora($this->otra->id, '2026-03-04 08:00:00+00', 'seguridad.usuario.bloqueado', ['recurso_tipo' => User::class, 'recurso_uuid' => $this->actor->uuid]);

    $r = $this->withHeaders(($this->h)())->getJson('/api/v1/auditoria/entidades/user/'.$this->actor->uuid)->assertOk();

    expect(collect($r->json('data'))->pluck('accion')->all())->toBe(['creditos.credito.desembolsado', 'seguridad.usuario.creado']);

    olvidarAutenticacion();
    $this->withHeaders(($this->h)())->getJson('/api/v1/auditoria/entidades/tipo_inexistente/'.$this->actor->uuid)
        ->assertStatus(422)->assertJsonPath('error.codigo', 'entidad_tipo_desconocido');
});

it('un rango de un mes poda las particiones: el plan solo toca la del mes', function () {
    app(ParticionesAuditoria::class)->crear(0, CarbonImmutable::parse('2024-03-10'), CarbonImmutable::parse('2024-01-01'));
    foreach (['2024-01-15', '2024-02-15', '2024-03-15'] as $dia) {
        filaBitacora($this->empresa->id, $dia.' 12:00:00+00', 'prueba.poda');
    }

    $q = app(ConsultaBitacora::class)->construir(new FiltrosBitacora(
        $this->empresa->id, CarbonImmutable::parse('2024-02-01 00:00:00', 'UTC'), CarbonImmutable::parse('2024-03-01 00:00:00', 'UTC'),
    ))->limit(51);
    $plan = json_encode(DB::select('EXPLAIN (FORMAT JSON) '.$q->toSql(), $q->getBindings()));

    expect($plan)->toContain('bitacoras_auditoria_2024_02')
        ->not->toContain('bitacoras_auditoria_2024_01')
        ->not->toContain('bitacoras_auditoria_2024_03')
        ->not->toContain('bitacoras_auditoria_default');
});

it('crear particiones reacomoda filas de DEFAULT sin borrarlas', function () {
    filaBitacora($this->empresa->id, '2023-06-10 12:00:00+00', 'prueba.reacomodo');
    $total = DB::table('bitacoras_auditoria')->count();

    $creadas = app(ParticionesAuditoria::class)->crear(0, CarbonImmutable::parse('2023-06-15'), CarbonImmutable::parse('2023-06-01'));

    expect($creadas)->toBe(['bitacoras_auditoria_2023_06'])
        ->and(DB::table('bitacoras_auditoria')->count())->toBe($total)
        ->and(DB::selectOne("SELECT tableoid::regclass::text AS p FROM bitacoras_auditoria WHERE accion = 'prueba.reacomodo'")->p)->toBe('bitacoras_auditoria_2023_06')
        ->and(fn () => DB::update("UPDATE bitacoras_auditoria SET accion = 'x' WHERE accion = 'prueba.reacomodo'"))->toThrow(Exception::class);
});
