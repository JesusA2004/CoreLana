<?php

use App\Dominios\Fondeo\Modelos\FuenteFondeo;
use App\Dominios\Grupos\Modelos\GrupoSolidario;
use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Originacion\Acciones\EnviarARevision;
use App\Dominios\Originacion\Acciones\GenerarContrato;
use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Modelos\AprobacionCredito;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Originacion\Modelos\VerificacionSolicitud;
use App\Dominios\Originacion\Permisos;
use App\Dominios\Personas\Acciones\GestionarBloqueos;
use App\Dominios\Personas\Enums\TipoBloqueo;
use App\Dominios\Personas\Modelos\Cliente;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/Soporte/apoyo.php';

beforeEach(function () {
    $this->ctx = prepararOriginacion($this);
    [$this->producto, $this->version] = productoOriginacion($this->ctx['usuario']);
    $this->cliente = clienteOriginacion($this->ctx['sucursal']);
});

it('captura por API con los campos de paridad Lendus y los expone (uuid, decimales como cadena)', function () {
    $c = $this->ctx;
    $promotor = usuarioOriginacion($c['empresa']);
    $coordinador = usuarioOriginacion($c['empresa']);
    $fuente = FuenteFondeo::factory()->capitalPropio()->create();
    $grupo = GrupoSolidario::factory()->create(['sucursal_id' => $c['sucursal']->id]);
    $ruta = Ruta::factory()->enSucursal($c['sucursal'])->create();

    $r = $this->postJson('/api/v1/originacion/solicitudes', payloadSolicitud($this->cliente, $this->producto, $c['sucursal'], [
        'promotor' => $promotor->uuid,
        'coordinador' => $coordinador->uuid,
        'origen_credito' => 'refinanciamiento',
        'fuente_fondeo_uuid' => $fuente->uuid,
        'grupo_uuid' => $grupo->uuid,
        'ruta_uuid' => $ruta->uuid,
        'medio_divulgacion' => 'volanteo',
        'subestatus' => 'espera-docs',
        'etiquetas' => ['vip', 'feria-2026'],
    ]), claveIdem());

    $r->assertCreated()
        ->assertJsonPath('data.estado', 'captura')
        ->assertJsonPath('data.monto_solicitado', '10000.00')
        ->assertJsonPath('data.promotor', $promotor->uuid)
        ->assertJsonPath('data.coordinador', $coordinador->uuid)
        ->assertJsonPath('data.capturado_por', $c['usuario']->uuid)
        ->assertJsonPath('data.origen_credito', 'refinanciamiento')
        ->assertJsonPath('data.fuente_fondeo_uuid', $fuente->uuid)
        ->assertJsonPath('data.grupo_uuid', $grupo->uuid)
        ->assertJsonPath('data.ruta_uuid', $ruta->uuid)
        ->assertJsonPath('data.subestatus', 'espera-docs')
        ->assertJsonPath('data.etiquetas', ['feria-2026', 'vip'])
        ->assertJsonPath('data.producto.uuid', $this->producto->uuid)
        ->assertJsonPath('data.version_producto.uuid', $this->version->uuid);
    expect($r->json('data'))->not->toHaveKey('id');

    // Etiquetas y subestatus después de la captura.
    $uuid = $r->json('data.uuid');
    $this->postJson("/api/v1/originacion/solicitudes/{$uuid}/etiquetas", ['agregar' => ['urgente'], 'quitar' => ['vip']])
        ->assertOk()->assertJsonPath('data.etiquetas', ['feria-2026', 'urgente']);
    $this->postJson("/api/v1/originacion/solicitudes/{$uuid}/subestatus", ['subestatus' => 'validando'])
        ->assertOk()->assertJsonPath('data.subestatus', 'validando');
    $this->postJson("/api/v1/originacion/solicitudes/{$uuid}/etiquetas", ['agregar' => ['Con Espacios']])->assertUnprocessable();

    // Filtros del listado.
    capturar(clienteOriginacion($c['sucursal']), $this->producto, $c['sucursal'], $c['usuario']);
    $this->getJson('/api/v1/originacion/solicitudes?promotor='.$promotor->uuid)->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/originacion/solicitudes?etiqueta=urgente')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/originacion/solicitudes?subestatus=validando')->assertOk()->assertJsonCount(1, 'data');
    $this->getJson('/api/v1/originacion/solicitudes?estado=captura&por_pagina=1')->assertOk()->assertJsonCount(1, 'data')->assertJsonStructure(['meta' => ['next_cursor']]);
});

it('rechaza montos enviados como número, catálogos inválidos y fechas incoherentes', function () {
    $c = $this->ctx;
    $base = payloadSolicitud($this->cliente, $this->producto, $c['sucursal']);
    $this->postJson('/api/v1/originacion/solicitudes', ['monto' => 10000.5] + $base, claveIdem())->assertUnprocessable()->assertJsonValidationErrors('monto');
    $this->postJson('/api/v1/originacion/solicitudes', ['origen_credito' => 'otro'] + $base, claveIdem())->assertUnprocessable()->assertJsonValidationErrors('origen_credito');
    $this->postJson('/api/v1/originacion/solicitudes', ['fecha_primer_pago_estimada' => '2026-01-01'] + $base, claveIdem())->assertUnprocessable();
    // Fuera de rango del producto (máximo 20,000): rechazo de negocio.
    $this->postJson('/api/v1/originacion/solicitudes', ['monto' => '25000.00'] + $base, claveIdem())->assertUnprocessable()->assertJsonPath('codigo', 'verificacion_rechazada');
    // Sin Idempotency-Key.
    $this->postJson('/api/v1/originacion/solicitudes', $base)->assertStatus(428);
    expect(SolicitudCredito::query()->count())->toBe(0);
});

it('la misma Idempotency-Key devuelve el mismo resultado; con otro contenido responde 409', function () {
    $c = $this->ctx;
    $clave = claveIdem();
    $payload = payloadSolicitud($this->cliente, $this->producto, $c['sucursal']);

    $primera = $this->postJson('/api/v1/originacion/solicitudes', $payload, $clave)->assertCreated();
    $segunda = $this->postJson('/api/v1/originacion/solicitudes', $payload, $clave)->assertOk()->assertHeader('Idempotent-Replayed', 'true');
    expect($segunda->json('data.uuid'))->toBe($primera->json('data.uuid'))->not->toBeNull()
        ->and($segunda->json('data.folio'))->toBe($primera->json('data.folio'))
        ->and(SolicitudCredito::query()->count())->toBe(1);

    $this->postJson('/api/v1/originacion/solicitudes', ['monto' => '9000.00'] + $payload, $clave)->assertStatus(409);
    expect(SolicitudCredito::query()->count())->toBe(1);
});

it('aprobar dos veces con la misma clave repite la respuesta; otra clave sobre una aprobada falla limpio', function () {
    $c = $this->ctx;
    $s = capturar($this->cliente, $this->producto, $c['sucursal'], $c['usuario']);
    llevarADictaminada($s, $c['usuario'], $c['empresa']);
    $aprobador = usuarioOriginacion($c['empresa']);
    Sanctum::actingAs($aprobador);
    $clave = claveIdem();

    $a = $this->postJson("/api/v1/originacion/solicitudes/{$s->uuid}/aprobar", ['comentario' => 'Procede'], $clave)->assertCreated()
        ->assertJsonPath('aprobacion.estado', 'aprobada')
        ->assertJsonPath('data.estado', 'aprobada');
    $b = $this->postJson("/api/v1/originacion/solicitudes/{$s->uuid}/aprobar", ['comentario' => 'Procede'], $clave)->assertOk();
    expect($b->json('aprobacion'))->toEqual($a->json('aprobacion'))->and($b->json('data.uuid'))->toBe($a->json('data.uuid'));

    $this->postJson("/api/v1/originacion/solicitudes/{$s->uuid}/aprobar", ['comentario' => 'Procede'], claveIdem())
        ->assertStatus(409)->assertJsonPath('codigo', 'transicion_invalida');
    expect(AprobacionCredito::query()->where('solicitud_credito_id', $s->id)->count())->toBe(1);
});

it('una persona bloqueada no puede originar: 422 y la verificación queda registrada', function () {
    $c = $this->ctx;
    /** @var Persona $persona */
    $persona = Persona::query()->findOrFail($this->cliente->persona_id);
    app(GestionarBloqueos::class)->bloquear($persona, TipoBloqueo::Fraude, 'Documentación apócrifa', autorizadoPor: $c['usuario']->id);

    $this->postJson('/api/v1/originacion/solicitudes', payloadSolicitud($this->cliente, $this->producto, $c['sucursal']), claveIdem())
        ->assertUnprocessable()->assertJsonPath('codigo', 'persona_bloqueada');

    expect(SolicitudCredito::query()->count())->toBe(0);
    $registro = VerificacionSolicitud::query()->where('cliente_id', $this->cliente->id)->where('tipo', 'bloqueos')->firstOrFail();
    expect($registro->solicitud_credito_id)->toBeNull()
        ->and($registro->resultado->value)->toBe('rechazada')
        ->and($registro->momento->value)->toBe('captura');
});

it('conflicto de interés: el capturista no puede originar un crédito para sí mismo', function () {
    $c = $this->ctx;
    $c['usuario']->forceFill(['persona_id' => $this->cliente->persona_id])->save();

    $this->postJson('/api/v1/originacion/solicitudes', payloadSolicitud($this->cliente, $this->producto, $c['sucursal']), claveIdem())
        ->assertUnprocessable()->assertJsonPath('codigo', 'conflicto_interes');
    expect(SolicitudCredito::query()->count())->toBe(0)
        ->and(VerificacionSolicitud::query()->where('tipo', 'conflicto_interes')->where('resultado', 'rechazada')->exists())->toBeTrue();
});

it('aísla por empresa: la solicitud de otra empresa no se ve ni se opera', function () {
    $c = $this->ctx;
    $propia = capturar($this->cliente, $this->producto, $c['sucursal'], $c['usuario']);

    $otra = Empresa::factory()->create();
    $ajena = app(ContextoEmpresa::class)->ejecutarEn($otra->id, function () {
        $u = usuarioOriginacion(Empresa::query()->latest('id')->firstOrFail());
        [$p] = productoOriginacion($u);
        $sucursal = Sucursal::factory()->create();

        return capturar(clienteOriginacion($sucursal), $p, $sucursal, $u);
    });
    app(ContextoEmpresa::class)->establecer($c['empresa']->id);

    $this->getJson("/api/v1/originacion/solicitudes/{$ajena->uuid}")->assertNotFound();
    $this->postJson("/api/v1/originacion/solicitudes/{$ajena->uuid}/enviar_a_revision")->assertNotFound();
    $this->getJson('/api/v1/originacion/solicitudes')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.uuid', $propia->uuid);
    // Un cliente de otra empresa no puede usarse al capturar.
    $clienteAjeno = app(ContextoEmpresa::class)->ejecutarEn($otra->id, fn () => Cliente::query()->firstOrFail());
    $this->postJson('/api/v1/originacion/solicitudes', payloadSolicitud($clienteAjeno, $this->producto, $c['sucursal']), claveIdem())
        ->assertUnprocessable()->assertJsonValidationErrors('cliente');
});

it('niega cada acción sin su permiso (403) sin modificar nada', function () {
    $c = $this->ctx;
    $s = capturar($this->cliente, $this->producto, $c['sucursal'], $c['usuario']);
    $c['autorizador']->denegados = [Permisos::SOLICITUD_CREAR, Permisos::SOLICITUD_VER, Permisos::SOLICITUD_ENVIAR_A_REVISION, Permisos::SOLICITUD_CANCELAR, Permisos::PROSPECTO_CREAR, Permisos::METRICAS_VER];

    $this->postJson('/api/v1/originacion/solicitudes', payloadSolicitud($this->cliente, $this->producto, $c['sucursal']), claveIdem())->assertForbidden();
    $this->getJson("/api/v1/originacion/solicitudes/{$s->uuid}")->assertForbidden();
    $this->getJson('/api/v1/originacion/solicitudes')->assertForbidden();
    $this->postJson("/api/v1/originacion/solicitudes/{$s->uuid}/enviar_a_revision")->assertForbidden();
    $this->postJson("/api/v1/originacion/solicitudes/{$s->uuid}/cancelar", ['motivo' => 'Sin interés'])->assertForbidden();
    $this->postJson('/api/v1/originacion/prospectos', ['nombre_completo' => 'Ana Ruiz', 'origen' => 'web'], claveIdem())->assertForbidden();
    $this->getJson('/api/v1/originacion/metricas/tiempos-por-estado')->assertForbidden();

    expect($s->fresh()->estado)->toBe(EstadoSolicitud::Captura)
        ->and(SolicitudCredito::query()->count())->toBe(1);
});

it('prospectos: alta idempotente, edición, conversión a cliente vía Personas y descarte', function () {
    $c = $this->ctx;
    $alta = $this->postJson('/api/v1/originacion/prospectos', [
        'nombre_completo' => 'María Fernanda Soto', 'origen' => 'referido', 'telefono' => '5512345678', 'monto_interes' => '8000.00',
    ], claveIdem())->assertCreated();
    $uuid = $alta->json('data.uuid');
    expect($alta->json('data.telefono'))->not->toBe('5512345678')->toEndWith('78');

    $this->patchJson("/api/v1/originacion/prospectos/{$uuid}", ['estado' => 'calificado'])->assertOk()->assertJsonPath('data.estado', 'calificado');
    $conv = $this->postJson("/api/v1/originacion/prospectos/{$uuid}/convertir", ['datos_persona' => [
        'tipo' => 'fisica', 'nombres' => 'María Fernanda', 'primer_apellido' => 'Soto', 'fecha_nacimiento' => '1988-04-02',
    ]])->assertOk()->assertJsonPath('data.estado', 'convertido');
    expect($conv->json('data.cliente'))->not->toBeNull();
    $this->postJson("/api/v1/originacion/prospectos/{$uuid}/descartar", ['motivo' => 'Duplicado'])->assertStatus(409);

    $otro = $this->postJson('/api/v1/originacion/prospectos', ['nombre_completo' => 'Luis Ortega', 'origen' => 'web'], claveIdem())->json('data.uuid');
    $this->postJson("/api/v1/originacion/prospectos/{$otro}/descartar", ['motivo' => 'Sin interés'])->assertOk()->assertJsonPath('data.estado', 'descartado');
    $this->getJson('/api/v1/originacion/prospectos?estado=descartado')->assertOk()->assertJsonCount(1, 'data');
});

it('simulación previa con la versión vigente y descarga del contrato por URL temporal', function () {
    $c = $this->ctx;
    $this->postJson('/api/v1/originacion/simulaciones', [
        'producto' => $this->producto->uuid, 'cliente' => $this->cliente->uuid, 'monto' => '10000.00', 'plazo' => 12, 'frecuencia' => 'mensual', 'fecha_desembolso' => '2026-01-15',
    ])->assertOk()->assertJsonPath('data.cuota_nivelada', '888.49')->assertJsonPath('data.cat_porcentaje', '12.7');

    $s = capturar($this->cliente, $this->producto, $c['sucursal'], $c['usuario']);
    llevarADictaminada($s, $c['usuario'], $c['empresa']);
    aprobarConNuevo($s, $c['empresa']);
    $contrato = app(GenerarContrato::class)->ejecutar($s, $c['usuario']);

    $this->getJson("/api/v1/originacion/solicitudes/{$s->uuid}")->assertOk()
        ->assertJsonPath('data.contrato.uuid', $contrato->uuid)
        ->assertJsonPath('data.condiciones_aprobadas.cuota_nivelada', '888.49')
        ->assertJsonPath('data.estado', 'contrato_generado');

    $d = $this->getJson("/api/v1/originacion/contratos/{$contrato->uuid}/descargar")->assertOk();
    expect($d->json('data.url'))->toBeString()->toContain('contratos')
        ->and($d->json('data.hash_sha256'))->toBe($contrato->hash_sha256);
});

it('métricas: tiempos por estado desde el historial', function () {
    $c = $this->ctx;
    config(['originacion.conexion_metricas' => config('database.default')]);
    $s = capturar($this->cliente, $this->producto, $c['sucursal'], $c['usuario']);
    $this->travel(5)->hours();
    app(EnviarARevision::class)->ejecutar($s, $c['usuario']);

    $r = $this->getJson('/api/v1/originacion/metricas/tiempos-por-estado')->assertOk();
    $captura = collect($r->json('data'))->firstWhere('estado', 'captura');
    expect($captura['estancias'])->toBe(1)->and($captura['horas_promedio'])->toBe('5.00');
});
