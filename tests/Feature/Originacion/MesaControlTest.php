<?php

use App\Dominios\Originacion\Acciones\EnviarARevision;
use App\Dominios\Originacion\Acciones\GestionarMotivosRechazo;
use App\Dominios\Originacion\Acciones\RechazarSolicitud;
use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Excepciones\ErrorOriginacion;
use App\Dominios\Originacion\Modelos\DevolucionSolicitud;
use App\Dominios\Originacion\Modelos\RechazoSolicitud;
use App\Dominios\Originacion\Permisos;
use App\Dominios\Personas\Modelos\Persona;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/Soporte/apoyo.php';

beforeEach(function () {
    $this->ctx = prepararOriginacion($this);
    [$this->producto] = productoOriginacion($this->ctx['usuario']);
    $this->cliente = clienteOriginacion($this->ctx['sucursal']);
    $this->motivo = app(GestionarMotivosRechazo::class)->crear(['clave' => 'ingresos_no_comprobables', 'nombre' => 'Ingresos no comprobables', 'categoria' => 'capacidad_pago'], $this->ctx['usuario']);
});

it('mesa de control devuelve al promotor con observaciones; se corrige y se reenvía', function () {
    $c = $this->ctx;
    $s = capturar($this->cliente, $this->producto, $c['sucursal'], $c['usuario']);
    app(EnviarARevision::class)->ejecutar($s, $c['usuario']);
    $mesa = usuarioOriginacion($c['empresa']);

    // Fuera de captura/devuelta no se edita.
    $this->patchJson("/api/v1/originacion/solicitudes/{$s->uuid}", ['monto' => '9000.00'])->assertStatus(409);

    Sanctum::actingAs($mesa);
    $this->postJson("/api/v1/originacion/solicitudes/{$s->uuid}/devolver", ['observaciones' => 'Falta comprobante de domicilio vigente'])
        ->assertOk()->assertJsonPath('data.estado', 'devuelta_a_promotor');

    Sanctum::actingAs($c['usuario']);
    $this->patchJson("/api/v1/originacion/solicitudes/{$s->uuid}", ['monto' => '9000.00', 'plazo' => 10])
        ->assertOk()->assertJsonPath('data.monto_solicitado', '9000.00');
    $this->postJson("/api/v1/originacion/solicitudes/{$s->uuid}/enviar_a_revision")->assertOk()->assertJsonPath('data.estado', 'en_mesa_control');

    $detalle = $this->getJson("/api/v1/originacion/solicitudes/{$s->uuid}")->assertOk();
    expect($detalle->json('data.devoluciones'))->toHaveCount(1)
        ->and($detalle->json('data.devoluciones.0.estado_origen'))->toBe('en_mesa_control')
        ->and($detalle->json('data.devoluciones.0.devuelto_por'))->toBe($mesa->uuid);

    $d = DevolucionSolicitud::query()->firstOrFail();
    expect(fn () => DB::transaction(fn () => DB::update('UPDATE devoluciones_solicitud SET observaciones = ? WHERE id = ?', ['otra cosa', $d->id])))
        ->toThrow(QueryException::class);
});

it('rechazo con motivo de catálogo: inmutable, auditado y visible al volver a solicitar la misma persona', function () {
    $c = $this->ctx;
    $s = capturar($this->cliente, $this->producto, $c['sucursal'], $c['usuario']);
    app(EnviarARevision::class)->ejecutar($s, $c['usuario']);
    $mesa = usuarioOriginacion($c['empresa']);
    Sanctum::actingAs($mesa);

    // Motivo obligatorio.
    $this->postJson("/api/v1/originacion/solicitudes/{$s->uuid}/rechazar", ['comentario' => 'Sin motivo'])->assertUnprocessable()->assertJsonValidationErrors('motivo_rechazo');
    $this->postJson("/api/v1/originacion/solicitudes/{$s->uuid}/rechazar", ['motivo_rechazo' => $this->motivo->uuid, 'comentario' => 'Recibos de nómina alterados'])
        ->assertOk()->assertJsonPath('data.estado', 'rechazada');

    $r = RechazoSolicitud::query()->firstOrFail();
    expect($r->instancia)->toBe('mesa_control')
        ->and($r->categoria)->toBe('capacidad_pago')
        ->and($r->motivo_clave)->toBe('ingresos_no_comprobables')
        ->and($r->rechazado_por)->toBe($mesa->id)
        ->and($r->persona_id)->toBe($s->persona_id)
        ->and(DB::table('bitacoras_auditoria')->where('accion', 'originacion.solicitud.rechazada')->exists())->toBeTrue();
    expect(fn () => DB::transaction(fn () => DB::update('UPDATE rechazos_solicitud SET comentario = ? WHERE id = ?', ['cambiado', $r->id])))
        ->toThrow(QueryException::class);

    // Nueva solicitud de la misma persona: el detalle muestra el rechazo previo.
    Sanctum::actingAs($c['usuario']);
    $nueva = capturar($this->cliente, $this->producto, $c['sucursal'], $c['usuario']);
    $detalle = $this->getJson("/api/v1/originacion/solicitudes/{$nueva->uuid}")->assertOk();
    expect($detalle->json('data.rechazos_previos'))->toHaveCount(1)
        ->and($detalle->json('data.rechazos_previos.0.folio'))->toBe($s->folio)
        ->and($detalle->json('data.rechazos_previos.0.categoria'))->toBe('capacidad_pago')
        ->and($detalle->json('data.rechazos_previos.0.comentario'))->toBe('Recibos de nómina alterados');

    $persona = Persona::query()->findOrFail($s->persona_id);
    $this->getJson("/api/v1/originacion/personas/{$persona->uuid}/rechazos")->assertOk()
        ->assertJsonCount(1, 'data')->assertJsonPath('data.0.rechazado_por', $mesa->uuid);
});

it('catálogo de motivos configurable por empresa; inactivos no se usan', function () {
    $c = $this->ctx;
    $this->postJson('/api/v1/originacion/motivos-rechazo', ['clave' => 'pld_coincidencia', 'nombre' => 'Coincidencia en listas', 'categoria' => 'pld'])->assertCreated();
    $this->postJson('/api/v1/originacion/motivos-rechazo', ['clave' => 'pld_coincidencia', 'nombre' => 'Duplicado', 'categoria' => 'pld'])->assertUnprocessable();
    $this->postJson('/api/v1/originacion/motivos-rechazo', ['clave' => 'otro_x', 'nombre' => 'X', 'categoria' => 'inventada'])->assertUnprocessable();
    $this->patchJson("/api/v1/originacion/motivos-rechazo/{$this->motivo->uuid}", ['activo' => false])->assertOk()->assertJsonPath('data.activo', false);
    $this->getJson('/api/v1/originacion/motivos-rechazo')->assertOk()->assertJsonCount(1, 'data');

    $s = capturar($this->cliente, $this->producto, $c['sucursal'], $c['usuario']);
    app(EnviarARevision::class)->ejecutar($s, $c['usuario']);
    expect(fn () => app(RechazarSolicitud::class)->ejecutar($s, usuarioOriginacion($c['empresa']), $this->motivo->fresh(), 'Motivo inactivo'))
        ->toThrow(ErrorOriginacion::class);

    $c['autorizador']->denegados = [Permisos::MOTIVO_RECHAZO_GESTIONAR, Permisos::SOLICITUD_DEVOLVER];
    $this->postJson('/api/v1/originacion/motivos-rechazo', ['clave' => 'nuevo', 'nombre' => 'N', 'categoria' => 'otro'])->assertForbidden();
    $this->postJson("/api/v1/originacion/solicitudes/{$s->uuid}/devolver", ['observaciones' => 'Corregir datos'])->assertForbidden();
    expect($s->fresh()->estado)->toBe(EstadoSolicitud::EnMesaControl);
});
