<?php

use App\Dominios\Creditos\Datos\DatosAplicacionPago;
use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Enums\EstrategiaExcedente;
use App\Dominios\Creditos\Excepciones\ErrorCredito;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\Cuota;
use App\Dominios\Creditos\Modelos\SaldoCredito;
use App\Dominios\Creditos\Servicios\ServicioCredito;
use App\Dominios\Creditos\Servicios\VerificadorIntegridad;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Soporte/apoyo.php';

/*
| Crédito base (calculado a mano, ver ActivacionCreditoTest): 10,000.00, 1 % mensual, 12 cuotas de
| 888.49 con vencimiento el día 15 desde 2026-02-15. Moratorio 18 % anual (1.5 × 12 %), real/360,
| base capital vencido, corre desde el día siguiente al vencimiento, sin tolerancia.
*/

beforeEach(function () {
    $this->c = prepararCreditos($this);
    $this->credito = creditoActivo($this->c);
});

function servicio(): ServicioCredito
{
    return app(ServicioCredito::class);
}

it('aplica un pago parcial en orden de prelación y luego el moratorio', function () {
    $r = pagar($this->credito, '500.00', '2026-02-15', $this->c['usuario']);
    // interés 100.00 primero, luego 400.00 a capital.
    expect($r->aplicado)->toBe('500.00')->and($r->excedente)->toBe('0.00');
    expect(saldosCuotas($this->credito)[1])->toBe(['capital' => '388.49', 'interes_ordinario' => '0.00']);
    expect(Cuota::query()->where('credito_id', $this->credito->id)->where('numero', 1)->first()->estado->value)->toBe('parcial');

    // 10 días después: moratorio = 388.49 × 0.18 × 10/360 = 1.94245 → 1.94
    $r2 = pagar($this->credito, '400.00', '2026-02-25', $this->c['usuario']);
    $porCategoria = collect($r2->aplicaciones)->groupBy('categoria')->map(fn ($g) => (string) $g->sum(fn ($a) => (float) 0) ?: null);
    $aplic = [];
    foreach ($r2->aplicaciones as $a) {
        $aplic[] = [$a->numeroCuota, $a->categoria, $a->monto, $a->esPagoAdelantado];
    }
    unset($porCategoria);
    // 1.94 moratorio + 388.49 capital = 390.43; excedente 9.57 adelantado al interés de la cuota 2.
    expect($aplic)->toBe([
        [1, 'interes_moratorio', '1.94', false],
        [1, 'capital', '388.49', false],
        [2, 'interes_ordinario', '9.57', true],
    ])->and($r2->excedente)->toBe('9.57');
    expect(Cuota::query()->where('credito_id', $this->credito->id)->where('numero', 1)->first()->pagada_en->toDateString())->toBe('2026-02-25');
    expect(app(VerificadorIntegridad::class)->verificar())->toBe([]);
});

it('es idempotente por origen del pago', function () {
    $origen = (string) Str::uuid7();
    $a = pagar($this->credito, '888.49', '2026-02-15', $this->c['usuario'], origen: $origen);
    $b = pagar($this->credito, '888.49', '2026-02-15', $this->c['usuario'], origen: $origen);
    expect($b->repetida)->toBeTrue()->and($b->movimientoUuid)->toBe($a->movimientoUuid);
    expect(DB::table('movimientos_credito')->where('credito_id', $this->credito->id)->where('tipo', 'pago')->count())->toBe(1);
});

it('deja el excedente como saldo a favor cuando así se pide', function () {
    $r = pagar($this->credito, '1000.00', '2026-02-15', $this->c['usuario'], EstrategiaExcedente::SaldoAFavor);
    expect($r->aplicado)->toBe('888.49')->and($r->excedente)->toBe('111.51')->and($r->saldoAFavor)->toBe('111.51');
    $saldo = SaldoCredito::query()->where('credito_id', $this->credito->id)->first();
    expect((string) $saldo->saldo_a_favor)->toBe('111.51')->and((string) $saldo->saldo_capital)->toBe('9211.51');
});

it('abona a capital reduciendo plazo y el reverso restaura el calendario exacto', function () {
    $antes = saldosCuotas($this->credito);
    $origen = (string) Str::uuid7();
    // 888.49 cuota 1 + 1,111.51 abono → saldo 8,100.00; cuota 888.49 se conserva:
    // cuota 2 = interés 81.00 + capital 807.49 … cuota 11 = 5.35 + 535.00 (10 cuotas restantes).
    $r = pagar($this->credito, '2000.00', '2026-02-15', $this->c['usuario'], EstrategiaExcedente::AbonoCapitalReducePlazo, $origen);
    expect($r->versionCondicionesUuid)->not->toBeNull();
    $s = saldosCuotas($this->credito);
    expect($s)->toHaveCount(11)
        ->and($s[2])->toBe(['capital' => '807.49', 'interes_ordinario' => '81.00'])
        ->and($s[11])->toBe(['capital' => '535.00', 'interes_ordinario' => '5.35']);
    $credito = Credito::query()->find($this->credito->id);
    expect($credito->fecha_vencimiento->toDateString())->toBe('2026-12-15');
    expect((string) SaldoCredito::query()->where('credito_id', $credito->id)->value('saldo_capital'))->toBe('8100.00');

    servicio()->reversarAplicacion($origen, 'Cheque devuelto por el banco', $this->c['usuario']);
    expect(saldosCuotas($this->credito))->toBe($antes);
    expect(Credito::query()->find($this->credito->id)->fecha_vencimiento->toDateString())->toBe('2027-01-15');
    expect(app(VerificadorIntegridad::class)->verificar())->toBe([]);
});

it('abona a capital reduciendo la cuota', function () {
    // 8,100.00 a 11 periodos: cuota = 81 / (1 − 1.01^−11) = 781.28; cuota 2 = 81.00 + 700.28
    pagar($this->credito, '2000.00', '2026-02-15', $this->c['usuario'], EstrategiaExcedente::AbonoCapitalReduceCuota);
    $s = saldosCuotas($this->credito);
    expect($s)->toHaveCount(12)->and($s[2])->toBe(['capital' => '700.28', 'interes_ordinario' => '81.00'])
        ->and($s[3])->toBe(['capital' => '707.28', 'interes_ordinario' => '74.00']);
});

it('liquida anticipadamente con la cotización y ajusta el interés no devengado', function () {
    pagar($this->credito, '888.49', '2026-02-15', $this->c['usuario']);
    // 2026-03-01: cuota 2 (2/15–3/15, 28 días) devengó 92.12 × 14/28 = 46.06; capital 9,211.51.
    $cot = servicio()->cotizarLiquidacion($this->credito->uuid, '2026-03-01');
    expect($cot['total'])->toBe('9257.57')->and($cot['interes_en_curso'])->toBe('46.06');

    $r = pagar($this->credito, '9257.57', '2026-03-01', $this->c['usuario'], EstrategiaExcedente::AbonoCapitalReducePlazo);
    expect($r->liquidado)->toBeTrue()->and($r->estadoCredito)->toBe('liquidado');
    $credito = Credito::query()->find($this->credito->id);
    expect($credito->estado)->toBe(EstadoCredito::Liquidado)->and($credito->fecha_liquidacion->toDateString())->toBe('2026-03-01');
    expect((string) SaldoCredito::query()->where('credito_id', $credito->id)->value('saldo_total'))->toBe('0.00');
    expect(DB::table('clientes')->where('id', $credito->cliente_id)->value('ciclo'))->toBe(1);
    expect(DB::table('eventos_outbox')->where('tipo', 'creditos.credito_liquidado')->count())->toBe(1);
    expect(app(VerificadorIntegridad::class)->verificar())->toBe([]);

    // Reverso del pago liquidador reabre el crédito.
    servicio()->reversarAplicacion(DB::table('movimientos_credito')->where('tipo', 'pago')->orderByDesc('id')->value('origen_uuid'), 'Transferencia rechazada', $this->c['usuario']);
    expect(Credito::query()->find($credito->id)->estado)->toBe(EstadoCredito::Vigente);
    expect(app(VerificadorIntegridad::class)->verificar())->toBe([]);
});

it('rechaza montos float y con más de dos decimales', function () {
    expect(fn () => new DatosAplicacionPago($this->credito->uuid, 100.5, '2026-02-15', (string) Str::uuid7()))->toThrow(ErrorCredito::class);
    expect(fn () => new DatosAplicacionPago($this->credito->uuid, '100.555', '2026-02-15', (string) Str::uuid7()))->toThrow(ErrorCredito::class);
    expect(fn () => new DatosAplicacionPago($this->credito->uuid, '0', '2026-02-15', (string) Str::uuid7()))->toThrow(ErrorCredito::class);
});

it('nunca rechaza un pago por estado del crédito (ADR 0006): aplica con observación', function () {
    // Fecha valor anterior al desembolso: se aplica con la fecha del desembolso.
    $r = pagar($this->credito, '100.00', '2026-01-10', estrategia: EstrategiaExcedente::SaldoAFavor);
    expect($r->observaciones)->toContain('fecha_valor_anterior_al_desembolso')->and($r->estado())->toBe('aplicada_con_observacion');

    // Crédito pendiente de desembolso: todo a saldo a favor, con alerta.
    $pendiente = creditoPendiente($this->c);
    $r2 = pagar($pendiente, '250.00', '2026-02-15');
    expect($r2->saldoAFavor)->toBe('250.00')->and($r2->observaciones)->toBe(['credito_pendiente_desembolso']);

    // Crédito liquidado: el pago posterior queda como saldo a favor.
    pagar($this->credito, '20000.00', '2026-02-15', estrategia: EstrategiaExcedente::AbonoCapitalReducePlazo);
    expect(Credito::query()->find($this->credito->id)->estado)->toBe(EstadoCredito::Liquidado);
    $r3 = pagar($this->credito, '300.00', '2026-02-20');
    expect($r3->saldoAFavor)->toBe('300.00')->and($r3->observaciones)->toBe(['credito_liquidado']);
    expect(DB::table('eventos_outbox')->where('tipo', 'creditos.pago_con_observacion')->count())->toBe(4); // pendiente, fecha anterior, excedente del liquidador, liquidado
    expect(app(VerificadorIntegridad::class)->verificar())->toBe([]);

    // Reversar ese saldo a favor no reabre el crédito.
    servicio()->reversarAplicacion(DB::table('movimientos_credito')->where('tipo', 'pago')->orderByDesc('id')->value('origen_uuid'), 'Pago duplicado del cliente', $this->c['usuario']);
    expect(Credito::query()->find($this->credito->id)->estado)->toBe(EstadoCredito::Liquidado);
});
