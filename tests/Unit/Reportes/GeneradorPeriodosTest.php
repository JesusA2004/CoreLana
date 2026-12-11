<?php

use App\Dominios\Reportes\Datos\ConfiguracionCalendario;
use App\Dominios\Reportes\Enums\TipoCalendarioReporte as T;
use App\Dominios\Reportes\Servicios\GeneradorPeriodos;

/*
| Mes operativo de 4 semanas, inicio de semana lunes, ancla 5 de enero (lunes más cercano al 5-ene):
|  2026: lunes 2026-01-05 → domingo 2027-01-03 = 364 días (52 semanas). P01 = 01-05..02-01, P13 = 12-07..2027-01-03.
|  2028: lunes más cercano al 2028-01-05 (miércoles) = 2028-01-03; 2029: al 2029-01-05 (viernes) = 2029-01-08
|        → 2028-01-03..2029-01-07 = 371 días (53 semanas); la semana extra va al P13 (por omisión): 2028-12-04..2029-01-07 (35 días).
| Calculado a mano con un calendario.
*/
function configuracionOperativa(int $extra = 13): ConfiguracionCalendario
{
    return new ConfiguracionCalendario(T::MesOperativo4Semanas, 1, 1, 5, $extra);
}

it('genera P01–P13 de 4 semanas en un año de 52 semanas', function () {
    $p = (new GeneradorPeriodos)->generar(configuracionOperativa(), 2026);

    expect($p)->toHaveCount(13)
        ->and($p[0])->toMatchArray(['clave' => 'P01-2026', 'desde' => '2026-01-05', 'hasta' => '2026-02-01', 'semanas' => 4])
        ->and($p[1])->toMatchArray(['clave' => 'P02-2026', 'desde' => '2026-02-02', 'hasta' => '2026-03-01'])
        ->and($p[12])->toMatchArray(['clave' => 'P13-2026', 'desde' => '2026-12-07', 'hasta' => '2027-01-03', 'semanas' => 4]);
    foreach ($p as $i => $periodo) {
        if ($i > 0) {
            expect($periodo['desde'])->toBe(date('Y-m-d', strtotime($p[$i - 1]['hasta'].' +1 day')));
        }
    }
});

it('en un año de 53 semanas agrega la semana extra al periodo configurado', function () {
    $p = (new GeneradorPeriodos)->generar(configuracionOperativa(), 2028);
    expect($p[0]['desde'])->toBe('2028-01-03')
        ->and($p[12])->toMatchArray(['desde' => '2028-12-04', 'hasta' => '2029-01-07', 'semanas' => 5]);

    // Semana extra en P06: P06 = 2028-05-22..2028-06-25 (P01 + 140 días) (5 semanas) y P13 vuelve a 4 semanas.
    $p6 = (new GeneradorPeriodos)->generar(configuracionOperativa(6), 2028);
    expect($p6[5])->toMatchArray(['desde' => '2028-05-22', 'hasta' => '2028-06-25', 'semanas' => 5])
        ->and($p6[12])->toMatchArray(['desde' => '2028-12-11', 'hasta' => '2029-01-07', 'semanas' => 4]);

    // El año siguiente empieza justo al terminar.
    expect((new GeneradorPeriodos)->generar(configuracionOperativa(), 2029)[0]['desde'])->toBe('2029-01-08');
});

it('genera meses naturales, quincenas y semanas ISO', function () {
    $g = new GeneradorPeriodos;
    $m = $g->generar(new ConfiguracionCalendario(T::MesNatural, 1, 1, 1, 13), 2028);
    expect($m)->toHaveCount(12)->and($m[1])->toMatchArray(['clave' => 'M02-2028', 'desde' => '2028-02-01', 'hasta' => '2028-02-29']);

    $q = $g->generar(new ConfiguracionCalendario(T::Quincenal, 1, 1, 1, 13), 2026);
    expect($q)->toHaveCount(24)->and($q[2])->toMatchArray(['clave' => 'Q03-2026', 'desde' => '2026-02-01', 'hasta' => '2026-02-15'])
        ->and($q[3])->toMatchArray(['desde' => '2026-02-16', 'hasta' => '2026-02-28']);

    // 2026: la semana 1 contiene el 4 de enero → lunes 2025-12-29; 2026 tiene 53 semanas ISO.
    $s = $g->generar(new ConfiguracionCalendario(T::Semanal, 1, 1, 1, 13), 2026);
    expect($s[0])->toMatchArray(['clave' => 'S01-2026', 'desde' => '2025-12-29', 'hasta' => '2026-01-04'])
        ->and($s)->toHaveCount(53);
});
