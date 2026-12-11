<?php

use App\Dominios\Creditos\Servicios\ServicioCredito;
use App\Dominios\Personas\Acciones\GestionarBloqueos;
use App\Dominios\Personas\Enums\TipoBloqueo;
use App\Dominios\Reestructuras\Acciones\AplicarReestructura;
use App\Dominios\Reestructuras\Acciones\ConfigurarPoliticaReestructura;
use App\Dominios\Reestructuras\Acciones\EnviarAAutorizacion;
use App\Dominios\Reestructuras\Acciones\SimularReestructura;
use App\Dominios\Reestructuras\Contratos\ConsultaLiquidacionesRenovacion;
use App\Dominios\Reestructuras\Excepciones\ErrorReestructura;
use App\Dominios\Reestructuras\Modelos\RelacionCredito;
use App\Dominios\Reestructuras\Servicios\ConsultaRelacionesCreditos;
use App\Dominios\Riesgos\Contratos\EvaluacionRiesgoCredito;
use App\Dominios\Riesgos\Datos\MotivoRiesgo;
use App\Dominios\Riesgos\Datos\ResultadoEvaluacionRiesgo;
use App\Dominios\Riesgos\Enums\ResultadoRiesgo;
use App\Nucleo\Dinero\Decimal;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Soporte/apoyo.php';

/*
| Renovación: crédito A (10,000 @ 1 % mensual) con la cuota 1 pagada (888.49) el 15-feb.
| Capital pendiente al 01-mar = 10,000.00 − 788.49 = 9,211.51 (cálculo a mano).
| El monto a liquidar es la cotización viva de Créditos (cotizarLiquidacion) a la fecha efectiva.
*/

beforeEach(function () {
    $this->c = prepararReestructuras($this);
});

it('renueva: liga el crédito nuevo, cotiza con Créditos y entrega la liquidación a Desembolsos', function () {
    $a = creditoActivo($this->c);
    pagar($a, '888.49', '2026-02-15');
    Carbon::setTestNow('2026-03-01 10:00:00');
    $cot = app(ServicioCredito::class)->cotizarLiquidacion($a->uuid, '2026-03-01');
    expect($cot['capital_pendiente'])->toBe('9211.51');

    $s = hastaAutorizada($this->c, solicitudR($this->c, 'renovacion', $a, ['dinero_nuevo' => '2000.00', 'nuevo_plazo' => 12]));
    expect((string) $s->simulacionVigente->total_liquidacion)->toBe($cot['total'])
        ->and((string) $s->simulacionVigente->nuevo_principal)->toBe((string) Decimal::monto($cot['total'])->plus('2000.00'));

    $b = creditoPendienteDe($this->c, $a->cliente, ['monto' => '12000.00', 'origen_credito' => 'renovacion', 'fecha_desembolso_estimada' => '2026-03-01']);
    $r = app(AplicarReestructura::class)->ejecutar($s, $this->c['usuario'], ['credito_nuevo' => $b->uuid]);

    expect($r['credito_nuevo_uuid'])->toBe($b->uuid)
        ->and($r['liquidacion']['total'])->toBe($cot['total']);
    $rel = RelacionCredito::query()->where('credito_destino_id', $b->id)->sole();
    expect($rel->tipo)->toBe('renovacion')
        ->and($rel->credito_origen_id)->toBe($a->id)
        ->and((string) $rel->monto_cotizado)->toBe($cot['total'])
        ->and($rel->liquidado_en)->toBeNull();
    expect(DB::table('eventos_outbox')->where('tipo', 'reestructuras.liquidacion_pendiente')->count())->toBe(1);

    // Contrato con Desembolsos: cotización viva + registro de la liquidación (idempotente).
    $consulta = app(ConsultaLiquidacionesRenovacion::class);
    $liq = $consulta->paraCreditoNuevo($b->uuid);
    expect($liq->total)->toBe($cot['total'])->and($liq->creditos[0]->creditoUuid)->toBe($a->uuid);
    $mov = (string) Str::uuid7();
    $consulta->registrarLiquidacion($a->uuid, $b->uuid, $cot['total'], $mov);
    $consulta->registrarLiquidacion($a->uuid, $b->uuid, $cot['total'], $mov);
    $rel->refresh();
    expect((string) $rel->monto_liquidado)->toBe($cot['total'])->and($rel->movimiento_liquidacion_uuid)->toBe($mov);
    expect(DB::table('eventos_outbox')->where('tipo', 'reestructuras.credito_anterior_liquidado')->count())->toBe(1);
});

it('rechaza un crédito nuevo de otra persona o con otro origen', function () {
    $a = creditoActivo($this->c);
    Carbon::setTestNow('2026-03-01 10:00:00');
    $s = hastaAutorizada($this->c, solicitudR($this->c, 'renovacion', $a, ['nuevo_plazo' => 12]));
    $otro = creditoPendienteDe($this->c, clienteOriginacion($this->c['sucursal']), ['monto' => '12000.00', 'origen_credito' => 'renovacion']);
    expect(fn () => app(AplicarReestructura::class)->ejecutar($s, $this->c['usuario'], ['credito_nuevo' => $otro->uuid]))
        ->toThrow(ErrorReestructura::class, 'misma persona');
    $nuevo = creditoPendienteDe($this->c, $a->cliente, ['monto' => '12000.00']);
    expect(fn () => app(AplicarReestructura::class)->ejecutar($s, $this->c['usuario'], ['credito_nuevo' => $nuevo->uuid]))
        ->toThrow(ErrorReestructura::class, 'origen_credito');
});

it('unifica dos créditos de la misma persona y arma el árbol de relaciones', function () {
    $a1 = creditoActivo($this->c, '2026-01-15', ['monto' => '5000.00']);
    $a2 = app(ServicioCredito::class)->activar(creditoPendienteDe($this->c, $a1->cliente, ['monto' => '5000.00'])->uuid, '2026-01-15', (string) Str::uuid7(), $this->c['usuario']);
    Carbon::setTestNow('2026-03-01 10:00:00');
    $c1 = app(ServicioCredito::class)->cotizarLiquidacion($a1->uuid, '2026-03-01')['total'];
    $c2 = app(ServicioCredito::class)->cotizarLiquidacion($a2->uuid, '2026-03-01')['total'];

    $s = hastaAutorizada($this->c, solicitudR($this->c, 'unificacion', [$a1, $a2], ['nuevo_plazo' => 12]));
    expect((string) $s->simulacionVigente->total_liquidacion)->toBe((string) Decimal::monto($c1)->plus($c2));
    $b = creditoPendienteDe($this->c, $a1->cliente, ['monto' => '12000.00', 'origen_credito' => 'unificacion']);
    app(AplicarReestructura::class)->ejecutar($s, $this->c['usuario'], ['credito_nuevo' => $b->uuid]);

    $rels = RelacionCredito::query()->where('credito_destino_id', $b->id)->orderBy('id')->get();
    expect($rels)->toHaveCount(2)
        ->and($rels->pluck('tipo')->unique()->all())->toBe(['unificacion'])
        ->and((string) $rels[0]->monto_cotizado)->toBe($c1)
        ->and((string) $rels[1]->monto_cotizado)->toBe($c2);

    $arbol = app(ConsultaRelacionesCreditos::class)->arbol($a1);
    expect($arbol['nodos'])->toHaveCount(3)->and($arbol['relaciones'])->toHaveCount(2);
    expect(collect($arbol['nodos'])->pluck('credito_uuid')->sort()->values()->all())->toBe(collect([$a1->uuid, $a2->uuid, $b->uuid])->sort()->values()->all());
});

it('las personas bloqueadas no pueden renovar', function () {
    $a = creditoActivo($this->c);
    Carbon::setTestNow('2026-03-01 10:00:00');
    app(GestionarBloqueos::class)->bloquear($a->persona, TipoBloqueo::Impago, 'Impago reiterado en otra línea');
    $s = solicitudR($this->c, 'renovacion', $a, ['nuevo_plazo' => 12]);
    app(SimularReestructura::class)->ejecutar($s, [], $this->c['usuario']);
    $s->refresh();
    expect($s->evaluacion['resultado'])->toBe('no_apta')->and($s->evaluacion['bloqueos'])->toHaveCount(1);
    expect(fn () => app(EnviarAAutorizacion::class)->ejecutar($s, $this->c['usuario']))
        ->toThrow(ErrorReestructura::class, 'bloqueos vigentes');
});

it('la evaluación de riesgos «rechazar» impide renovar', function () {
    $a = creditoActivo($this->c);
    Carbon::setTestNow('2026-03-01 10:00:00');
    app(ConfigurarPoliticaReestructura::class)->ejecutar(['requiere_evaluacion_riesgo' => true], $this->c['usuario']);
    app()->instance(EvaluacionRiesgoCredito::class, new class implements EvaluacionRiesgoCredito
    {
        public function evaluar(int $personaId, ?int $productoCrediticioId, array $variablesSolicitud = [], ?int $solicitudCreditoId = null, ?int $usuarioId = null): ResultadoEvaluacionRiesgo
        {
            return new ResultadoEvaluacionRiesgo(ResultadoRiesgo::Rechazar, [new MotivoRiesgo('score', 'score_buro', '>=', '600', '480', ResultadoRiesgo::Rechazar, 'Score insuficiente')], [], 1, (string) Str::uuid7(), 'base', 1, null);
        }

        public function ultimaConsultaValida(int $personaId): ?int
        {
            return null;
        }
    });
    $s = solicitudR($this->c, 'renovacion', $a, ['nuevo_plazo' => 12]);
    app(SimularReestructura::class)->ejecutar($s, ['ingreso_mensual' => '15000.00', 'egreso_mensual' => '5000.00'], $this->c['usuario']);
    $s->refresh();
    expect($s->evaluacion['resultado'])->toBe('no_apta')
        ->and($s->evaluacion['riesgo']['resultado'])->toBe('rechazar')
        ->and($s->evaluacion['capacidad_pago']['disponible'])->toBe('10000.00')
        ->and($s->evaluacion['capacidad_pago']['capacidad'])->toBe('5000.00')
        ->and($s->evaluacion['capacidad_pago']['cumple'])->toBeTrue();
});
