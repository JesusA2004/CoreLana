<?php

use App\Dominios\Originacion\Acciones\CancelarSolicitud;
use App\Dominios\Originacion\Acciones\GenerarContrato;
use App\Dominios\Originacion\Acciones\MarcarListaParaDesembolso;
use App\Dominios\Originacion\Acciones\RegistrarFirma;
use App\Dominios\Originacion\Catalogos;
use App\Dominios\Originacion\Enums\EstadoSolicitud;
use App\Dominios\Originacion\Excepciones\TransicionInvalida;
use App\Dominios\Originacion\Modelos\CondicionesAprobadas;
use App\Dominios\Originacion\Modelos\Contrato;
use App\Dominios\Originacion\Modelos\HistorialEstadoSolicitud;
use App\Dominios\Originacion\Modelos\VerificacionSolicitud;
use App\Dominios\Originacion\Servicios\MaquinaEstadosSolicitud;
use App\Dominios\Productos\Acciones\ActualizarVersionBorrador;
use App\Dominios\Productos\Acciones\CrearVersionBorrador;
use App\Nucleo\Documentos\DocumentoGenerado;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

require_once __DIR__.'/Soporte/apoyo.php';

beforeEach(function () {
    $this->ctx = prepararOriginacion($this);
    [$this->producto, $this->version] = productoOriginacion($this->ctx['usuario']);
    $this->cliente = clienteOriginacion($this->ctx['sucursal']);
});

it('recorre el flujo completo hasta lista para desembolso con historial, auditoría, outbox y contrato', function () {
    $c = $this->ctx;
    $s = capturar($this->cliente, $this->producto, $c['sucursal'], $c['usuario'], ['origen_credito' => 'renovacion', 'etiquetas' => ['vip', 'campana-2026'], 'subestatus' => 'docs-pendientes']);

    expect($s->folio)->toStartWith('S')
        ->and($s->estado)->toBe(EstadoSolicitud::Captura)
        ->and($s->promotor_usuario_id)->toBe($c['usuario']->id)
        ->and($s->instancia_aprobacion)->toBe('gerente_sucursal');

    llevarADictaminada($s, $c['usuario'], $c['empresa']);
    $aprobador = aprobarConNuevo($s, $c['empresa']);
    $s->refresh();
    expect($s->estado)->toBe(EstadoSolicitud::Aprobada);

    $condiciones = CondicionesAprobadas::query()->where('solicitud_credito_id', $s->id)->firstOrFail();
    expect((string) $condiciones->cuota_nivelada)->toBe('888.49')
        ->and($condiciones->origen_credito)->toBe('renovacion')
        ->and($condiciones->aprobado_por)->toBe($aprobador->id);

    $contrato = app(GenerarContrato::class)->ejecutar($s, $c['usuario'], 'RECA-0001-2026');
    expect($contrato->numero_contrato)->toBe('ORI26M0001')
        ->and($contrato->plantilla_ejemplo)->toBeTrue()
        ->and($contrato->numero_reca)->toBe('RECA-0001-2026')
        ->and($contrato->ruta)->toBe('empresas/'.$c['empresa']->uuid.'/contratos/'.$s->uuid.'/'.$contrato->uuid.'.pdf');
    Storage::disk($contrato->disco)->assertExists($contrato->ruta);
    expect(hash('sha256', (string) Storage::disk($contrato->disco)->get($contrato->ruta)))->toBe($contrato->hash_sha256);

    // El generador falso recibió la vista y datos correctos (leyenda de plantilla de ejemplo).
    $llamada = $c['pdf']->ultimaLlamada();
    expect($llamada['vista'])->toBe('pdf.contratos.ejemplo')
        ->and($llamada['datos']['documento']['leyenda'])->toBe(Catalogos::LEYENDA_PLANTILLA_EJEMPLO)
        ->and($llamada['datos']['condiciones']['cuota_nivelada'])->toBe('888.49')
        ->and($llamada['datos']['contrato']['numero_reca'])->toBe('RECA-0001-2026')
        ->and($llamada['opciones']->leyendaPie)->toBe(Catalogos::LEYENDA_PLANTILLA_EJEMPLO)
        ->and($llamada['html'])->toContain(Catalogos::LEYENDA_PLANTILLA_EJEMPLO)->toContain('888.49');

    $firmas = app(RegistrarFirma::class);
    $r1 = $firmas->ejecutar($s, ['rol' => 'titular', 'persona_id' => $s->persona_id, 'metodo' => 'autografa'], $c['usuario']);
    expect($r1['contrato_firmado'])->toBeFalse()->and($r1['faltantes'])->toBe(['empresa']);
    $r2 = $firmas->ejecutar($s, ['rol' => 'empresa', 'metodo' => 'autografa'], $c['usuario']);
    expect($r2['contrato_firmado'])->toBeTrue()->and($r2['estado'])->toBe('contrato_firmado');

    app(MarcarListaParaDesembolso::class)->ejecutar($s, $c['usuario']);
    $s->refresh();
    expect($s->estado)->toBe(EstadoSolicitud::ListaParaDesembolso);

    $estados = HistorialEstadoSolicitud::query()->where('solicitud_credito_id', $s->id)->orderBy('id')->pluck('estado_nuevo')->map->value->all();
    expect($estados)->toBe(['captura', 'en_mesa_control', 'en_investigacion', 'en_analisis', 'dictaminada', 'aprobada', 'contrato_generado', 'contrato_firmado', 'lista_para_desembolso']);

    $eventos = DB::table('eventos_outbox')->where('agregado_id', $s->id)->where('agregado_tipo', 'solicitud_credito')->pluck('tipo')->all();
    expect($eventos)->toContain('originacion.en_mesa_control', 'originacion.aprobada', 'originacion.lista_para_desembolso', MarcarListaParaDesembolso::EVENTO);

    $carga = json_decode((string) DB::table('eventos_outbox')->where('tipo', MarcarListaParaDesembolso::EVENTO)->value('carga'), true);
    expect($carga['solicitud_uuid'])->toBe($s->uuid)
        ->and($carga['condiciones_aprobadas_uuid'])->toBe($condiciones->uuid)
        ->and($carga['contrato_uuid'])->toBe($contrato->uuid);

    expect(DB::table('bitacoras_auditoria')->where('accion', 'originacion.solicitud.aprobada')->exists())->toBeTrue()
        ->and(VerificacionSolicitud::query()->where('solicitud_credito_id', $s->id)->where('momento', 'aprobacion')->exists())->toBeTrue()
        ->and(DocumentoGenerado::query()->where('tipo', 'contrato')->count())->toBe(1)
        ->and(Contrato::query()->firstOrFail()->estado->value)->toBe('firmado');
});

it('mantiene la versión de producto capturada aunque se publique otra después', function () {
    $c = $this->ctx;
    $s = capturar($this->cliente, $this->producto, $c['sucursal'], $c['usuario']);

    // Nueva versión con tasa distinta publicada después de la captura.
    $nueva = app(CrearVersionBorrador::class)->ejecutar($this->producto);
    app(ActualizarVersionBorrador::class)->ejecutar($nueva, ['tasa_base_anual' => '0.60']);
    publicarVersion($nueva, $c['usuario']);

    llevarADictaminada($s, $c['usuario'], $c['empresa']);
    aprobarConNuevo($s, $c['empresa']);

    $s->refresh();
    $condiciones = CondicionesAprobadas::query()->where('solicitud_credito_id', $s->id)->firstOrFail();
    expect($s->version_producto_id)->toBe($this->version->id)
        ->and($condiciones->version_producto_id)->toBe($this->version->id)
        ->and((string) $condiciones->tasa_anual)->toStartWith('0.12')
        ->and((string) $condiciones->cuota_nivelada)->toBe('888.49');

    expect(fn () => DB::transaction(fn () => DB::update('UPDATE solicitudes_credito SET version_producto_id = ? WHERE id = ?', [$nueva->id, $s->id])))
        ->toThrow(QueryException::class);
});

it('el snapshot de condiciones coincide con el Motor (caso verificado a mano) y es inmutable', function () {
    $c = $this->ctx;
    $s = capturar($this->cliente, $this->producto, $c['sucursal'], $c['usuario']);
    llevarADictaminada($s, $c['usuario'], $c['empresa']);
    aprobarConNuevo($s, $c['empresa']);

    // 10,000 a 12 meses, 12 % anual (i = 1 % mensual), sin IVA ni cargos:
    // cuota = 10000·0.01/(1−1.01^−12) = 888.4878… → 888.49; última 888.47; interés total 661.86.
    $condiciones = CondicionesAprobadas::query()->with('cuotas')->where('solicitud_credito_id', $s->id)->firstOrFail();
    expect((string) $condiciones->monto)->toBe('10000.00')
        ->and((string) $condiciones->cuota_nivelada)->toBe('888.49')
        ->and((string) $condiciones->total_interes)->toBe('661.86')
        ->and((string) $condiciones->total_pagos)->toBe('10661.86')
        ->and((string) $condiciones->cat_porcentaje)->toBe('12.7')
        ->and($condiciones->cuotas)->toHaveCount(12)
        ->and((string) $condiciones->cuotas->first()->interes)->toBe('100.00')
        ->and((string) $condiciones->cuotas->last()->total)->toBe('888.47')
        ->and($condiciones->cuotas->first()->fecha_vencimiento->format('Y-m-d'))->toBe('2026-02-15');

    expect(fn () => DB::transaction(fn () => DB::update('UPDATE condiciones_aprobadas SET monto = 1 WHERE id = ?', [$condiciones->id])))
        ->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::update('UPDATE tabla_preliminar_cuotas SET capital = 1 WHERE condiciones_aprobadas_id = ?', [$condiciones->id])))
        ->toThrow(QueryException::class);
    expect(fn () => DB::transaction(fn () => DB::delete('DELETE FROM condiciones_aprobadas WHERE id = ?', [$condiciones->id])))
        ->toThrow(QueryException::class);
});

it('rechaza toda transición fuera de la tabla de la máquina de estados (409)', function () {
    $c = $this->ctx;
    $s = capturar($this->cliente, $this->producto, $c['sucursal'], $c['usuario']);
    $maquina = app(MaquinaEstadosSolicitud::class);
    $rechazadas = 0;

    foreach (EstadoSolicitud::cases() as $origen) {
        $fila = (clone $s)->forceFill(['estado' => $origen]);
        foreach (EstadoSolicitud::cases() as $destino) {
            if ($origen->puedeTransitarA($destino)) {
                continue;
            }
            try {
                $maquina->exigirTransicion($fila, $destino);
                $this->fail("Se permitió {$origen->value} → {$destino->value}");
            } catch (TransicionInvalida $e) {
                expect($e->render()->getStatusCode())->toBe(409);
                $rechazadas++;
            }
        }
    }
    expect($rechazadas)->toBeGreaterThan(150);

    // Por la API: aprobar o generar contrato desde captura → 409 transicion_invalida, sin cambios.
    $this->postJson("/api/v1/originacion/solicitudes/{$s->uuid}/aprobar", [], claveIdem())
        ->assertStatus(409)->assertJsonPath('codigo', 'transicion_invalida');
    $this->postJson("/api/v1/originacion/solicitudes/{$s->uuid}/marcar_lista")
        ->assertStatus(409)->assertJsonPath('codigo', 'transicion_invalida');
    $this->postJson("/api/v1/originacion/solicitudes/{$s->uuid}/aceptar_contrapropuesta")
        ->assertStatus(409);
    expect($s->fresh()->estado)->toBe(EstadoSolicitud::Captura);

    // El trigger impide reabrir una solicitud final aun por SQL directo.
    app(CancelarSolicitud::class)->ejecutar($s, $c['usuario'], 'El cliente desistió');
    expect(fn () => DB::transaction(fn () => DB::update("UPDATE solicitudes_credito SET estado = 'captura' WHERE id = ?", [$s->id])))
        ->toThrow(QueryException::class);
});
