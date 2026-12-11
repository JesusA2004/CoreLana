<?php

use App\Dominios\Comunicaciones\Contratos\ConsultaCuotasParaRecordatorio;
use App\Dominios\Comunicaciones\Datos\FiltroAudienciaRecordatorio;
use App\Dominios\Creditos\Consultas\ExposicionClienteCreditos;
use App\Dominios\Creditos\Escuchas\CrearCreditoDesdeOriginacion;
use App\Dominios\Personas\Contratos\ConsultaCreditosCliente;
use App\Dominios\Tesoreria\Contratos\ContextoCreditoDeposito;
use App\Nucleo\Outbox\EventoOutbox;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Soporte/apoyo.php';

it('implementa los contratos de Tesorería, Comunicaciones, Originación y Personas', function () {
    $c = prepararCreditos($this);
    $credito = creditoActivo($c);

    expect(app(ContextoCreditoDeposito::class)->contexto($credito->id))
        ->toBe(['sucursal_id' => $c['sucursal']->id, 'producto_id' => $credito->producto_crediticio_id, 'credito_uuid' => $credito->uuid]);

    $exposicion = new ExposicionClienteCreditos;
    expect($exposicion->creditosActivos($credito->cliente_id))->toBe(1)
        ->and((string) $exposicion->exposicion($credito->cliente_id))->toBe('10000.00')
        ->and(app(ConsultaCreditosCliente::class)->tieneCreditoVigente($credito->cliente_id))->toBeTrue();

    // Recordatorio 3 días antes del vencimiento de la cuota 1 (2026-02-15).
    $cuotas = iterator_to_array(app(ConsultaCuotasParaRecordatorio::class)->cuotas(new FiltroAudienciaRecordatorio(diasAntesVencimiento: [3]), CarbonImmutable::parse('2026-02-12')), false);
    expect($cuotas)->toHaveCount(1)
        ->and($cuotas[0]->numeroCuota)->toBe(1)
        ->and($cuotas[0]->monto)->toBe('888.49')
        ->and($cuotas[0]->creditoFolio)->toBe($credito->numero_contrato);
    // 5 días después del vencimiento sin pago.
    $vencidas = iterator_to_array(app(ConsultaCuotasParaRecordatorio::class)->cuotas(new FiltroAudienciaRecordatorio(diasDespuesVencimiento: [5]), CarbonImmutable::parse('2026-02-20')), false);
    expect($vencidas)->toHaveCount(1)->and($vencidas[0]->diasAtraso)->toBe(5);
});

it('crea el crédito al consumir el evento de originación (idempotente)', function () {
    $c = prepararCreditos($this);
    $credito = creditoPendiente($c);
    $solicitud = DB::table('solicitudes_credito')->where('id', $credito->solicitud_credito_id)->value('uuid');
    $evento = new EventoOutbox((string) Str::uuid7(), $c['empresa']->id, 'originacion.solicitud_lista_para_desembolso', 'solicitud_credito', 1, ['solicitud_uuid' => $solicitud], null);
    app(CrearCreditoDesdeOriginacion::class)->handle($evento);
    expect(DB::table('creditos')->where('solicitud_credito_id', $credito->solicitud_credito_id)->count())->toBe(1);
});
