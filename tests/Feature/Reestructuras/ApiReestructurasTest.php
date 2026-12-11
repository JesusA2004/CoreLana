<?php

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Reestructuras\Excepciones\ErrorReestructura;
use App\Dominios\Reestructuras\Modelos\PoliticaReestructura;
use App\Dominios\Reestructuras\Modelos\SolicitudReestructura;
use App\Dominios\Reestructuras\Permisos;
use App\Dominios\Reestructuras\Servicios\ApoyoSolicitudes;
use App\Dominios\Reestructuras\Servicios\DocumentosReestructura;
use App\Nucleo\Documentos\EncabezadoDocumento;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;

require_once __DIR__.'/Soporte/apoyo.php';

beforeEach(function () {
    $this->c = prepararReestructuras($this);
    $this->credito = creditoActivo($this->c);
    Carbon::setTestNow('2026-03-01 10:00:00');
});

it('recorre el flujo completo por la API con uuid y montos como cadena', function () {
    $alta = $this->postJson('/api/v1/reestructuras/solicitudes', [
        'tipo' => 'reestructura', 'creditos' => [$this->credito->uuid], 'motivo' => 'Enfermedad del titular',
        'fecha_efectiva' => '2026-03-01', 'nuevo_plazo' => 18,
    ], claveIdem())->assertCreated();
    $uuid = $alta->json('data.uuid');
    expect($alta->json('data.folio'))->toStartWith('RE-')
        ->and($alta->json('data.dinero_nuevo'))->toBe('0.00')
        ->and($alta->json())->not->toHaveKey('data.id');

    $sim = $this->postJson("/api/v1/reestructuras/solicitudes/{$uuid}/simular", [])->assertCreated();
    expect($sim->json('data.nuevo_principal'))->toBe('10000.00')->and($sim->json('data.condiciones_nuevas.cuota'))->toBe('609.82');
    $this->postJson("/api/v1/reestructuras/solicitudes/{$uuid}/enviar-autorizacion")->assertOk()->assertJsonPath('data.estado', 'en_autorizacion');

    // Quien autoriza es otra persona (segregación).
    $gerente = usuarioOriginacion($this->c['empresa']);
    Sanctum::actingAs($gerente);
    $this->postJson("/api/v1/reestructuras/solicitudes/{$uuid}/autorizar", ['comentario' => 'Ok'])->assertOk()->assertJsonPath('data.estado', 'autorizada');
    Sanctum::actingAs($this->c['usuario']);

    // Simulación comparativa y convenio en PDF (generador falso: renderiza la vista Blade).
    $simUuid = $sim->json('data.uuid');
    $this->postJson("/api/v1/reestructuras/solicitudes/{$uuid}/simulaciones/{$simUuid}/pdf")->assertCreated();
    expect($this->c['pdf']->ultimaLlamada()['vista'])->toBe('pdf.reestructuras.simulacion');
    $this->postJson("/api/v1/reestructuras/solicitudes/{$uuid}/convenio")->assertCreated()->assertJsonPath('data.tipo', 'convenio_reestructura');
    $llamada = $this->c['pdf']->ultimaLlamada();
    expect($llamada['vista'])->toBe('pdf.reestructuras.convenio')
        ->and($llamada['html'] ?? '')->toContain('609.82')
        ->and(implode(' ', $llamada['datos']['clausulas']))->toContain($this->credito->numero_contrato);

    $this->postJson("/api/v1/reestructuras/solicitudes/{$uuid}/aplicar", [])->assertStatus(428);
    $this->postJson("/api/v1/reestructuras/solicitudes/{$uuid}/aplicar", [], claveIdem())->assertCreated()
        ->assertJsonPath('data.solicitud.estado', 'aplicada')
        ->assertJsonPath('data.resultado.credito.nuevo_principal', '10000.00');
    $this->getJson("/api/v1/reestructuras/solicitudes/{$uuid}")->assertOk()
        ->assertJsonPath('data.historial.4.estado_nuevo', 'aplicada');
    $this->getJson("/api/v1/reestructuras/creditos/{$this->credito->uuid}/registros")->assertOk()->assertJsonPath('data.0.tipo', 'reestructura');
    $this->getJson("/api/v1/reestructuras/creditos/{$this->credito->uuid}/arbol")->assertOk()->assertJsonPath('data.relaciones.0.tipo', 'reestructura');
    $this->getJson('/api/v1/reestructuras/solicitudes?numero_contrato='.$this->credito->numero_contrato)->assertOk()->assertJsonPath('meta.total', 1);
});

it('sustituye solo marcadores permitidos en las cláusulas y escapa el HTML', function () {
    $this->putJson('/api/v1/reestructuras/politica', [
        'clausulas_convenio' => "PRIMERA. {{cliente}} debe {{nuevo_principal}}. {{secreto}}<script>alert(1)</script>\nSEGUNDA. Folio {{ folio }}.",
    ])->assertOk();
    $lineas = DocumentosReestructura::sustituir(
        PoliticaReestructura::vigente()->clausulas_convenio,
        ['cliente' => '<b>Ana</b>', 'nuevo_principal' => '$1.00', 'folio' => 'RE-1', 'secreto' => 'X'],
    );
    expect($lineas)->toBe(['PRIMERA. <b>Ana</b> debe $1.00. alert(1)', 'SEGUNDA. Folio RE-1.']);
    $html = view('pdf.reestructuras.convenio', EncabezadoDocumento::datos('Convenio', 'RE-1') + [
        'solicitud' => ['folio' => 'RE-1', 'cliente' => '<b>Ana</b>', 'tipo_etiqueta' => 'Reestructura', 'fecha_efectiva' => '01/03/2026'],
        'anteriores' => [], 'saldos' => [], 'tabla' => [], 'totales' => null, 'clausulas' => $lineas,
        'nuevas' => ['plazo' => null, 'frecuencia' => null, 'tasa' => null, 'cuota' => null, 'nuevo_principal' => '$1.00', 'capitalizado' => '$0.00', 'remanente' => null, 'dinero_nuevo' => null, 'monto_condonacion' => null],
        'comparativo' => ['total_liquidacion' => '$0', 'costo_anterior' => '$0', 'costo_nuevo' => '$0', 'diferencia' => '$0', 'diferencia_es_ahorro' => true, 'cat_anterior' => 'N/D', 'cat_nuevo' => 'N/D'],
    ])->render();
    expect($html)->toContain('&lt;b&gt;Ana&lt;/b&gt;')->not->toContain('<b>Ana</b>');
});

it('verifica el permiso de cada acción', function () {
    $this->c['autorizador']->denegados = ['reestructuras.reestructura.solicitar'];
    expect(fn () => solicitudR($this->c, 'reestructura', $this->credito, ['nuevo_plazo' => 18]))->toThrow(AuthorizationException::class);
    $this->postJson('/api/v1/reestructuras/solicitudes', ['tipo' => 'reestructura', 'creditos' => [$this->credito->uuid], 'motivo' => 'Motivo válido', 'fecha_efectiva' => '2026-03-01', 'nuevo_plazo' => 18], claveIdem())
        ->assertForbidden();

    $this->c['autorizador']->denegados = [Permisos::SOLICITUD_SIMULAR];
    $s = solicitudR($this->c, 'reestructura', $this->credito, ['nuevo_plazo' => 18]);
    $this->postJson("/api/v1/reestructuras/solicitudes/{$s->uuid}/simular")->assertForbidden();

    $this->c['autorizador']->denegados = [Permisos::SOLICITUD_VER, Permisos::POLITICA_CONFIGURAR, Permisos::RELACION_VER];
    $this->getJson("/api/v1/reestructuras/solicitudes/{$s->uuid}")->assertForbidden();
    $this->getJson('/api/v1/reestructuras/solicitudes')->assertForbidden();
    $this->putJson('/api/v1/reestructuras/politica', ['dias_minimos_castigo' => 120])->assertForbidden();
    $this->getJson("/api/v1/reestructuras/creditos/{$this->credito->uuid}/arbol")->assertForbidden();

    // Todos los permisos del catálogo siguen la convención <dominio>.<recurso>.<accion>.
    foreach (array_keys(Permisos::definiciones()) as $p) {
        expect($p)->toMatch('/^reestructuras\.[a-z_]+\.[a-z_]+$/');
    }
});

it('aísla las solicitudes por empresa', function () {
    $s = solicitudR($this->c, 'reestructura', $this->credito, ['nuevo_plazo' => 18]);
    $otra = Empresa::factory()->create();
    app(ContextoEmpresa::class)->establecer($otra->id);
    expect(SolicitudReestructura::query()->where('uuid', $s->uuid)->exists())->toBeFalse();
    expect(fn () => app(ApoyoSolicitudes::class)->buscar($s->uuid))->toThrow(ErrorReestructura::class);
    app(ContextoEmpresa::class)->establecer($this->c['empresa']->id);
    expect(SolicitudReestructura::query()->where('uuid', $s->uuid)->exists())->toBeTrue();
});

it('rechaza montos y tasas en float', function () {
    expect(fn () => solicitudR($this->c, 'condonacion', $this->credito, ['monto_condonacion' => 100.5]))
        ->toThrow(ErrorReestructura::class, 'no se aceptan float');
    expect(fn () => solicitudR($this->c, 'reestructura', $this->credito, ['nuevo_plazo' => 12, 'nueva_tasa_anual' => 0.10]))
        ->toThrow(ErrorReestructura::class);
    $this->putJson('/api/v1/reestructuras/politica', ['limite_dual_condonacion' => 10.5])->assertStatus(422);
    $this->postJson('/api/v1/reestructuras/solicitudes', [
        'tipo' => 'condonacion', 'creditos' => [$this->credito->uuid], 'motivo' => 'Quita acordada', 'fecha_efectiva' => '2026-03-01', 'monto_condonacion' => 99.99,
    ], claveIdem())->assertStatus(422)->assertJsonPath('error.codigo', 'reestructuras.monto_invalido');
    expect(DB::table('solicitudes_reestructura')->count())->toBe(0);
});

it('no permite dos solicitudes abiertas sobre el mismo crédito ni créditos de personas distintas', function () {
    solicitudR($this->c, 'reestructura', $this->credito, ['nuevo_plazo' => 18]);
    expect(fn () => solicitudR($this->c, 'condonacion', $this->credito, ['monto_condonacion' => '10.00']))
        ->toThrow(ErrorReestructura::class, 'solicitud abierta');
    Carbon::setTestNow('2026-01-10 10:00:00');
    $otro = creditoActivo($this->c);
    $tercero = creditoActivo($this->c);
    Carbon::setTestNow('2026-03-01 10:00:00');
    expect(fn () => solicitudR($this->c, 'unificacion', [$otro, $tercero]))->toThrow(ErrorReestructura::class, 'misma persona');
});
