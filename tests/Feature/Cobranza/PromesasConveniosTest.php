<?php

use App\Dominios\Cobranza\Datos\DatosPromesa;
use App\Dominios\Cobranza\Escuchas\EvaluarCumplimientoPorPago;
use App\Dominios\Cobranza\Http\Recursos\PresentadorCobranza;
use App\Dominios\Cobranza\Modelos\ConvenioPago;
use App\Dominios\Cobranza\Modelos\PromesaPago;
use App\Dominios\Cobranza\Servicios\EvaluadorCumplimiento;
use App\Dominios\Cobranza\Servicios\ServicioPromesas;
use App\Nucleo\Documentos\DocumentoGenerado;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/Soporte/escenario.php';

/*
 * Promesas (tolerancia por omisión 1 día ⇒ fecha límite = compromiso + 1) y convenios (tolerancia 2 días).
 * Todos los importes son a mano sobre el crédito base (cuota 1 = 888.49 con vencimiento 2026-02-15).
 */

beforeEach(function () {
    $this->c = cobEscenario($this);
});

it('evalúa promesas con tolerancia: parcial, cumplida por evento de pago e incumplida', function () {
    $c = $this->c;
    $x = cobCredito($c, $c['gestor_a'], $c['ruta_1']);
    $y = cobCredito($c, $c['gestor_a'], $c['ruta_1']);
    $z = cobCredito($c, $c['gestor_a'], $c['ruta_1']);
    $servicio = app(ServicioPromesas::class);

    cobHoy('2026-02-10');
    [$px] = $servicio->registrar($c['gestor_a'], $x, new DatosPromesa('888.49', '2026-02-15'), 'visita');
    [$py] = $servicio->registrar($c['gestor_a'], $y, new DatosPromesa('300.00', '2026-02-15'), 'llamada');
    [$pz] = $servicio->registrar($c['gestor_a'], $z, new DatosPromesa('100.00', '2026-02-15'), 'llamada');
    expect($px->fechaLimite()->toDateString())->toBe('2026-02-16');

    // 2026-02-16 (último día de tolerancia): X paga 500.00 (< 888.49), Y paga 300.00 (= monto).
    cobHoy('2026-02-16');
    cobPagar($x, '500.00', '2026-02-16', $c['gestor_a']);
    cobPagar($y, '300.00', '2026-02-16', $c['gestor_a']);
    $entregados = cobEntregar(app(EvaluarCumplimientoPorPago::class), EvaluarCumplimientoPorPago::TIPOS);
    expect($entregados)->toBeGreaterThanOrEqual(2);

    expect($py->fresh()->estado->value)->toBe('cumplida')
        ->and((string) $py->fresh()->monto_pagado)->toBe('300.00')
        ->and($px->fresh()->estado->value)->toBe('pendiente')   // aún dentro de la tolerancia
        ->and($pz->fresh()->estado->value)->toBe('pendiente');

    // Reentregar los mismos eventos no cambia nada (una vez por evento).
    cobEntregar(app(EvaluarCumplimientoPorPago::class), EvaluarCumplimientoPorPago::TIPOS);
    expect(DB::table('historial_promesas_pago')->where('promesa_id', $py->id)->count())->toBe(2); // registro + cumplida

    // Un pago con fecha valor posterior a la fecha límite no cuenta para la promesa de Z.
    cobHoy('2026-02-17');
    cobPagar($z, '100.00', '2026-02-17', $c['gestor_a']);
    $r = app(EvaluadorCumplimiento::class)->evaluarVencidas();
    expect($r['promesas'])->toBe(2)
        ->and($px->fresh()->estado->value)->toBe('parcial')
        ->and((string) $px->fresh()->monto_pagado)->toBe('500.00')
        ->and($pz->fresh()->estado->value)->toBe('incumplida')
        ->and((string) $pz->fresh()->monto_pagado)->toBe('0.00');

    // Alertas de promesa (parcial e incumplida) al gestor; estados finales inmutables.
    expect(DB::table('alertas_cobranza')->where('tipo', 'promesa_incumplida')->count())->toBe(2)
        ->and(DB::table('eventos_outbox')->where('tipo', 'cobranza.promesa_incumplida')->count())->toBe(2);
    expect(fn () => DB::transaction(fn () => DB::table('promesas_pago')->where('id', $px->id)->update(['estado' => 'cumplida'])))->toThrow(QueryException::class);
});

it('una promesa nueva reemplaza a la pendiente y la cancelación exige estado pendiente', function () {
    $c = $this->c;
    $x = cobCredito($c, $c['gestor_a'], $c['ruta_1']);
    cobHoy('2026-02-10');
    $servicio = app(ServicioPromesas::class);
    [$p1] = $servicio->registrar($c['gestor_a'], $x, new DatosPromesa('200.00', '2026-02-15'), 'visita');
    [$p2, $repetida, $obs] = $servicio->registrar($c['gestor_a'], $x, new DatosPromesa('250.00', '2026-02-18'), 'visita');

    expect($repetida)->toBeFalse()
        ->and($obs[0]['codigo'])->toBe('promesa_reemplazada')
        ->and($p1->fresh()->estado->value)->toBe('cancelada')
        ->and(PromesaPago::query()->where('credito_id', $x->id)->where('estado', 'pendiente')->count())->toBe(1);

    $this->postJson("/api/v1/cobranza/promesas/{$p2->uuid}/cancelar", ['motivo' => 'Cliente renegoció'])->assertOk()->assertJsonPath('data.estado', 'cancelada');
    $this->postJson("/api/v1/cobranza/promesas/{$p2->uuid}/cancelar", ['motivo' => 'Otra vez'])->assertStatus(409);
});

it('convenio: alta, segregación al autorizar, PDF, cumplimiento acumulado y ruptura con alerta', function () {
    $c = $this->c;
    $x = cobCredito($c, $c['gestor_a'], $c['ruta_1']);
    cobHoy('2026-03-01');

    Sanctum::actingAs($c['gestor_a']);
    $r = $this->postJson('/api/v1/cobranza/convenios', [
        'credito_uuid' => $x->uuid, 'motivo' => 'Atraso por enfermedad',
        'pagos' => [['fecha' => '2026-03-05', 'monto' => '400.00'], ['fecha' => '2026-03-12', 'monto' => '400.00']],
    ])->assertCreated()
        ->assertJsonPath('data.estado', 'pendiente_autorizacion')
        ->assertJsonPath('data.monto_total', '800.00')
        ->assertJsonPath('data.folio', 'CNV-000001')
        ->assertJsonPath('data.numero_contrato', $x->numero_contrato);
    $uuid = $r->json('data.uuid');
    // Nombre del titular enmascarado: nombre de pila + iniciales de apellidos.
    $nombre = (string) DB::table('personas')->where('id', $x->persona_id)->value('nombre_completo');
    expect($r->json('data.cliente_nombre'))->toBe(PresentadorCobranza::nombreEnmascarado($nombre))
        ->and($r->json('data.cliente_nombre'))->not->toBe($nombre)
        ->and(PresentadorCobranza::nombreEnmascarado('Juan Pérez García'))->toBe('Juan P. G.');

    // Nadie autoriza lo propio; un segundo convenio sobre el mismo crédito no procede.
    $this->postJson("/api/v1/cobranza/convenios/{$uuid}/autorizar")->assertForbidden();
    $this->postJson('/api/v1/cobranza/convenios', ['credito_uuid' => $x->uuid, 'motivo' => 'dup', 'pagos' => [['fecha' => '2026-03-20', 'monto' => '1.00']]])->assertStatus(409);
    $this->get("/api/v1/cobranza/convenios/{$uuid}/pdf")->assertStatus(409);

    Sanctum::actingAs($c['gerente']);
    $llamadasPrevias = count($c['pdf']->llamadas); // los contratos de crédito también generan PDF
    $this->postJson("/api/v1/cobranza/convenios/{$uuid}/autorizar")->assertOk()->assertJsonPath('data.estado', 'vigente');
    $convenio = ConvenioPago::query()->where('uuid', $uuid)->firstOrFail();
    expect($convenio->documento_uuid)->not->toBeNull()
        ->and(count($c['pdf']->llamadas))->toBe($llamadasPrevias + 1)
        ->and((string) $c['pdf']->ultimaLlamada()['html'])->toContain('CNV-000001')->toContain('Calendario de pagos acordado')->toContain('$400.00');
    // El PDF bajo demanda reutiliza el documento registrado (no regenera).
    $this->get("/api/v1/cobranza/convenios/{$uuid}/pdf")->assertOk()->assertHeader('Content-Type', 'application/pdf');
    expect(count($c['pdf']->llamadas))->toBe($llamadasPrevias + 1)
        ->and(DocumentoGenerado::query()->where('tipo', 'convenio_pago')->count())->toBe(1);

    // Pago 1 cubierto el 2026-03-05.
    cobHoy('2026-03-05');
    cobPagar($x, '400.00', '2026-03-05', $c['gestor_a']);
    cobEntregar(app(EvaluarCumplimientoPorPago::class), EvaluarCumplimientoPorPago::TIPOS);
    expect($convenio->fresh()->estado->value)->toBe('vigente')
        ->and(DB::table('pagos_convenio')->where('convenio_id', $convenio->id)->orderBy('numero')->pluck('estado')->all())->toBe(['cumplido', 'pendiente']);

    // 2026-03-14 = 03-12 + 2 días de tolerancia: aún no se rompe; el 03-15 sí.
    cobHoy('2026-03-14');
    app(EvaluadorCumplimiento::class)->evaluarVencidas();
    expect($convenio->fresh()->estado->value)->toBe('vigente');
    cobHoy('2026-03-15');
    app(EvaluadorCumplimiento::class)->evaluarVencidas();
    $convenio->refresh();
    expect($convenio->estado->value)->toBe('roto')
        ->and(DB::table('pagos_convenio')->where('convenio_id', $convenio->id)->where('numero', 2)->value('monto_cubierto'))->toBe('0.00')
        ->and(DB::table('alertas_cobranza')->where('tipo', 'convenio_roto')->count())->toBe(1)
        ->and(DB::table('historial_convenios_pago')->where('convenio_id', $convenio->id)->pluck('estado_nuevo')->all())->toBe(['pendiente_autorizacion', 'vigente', 'roto']);

    // Términos inmutables y estado final.
    expect(fn () => DB::transaction(fn () => DB::table('pagos_convenio')->where('convenio_id', $convenio->id)->where('numero', 1)->update(['monto' => '1.00'])))->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::table('convenios_pago')->where('id', $convenio->id)->update(['estado' => 'vigente'])))->toThrow(QueryException::class);
});

it('convenio cumplido con un pago que cubre el calendario y escalamiento a reestructura', function () {
    $c = $this->c;
    $x = cobCredito($c, $c['gestor_a'], $c['ruta_1']);
    $y = cobCredito($c, $c['gestor_a'], $c['ruta_1']);
    cobHoy('2026-03-01');
    Sanctum::actingAs($c['gestor_a']);
    $u1 = $this->postJson('/api/v1/cobranza/convenios', ['credito_uuid' => $x->uuid, 'motivo' => 'Convenio corto', 'pagos' => [['fecha' => '2026-03-05', 'monto' => '250.00']]])->json('data.uuid');
    $u2 = $this->postJson('/api/v1/cobranza/convenios', ['credito_uuid' => $y->uuid, 'motivo' => 'Requiere reestructura', 'pagos' => [['fecha' => '2026-03-05', 'monto' => '250.00']]])->json('data.uuid');
    Sanctum::actingAs($c['gerente']);
    $this->postJson("/api/v1/cobranza/convenios/{$u1}/autorizar")->assertOk();
    $this->postJson("/api/v1/cobranza/convenios/{$u2}/escalar", ['solicitud_reestructura_uuid' => '0195f0a0-0000-7000-8000-000000000001', 'motivo' => 'Capacidad de pago insuficiente'])
        ->assertOk()->assertJsonPath('data.estado', 'escalado')->assertJsonPath('data.solicitud_reestructura_uuid', '0195f0a0-0000-7000-8000-000000000001');

    cobHoy('2026-03-03');
    cobPagar($x, '250.00', '2026-03-03', $c['gestor_a']);
    cobEntregar(app(EvaluarCumplimientoPorPago::class), EvaluarCumplimientoPorPago::TIPOS);
    expect(ConvenioPago::query()->where('uuid', $u1)->firstOrFail()->estado->value)->toBe('cumplido');
});
