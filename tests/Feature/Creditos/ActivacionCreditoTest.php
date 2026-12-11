<?php

use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Modelos\Cuota;
use App\Dominios\Creditos\Modelos\SaldoCredito;
use App\Dominios\Creditos\Servicios\ServicioCredito;
use App\Dominios\Creditos\Servicios\VerificadorIntegridad;

require_once __DIR__.'/Soporte/apoyo.php';

/*
| Caso verificado a mano: 10,000.00 al 12 % anual (1 % mensual, convención periódica), 12 cuotas
| mensuales, sin IVA, desembolso 2026-01-15.
| cuota = 10000 × 0.01 / (1 − 1.01^−12) = 888.4878… → 888.49
| cuota 1: interés 100.00, capital 788.49, saldo 9,211.51
| cuota 2: interés 92.12 (9211.51 × 0.01 = 92.1151), capital 796.37, saldo 8,415.14
*/
it('activa con la fecha real del desembolso y genera el calendario exacto', function () {
    $c = prepararCreditos($this);
    $credito = creditoPendiente($c);
    expect($credito->estado)->toBe(EstadoCredito::PendienteDesembolso)
        ->and($credito->numero_contrato)->toBe('ORI26M0001');

    $credito = app(ServicioCredito::class)->activar($credito->uuid, '2026-01-20', (string) Str::uuid7(), $c['usuario']);
    expect($credito->estado)->toBe(EstadoCredito::Vigente)
        ->and($credito->fecha_desembolso->toDateString())->toBe('2026-01-20');

    $cuotas = Cuota::query()->where('credito_id', $credito->id)->orderBy('numero')->get();
    expect($cuotas)->toHaveCount(12)
        ->and($cuotas[0]->fecha_inicio->toDateString())->toBe('2026-01-20')
        ->and($cuotas[0]->fecha_vencimiento->toDateString())->toBe('2026-02-20')
        ->and((string) $cuotas[0]->monto_programado)->toBe('888.49');

    $s = saldosCuotas($credito);
    expect($s[1])->toBe(['capital' => '788.49', 'interes_ordinario' => '100.00'])
        ->and($s[2])->toBe(['capital' => '796.37', 'interes_ordinario' => '92.12']);

    $saldo = SaldoCredito::query()->where('credito_id', $credito->id)->firstOrFail();
    expect((string) $saldo->saldo_capital)->toBe('10000.00')
        ->and($saldo->cuotas_totales)->toBe(12)
        ->and($saldo->dias_vencido)->toBe(0);
    expect(app(VerificadorIntegridad::class)->verificar())->toBe([]);
});
