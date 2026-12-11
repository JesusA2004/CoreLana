<?php

use App\Dominios\Creditos\Servicios\FechaNegocio;
use App\Dominios\Creditos\Servicios\ObjetivoDevengo;

/*
| Objetivo de devengo lineal: monto × (min(d, fin) − inicio) / (fin − inicio), escala 12 HalfEven.
| Valores a mano con la cuota 2 del crédito de referencia: interés 92.12, 02-15 → 03-15 (28 días).
*/

function objetivo(array $sobre = []): ObjetivoDevengo
{
    return ObjetivoDevengo::deFila((object) ($sobre + [
        'exigible' => '92.12', 'ajustado' => '0', 'devengo_base' => '0', 'devengo_monto' => null,
        'devengo_inicio' => null, 'devengo_fin' => null, 'fecha_inicio' => '2026-02-15', 'fecha_vencimiento' => '2026-03-15',
    ]));
}

it('devenga lineal por días y se topa en el vencimiento', function () {
    $o = objetivo();
    expect((string) $o->en(FechaNegocio::de('2026-02-15')))->toBe('0.000000000000');
    expect((string) $o->en(FechaNegocio::de('2026-02-25')))->toBe('32.900000000000'); // 92.12 × 10/28
    expect((string) $o->en(FechaNegocio::de('2026-02-16')))->toBe('3.290000000000');  // 92.12 / 28
    expect((string) $o->en(FechaNegocio::de('2026-03-01')))->toBe('46.060000000000'); // 92.12 × 14/28
    expect((string) $o->en(FechaNegocio::de('2026-04-30')))->toBe('92.120000000000');
});

it('descuenta lo heredado y devenga solo lo propio desde la fecha efectiva', function () {
    // Cuota nueva de 79.26 que heredó 32.90 de la reemplazada y devenga desde el 02-25: (79.26 − 32.90) = 46.36 en 18 días.
    $o = objetivo(['exigible' => '79.26', 'devengo_base' => '32.90', 'devengo_inicio' => '2026-02-25']);
    expect((string) $o->monto)->toBe('46.36');
    expect((string) $o->en(FechaNegocio::de('2026-02-28')))->toBe('7.726666666667'); // 46.36 × 3/18
    expect((string) $o->en(FechaNegocio::de('2026-03-15')))->toBe('46.360000000000');
});

it('congela en F conservando la pendiente hasta F', function () {
    $o = objetivo();
    expect($o->congeladoEn(FechaNegocio::de('2026-02-25')))->toBe(['devengo_monto' => '32.900000000000', 'devengo_fin' => '2026-02-25']);
    $congelado = objetivo(['devengo_monto' => '32.900000000000', 'devengo_fin' => '2026-02-25']);
    expect((string) $congelado->en(FechaNegocio::de('2026-02-20')))->toBe('16.450000000000') // 32.90 × 5/10 = 92.12 × 5/28
        ->and((string) $congelado->en(FechaNegocio::de('2026-03-10')))->toBe('32.900000000000');
    // Congelar antes del inicio deja todo en cero.
    expect($o->congeladoEn(FechaNegocio::de('2026-02-10')))->toBe(['devengo_monto' => '0.000000000000', 'devengo_fin' => '2026-02-15']);
});
