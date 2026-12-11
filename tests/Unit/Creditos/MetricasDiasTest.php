<?php

use App\Dominios\Creditos\Servicios\MetricasDias;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

function cuotaM(string $venc, int $tolerancia, string $saldo, string $capital): array
{
    $v = CarbonImmutable::parse($venc);

    return ['fecha_vencimiento' => $v, 'fecha_limite' => $v->addDays($tolerancia), 'saldo' => BigDecimal::of($saldo), 'saldo_capital' => BigDecimal::of($capital)];
}

it('calcula días vencido, atraso (con tolerancia) y mora (capital) a mano', function () {
    $cuotas = [cuotaM('2026-02-15', 3, '100.00', '0.00'), cuotaM('2026-03-15', 3, '888.49', '796.37'), cuotaM('2026-04-15', 3, '888.49', '804.33')];
    // F = 2026-03-17: cuota 1 vencida 30 días (solo interés), cuota 2 vencida 2 días (en tolerancia).
    expect(MetricasDias::calcular($cuotas, CarbonImmutable::parse('2026-03-17')))
        ->toBe(['dias_vencido' => 30, 'dias_atraso' => 30, 'dias_mora' => 2, 'tramo_mora' => '1-30']);
    // F = 2026-03-19: la cuota 2 ya pasó su fecha límite (03-18).
    expect(MetricasDias::calcular([$cuotas[1]], CarbonImmutable::parse('2026-03-18')))->toMatchArray(['dias_vencido' => 3, 'dias_atraso' => 0]);
    expect(MetricasDias::calcular([$cuotas[1]], CarbonImmutable::parse('2026-03-19')))->toMatchArray(['dias_vencido' => 4, 'dias_atraso' => 4, 'dias_mora' => 4]);
    // El día del vencimiento no hay atraso.
    expect(MetricasDias::calcular($cuotas, CarbonImmutable::parse('2026-02-15'))['dias_vencido'])->toBe(0);
});

it('asigna tramos de mora en los límites', function () {
    expect(array_map(fn ($d) => MetricasDias::tramo($d), [0, 1, 30, 31, 60, 61, 90, 91, 120, 121]))
        ->toBe(['0', '1-30', '1-30', '31-60', '31-60', '61-90', '61-90', '91-120', '91-120', '>120']);
});
