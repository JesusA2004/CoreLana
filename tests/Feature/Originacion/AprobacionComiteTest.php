<?php

use App\Dominios\Originacion\Acciones\AprobarSolicitud;
use App\Dominios\Originacion\Acciones\AutorizarExcepcionPolitica;
use App\Dominios\Originacion\Acciones\Contraproponer;
use App\Dominios\Originacion\Acciones\EnviarAComite;
use App\Dominios\Originacion\Acciones\GestionarComites;
use App\Dominios\Originacion\Acciones\ResponderContrapropuesta;
use App\Dominios\Originacion\Acciones\VotarEnComite;
use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Enums\SentidoVoto;
use App\Dominios\Originacion\Enums\TipoExcepcion;
use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\AprobacionCredito;
use App\Dominios\Originacion\Modelos\CondicionesAprobadas;
use App\Dominios\Originacion\Modelos\Contrapropuesta;
use App\Dominios\Originacion\Modelos\ExcepcionPolitica;
use App\Dominios\Originacion\Modelos\SesionComite;
use App\Dominios\Originacion\Modelos\SolicitudSesionComite;
use App\Dominios\Originacion\Permisos;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/Soporte/apoyo.php';

beforeEach(function () {
    $this->ctx = prepararOriginacion($this);
    [$this->producto, $this->version] = productoOriginacion($this->ctx['usuario']);
    $this->cliente = clienteOriginacion($this->ctx['sucursal']);
});

/**
 * @return array{0: SesionComite, 1: list<User>}
 */
function comiteConMiembros(array $ctx, int $miembros = 3, int $quorum = 2): array
{
    $usuarios = [];
    for ($i = 0; $i < $miembros; $i++) {
        $usuarios[] = usuarioOriginacion($ctx['empresa']);
    }
    $acciones = app(GestionarComites::class);
    $comite = $acciones->crear([
        'nombre' => 'Comité de crédito',
        'quorum' => $quorum,
        'miembros' => array_map(fn (User $u, $i) => ['usuario_id' => $u->id, 'rol' => $i === 0 ? 'presidente' : 'vocal'], $usuarios, array_keys($usuarios)),
    ], $ctx['usuario']);

    return [$acciones->abrirSesion($comite, $ctx['usuario']), $usuarios];
}

it('el nivel por monto decide: hasta 15,000 aprueba la persona facultada; arriba solo el comité', function () {
    $c = $this->ctx;
    $chica = capturar($this->cliente, $this->producto, $c['sucursal'], $c['usuario'], ['monto' => '15000.00']);
    expect($chica->instancia_aprobacion)->toBe('gerente_sucursal');
    llevarADictaminada($chica, $c['usuario'], $c['empresa']);
    aprobarConNuevo($chica, $c['empresa']);
    expect($chica->fresh()->estado)->toBe(EstadoSolicitud::Aprobada);

    $grande = capturar(clienteOriginacion($c['sucursal']), $this->producto, $c['sucursal'], $c['usuario'], ['monto' => '15000.01']);
    expect($grande->instancia_aprobacion)->toBe('comite');
    llevarADictaminada($grande, $c['usuario'], $c['empresa']);

    try {
        aprobarConNuevo($grande, $c['empresa']);
        $this->fail('Debió exigir comité');
    } catch (ErrorOriginacion $e) {
        expect($e->codigo)->toBe('requiere_comite');
    }
    expect($grande->fresh()->estado)->toBe(EstadoSolicitud::Dictaminada)
        ->and(AprobacionCredito::query()->where('solicitud_credito_id', $grande->id)->exists())->toBeFalse();

    // El límite por monto del aprobador lo aplica el Autorizador (verificarAprobacion con monto).
    $otra = capturar(clienteOriginacion($c['sucursal']), $this->producto, $c['sucursal'], $c['usuario'], ['monto' => '12000.00']);
    llevarADictaminada($otra, $c['usuario'], $c['empresa']);
    $limitado = usuarioOriginacion($c['empresa']);
    $c['autorizador']->limites[$limitado->id] = '10000.00';
    expect(fn () => app(AprobarSolicitud::class)->ejecutar($otra, $limitado))->toThrow(AuthorizationException::class);
});

it('segregación: capturista, ejecutivo, promotor, analista y el propio solicitante no pueden aprobar', function () {
    $c = $this->ctx;
    $promotor = usuarioOriginacion($c['empresa']);
    $s = capturar($this->cliente, $this->producto, $c['sucursal'], $c['usuario'], ['promotor_usuario_id' => $promotor->id]);
    $analista = llevarADictaminada($s, $c['usuario'], $c['empresa']);

    foreach ([$c['usuario'], $promotor, $analista] as $participante) {
        expect(fn () => app(AprobarSolicitud::class)->ejecutar($s, $participante))->toThrow(AuthorizationException::class);
    }

    // Un usuario que es el propio solicitante (persona del cliente).
    $titular = usuarioOriginacion($c['empresa']);
    $titular->forceFill(['persona_id' => $s->persona_id])->save();
    expect(fn () => app(AprobarSolicitud::class)->ejecutar($s, $titular))->toThrow(AuthorizationException::class);

    // Por la API: el capturista recibe 403 y la solicitud sigue dictaminada.
    Sanctum::actingAs($c['usuario']);
    $this->postJson("/api/v1/originacion/solicitudes/{$s->uuid}/aprobar", [], claveIdem())->assertForbidden();
    expect($s->fresh()->estado)->toBe(EstadoSolicitud::Dictaminada);

    // Un tercero sí puede.
    aprobarConNuevo($s, $c['empresa']);
    expect($s->fresh()->estado)->toBe(EstadoSolicitud::Aprobada);
});

it('con aprobaciones_requeridas = 2 se necesitan dos aprobadores distintos', function () {
    $c = $this->ctx;
    [$producto] = productoOriginacion($c['usuario'], [], [
        ['nivel' => 1, 'monto_desde' => '0.00', 'monto_hasta' => null, 'instancia' => 'gerente_regional', 'aprobaciones_requeridas' => 2],
    ]);
    $s = capturar($this->cliente, $producto, $c['sucursal'], $c['usuario']);
    llevarADictaminada($s, $c['usuario'], $c['empresa']);

    $primero = usuarioOriginacion($c['empresa']);
    $r = app(AprobarSolicitud::class)->ejecutar($s, $primero);
    expect($r['estado'])->toBe('dictaminada')->and($r['aprobaciones'])->toBe(1)->and($r['requeridas'])->toBe(2);
    expect(fn () => app(AprobarSolicitud::class)->ejecutar($s, $primero))->toThrow(ErrorOriginacion::class);

    $r = app(AprobarSolicitud::class)->ejecutar($s, usuarioOriginacion($c['empresa']));
    expect($r['estado'])->toBe('aprobada')->and($r['condiciones_aprobadas_uuid'])->not->toBeNull();
});

it('comité: sin quórum queda pendiente; con mayoría absoluta aprueba y genera condiciones', function () {
    $c = $this->ctx;
    $s = capturar($this->cliente, $this->producto, $c['sucursal'], $c['usuario'], ['monto' => '18000.00']);
    llevarADictaminada($s, $c['usuario'], $c['empresa']);
    [$sesion, $miembros] = comiteConMiembros($c, 3, 2);
    app(EnviarAComite::class)->ejecutar($s, $sesion, $c['usuario']);
    expect($s->fresh()->estado)->toBe(EstadoSolicitud::EnComite);

    $votar = app(VotarEnComite::class);
    // Un no miembro no vota.
    expect(fn () => $votar->ejecutar($s, usuarioOriginacion($c['empresa']), SentidoVoto::AFavor))->toThrow(AuthorizationException::class);

    $r = $votar->ejecutar($s, $miembros[0], SentidoVoto::AFavor);
    expect($r['resultado'])->toBeNull()->and($r['estado'])->toBe('en_comite');
    // Voto duplicado.
    expect(fn () => $votar->ejecutar($s, $miembros[0], SentidoVoto::EnContra))->toThrow(ErrorOriginacion::class);

    $r = $votar->ejecutar($s, $miembros[1], SentidoVoto::AFavor);
    expect($r['resultado'])->toBe('aprobada')->and($r['estado'])->toBe('aprobada');

    $aprobacion = AprobacionCredito::query()->where('solicitud_credito_id', $s->id)->firstOrFail();
    expect($aprobacion->instancia)->toBe('comite')
        ->and($aprobacion->sesion_comite_id)->toBe($sesion->id)
        ->and(CondicionesAprobadas::query()->where('solicitud_credito_id', $s->id)->value('instancia_aprobacion'))->toBe('comite')
        ->and(SolicitudSesionComite::query()->where('solicitud_credito_id', $s->id)->value('resultado'))->toBe('aprobada');

    app(GestionarComites::class)->cerrarSesion($sesion);
});

it('comité: abstenciones cuentan para quórum y la aprobación imposible rechaza', function () {
    $c = $this->ctx;
    $s = capturar($this->cliente, $this->producto, $c['sucursal'], $c['usuario'], ['monto' => '18000.00']);
    llevarADictaminada($s, $c['usuario'], $c['empresa']);
    [$sesion, $miembros] = comiteConMiembros($c, 4, 3);
    app(EnviarAComite::class)->ejecutar($s, $sesion, $c['usuario']);
    $votar = app(VotarEnComite::class);

    expect($votar->ejecutar($s, $miembros[0], SentidoVoto::EnContra)['resultado'])->toBeNull();
    expect($votar->ejecutar($s, $miembros[1], SentidoVoto::Abstencion)['resultado'])->toBeNull();
    // 3 votos (quórum) y favor + restantes = 0 + 1 ≤ 4/2 → rechazada.
    $r = $votar->ejecutar($s, $miembros[2], SentidoVoto::EnContra);
    expect($r['resultado'])->toBe('rechazada')->and($s->fresh()->estado)->toBe(EstadoSolicitud::Rechazada);

    // Un miembro que es además participante (capturista) no vota.
    $s2 = capturar(clienteOriginacion($c['sucursal']), $this->producto, $c['sucursal'], $miembros[3], ['monto' => '18000.00']);
    llevarADictaminada($s2, $miembros[3], $c['empresa']);
    app(EnviarAComite::class)->ejecutar($s2, $sesion, $c['usuario']);
    expect(fn () => $votar->ejecutar($s2, $miembros[3], SentidoVoto::AFavor))->toThrow(AuthorizationException::class);
});

it('contrapropuesta: re-simula con el Motor, el cliente acepta y se aprueba con las nuevas condiciones', function () {
    $c = $this->ctx;
    $s = capturar($this->cliente, $this->producto, $c['sucursal'], $c['usuario'], ['monto' => '18000.00']);
    llevarADictaminada($s, $c['usuario'], $c['empresa']);

    $facultado = usuarioOriginacion($c['empresa']);
    // Fuera de los rangos del producto → 422 sin cambiar estado.
    expect(fn () => app(Contraproponer::class)->ejecutar($s, ['monto' => '50000.00', 'plazo' => 12, 'frecuencia' => 'mensual', 'motivo' => 'Ajuste'], $facultado))
        ->toThrow(ErrorOriginacion::class);
    expect($s->fresh()->estado)->toBe(EstadoSolicitud::Dictaminada);

    $cp = app(Contraproponer::class)->ejecutar($s, ['monto' => '10000.00', 'plazo' => 12, 'frecuencia' => 'mensual', 'motivo' => 'Capacidad de pago ajustada'], $facultado);
    // Re-simulado con la versión de la solicitud: 10,000 / 12 meses / 12 % → 888.49.
    expect((string) $cp->cuota_periodica)->toBe('888.49')
        ->and((string) $cp->total_pagos)->toBe('10661.86')
        ->and((string) $cp->cat_porcentaje)->toBe('12.7')
        ->and($s->fresh()->estado)->toBe(EstadoSolicitud::Contrapropuesta);

    app(ResponderContrapropuesta::class)->ejecutar($s, true, $c['usuario']);
    $s->refresh();
    expect($s->estado)->toBe(EstadoSolicitud::AceptadaPorCliente)->and($s->ronda_aprobacion)->toBe(2);

    aprobarConNuevo($s, $c['empresa']);
    $cond = CondicionesAprobadas::query()->where('solicitud_credito_id', $s->id)->firstOrFail();
    expect((string) $cond->monto)->toBe('10000.00')
        ->and((string) $cond->cuota_nivelada)->toBe('888.49')
        ->and($cond->contrapropuesta_id)->toBe($cp->id)
        ->and(Contrapropuesta::query()->whereKey($cp->id)->value('estado'))->toBe('aceptada');
});

it('el rechazo de la contrapropuesta por el cliente cierra la solicitud', function () {
    $c = $this->ctx;
    $s = capturar($this->cliente, $this->producto, $c['sucursal'], $c['usuario']);
    llevarADictaminada($s, $c['usuario'], $c['empresa']);
    app(Contraproponer::class)->ejecutar($s, ['monto' => '8000.00', 'plazo' => 10, 'frecuencia' => 'mensual', 'motivo' => 'Monto menor'], usuarioOriginacion($c['empresa']));
    app(ResponderContrapropuesta::class)->ejecutar($s, false, $c['usuario']);

    expect($s->fresh()->estado)->toBe(EstadoSolicitud::RechazadaPorCliente);
});

it('excepciones de política: exigen permiso, justificación y quedan auditadas antes de aprobar', function () {
    $c = $this->ctx;
    $c['exposicion']->creditos = 3;
    $c['exposicion']->saldo = '50000.00';
    [$producto] = productoOriginacion($c['usuario'], ['politicas' => ['max_creditos_activos' => 1, 'max_exposicion' => '20000.00']]);
    $s = capturar($this->cliente, $producto, $c['sucursal'], $c['usuario']);
    llevarADictaminada($s, $c['usuario'], $c['empresa']);

    $aprobador = usuarioOriginacion($c['empresa']);
    try {
        app(AprobarSolicitud::class)->ejecutar($s, $aprobador);
        $this->fail('Debió exigir excepción');
    } catch (ErrorOriginacion $e) {
        expect($e->codigo)->toBe('excepcion_requerida')->and($e->errores)->toHaveKey('exposicion');
    }

    $autorizador = usuarioOriginacion($c['empresa']);
    // Sin permiso.
    $c['autorizador']->denegadosPorUsuario[$autorizador->id] = [Permisos::EXCEPCION_AUTORIZAR];
    expect(fn () => app(AutorizarExcepcionPolitica::class)->ejecutar($s, TipoExcepcion::Exposicion, str_repeat('Cliente con historial excelente. ', 2), $autorizador))
        ->toThrow(AuthorizationException::class);
    $c['autorizador']->denegadosPorUsuario = [];

    // Un tipo sin incumplimiento no se exceptúa.
    expect(fn () => app(AutorizarExcepcionPolitica::class)->ejecutar($s, TipoExcepcion::Garantias, str_repeat('Justificación suficiente para la prueba. ', 2), $autorizador))
        ->toThrow(ErrorOriginacion::class);

    $e = app(AutorizarExcepcionPolitica::class)->ejecutar($s, TipoExcepcion::Exposicion, 'Cliente con 6 ciclos sin atraso; garantía líquida del 30 %.', $autorizador);
    expect($e->autorizada_por)->toBe($autorizador->id)
        ->and(DB::table('bitacoras_auditoria')->where('accion', 'originacion.excepcion.autorizada')->exists())->toBeTrue();

    // Justificación corta: el CHECK de la tabla la rechaza aun saltando la API.
    expect(fn () => DB::transaction(fn () => DB::table('excepciones_politica')->insert([
        'uuid' => (string) Str::uuid(), 'empresa_id' => $c['empresa']->id, 'solicitud_credito_id' => $s->id, 'ronda_aprobacion' => 1,
        'tipo' => 'elegibilidad', 'incumplimiento' => 'x', 'justificacion' => 'corta', 'autorizada_por' => $autorizador->id, 'autorizada_en' => now(),
    ])))->toThrow(QueryException::class);

    app(AprobarSolicitud::class)->ejecutar($s, $aprobador);
    expect($s->fresh()->estado)->toBe(EstadoSolicitud::Aprobada)
        ->and(ExcepcionPolitica::query()->where('solicitud_credito_id', $s->id)->count())->toBe(1);
});

it('lista las sesiones de comité abiertas (bandeja del comité) y por estado', function () {
    [$sesion] = comiteConMiembros($this->ctx);

    $this->getJson('/api/v1/originacion/sesiones-comite')->assertOk()
        ->assertJsonPath('data.0.uuid', $sesion->uuid)->assertJsonPath('meta.hay_mas', false);
    $this->getJson('/api/v1/originacion/sesiones-comite?estado=cerrada')->assertOk()->assertJsonCount(0, 'data');
});
