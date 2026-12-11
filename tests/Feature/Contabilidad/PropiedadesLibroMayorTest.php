<?php

use App\Dominios\Contabilidad\Datos\DatosPartida;
use App\Dominios\Contabilidad\Datos\DatosPoliza;
use App\Dominios\Contabilidad\Datos\EventoContable;
use App\Dominios\Contabilidad\Datos\TerceroContable;
use App\Dominios\Contabilidad\Enums\TipoPoliza;
use App\Dominios\Contabilidad\Modelos\Poliza;
use App\Dominios\Contabilidad\Servicios\ConciliacionContable;
use App\Dominios\Contabilidad\Servicios\MotorContabilizacion;
use App\Dominios\Contabilidad\Servicios\ReportesContables;
use App\Dominios\Contabilidad\Servicios\ServicioPolizas;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Feature\Contabilidad\Soporte\EscenarioContable as E;

/*
| Prueba de propiedades: se generan muchos hechos financieros aleatorios (semilla fija,
| reproducible) y se verifica que el libro siempre cuadra y que los auxiliares coinciden
| con un modelo de cartera llevado de forma independiente en la prueba (en centavos enteros).
*/

function contCentavos(int $c): string
{
    return ($c < 0 ? '-' : '').sprintf('%d.%02d', intdiv(abs($c), 100), abs($c) % 100);
}

dataset('semillas', [20260101, 4242, 777]);

it('el libro siempre cuadra y los auxiliares coinciden con el modelo independiente', function (int $semilla) {
    E::empresaConCatalogo();
    mt_srand($semilla);
    $motor = app(MotorContabilizacion::class);
    $polizas = app(ServicioPolizas::class);

    $capital = [];      // crédito => centavos de capital vigente esperado
    $intereses = [];    // crédito => centavos de interés devengado no cobrado esperado
    $totalEsperado = 0; // Σ de importes contabilizados (cada concepto genera cargo = abono = importe)
    $contabilizadas = [];

    for ($i = 0; $i < 80; $i++) {
        $credito = mt_rand(1, 8);
        $fecha = sprintf('2026-%02d-%02d', mt_rand(1, 6), mt_rand(1, 28));
        $capital[$credito] ??= 0;
        $intereses[$credito] ??= 0;
        $tipo = mt_rand(1, 10);

        $base = [
            'principal' => new TerceroContable('credito', $credito),
            'medio_pago' => new TerceroContable('caja', mt_rand(1, 3)),
        ];

        if ($tipo <= 3 || $capital[$credito] === 0) {
            $monto = mt_rand(100_00, 50_000_00);
            $comision = mt_rand(0, 1) ? intdiv($monto, 50) : 0;
            $importes = ['capital' => contCentavos($monto), 'comision_apertura' => contCentavos($comision), 'iva_comision' => contCentavos(intdiv($comision * 16, 100))];
            $evento = new EventoContable(app(ContextoEmpresa::class)->idRequerido(), 'desembolso.ejecutado', (string) Str::uuid7(), $fecha, $importes, terceros: $base, cuentas: ['medio_pago' => '1.1.01']);
            $capital[$credito] += $monto;
            $totalEsperado += $monto + $comision + intdiv($comision * 16, 100);
        } elseif ($tipo <= 6) {
            $interes = mt_rand(1, 3_000_00);
            $iva = intdiv($interes * 16, 100);
            $evento = new EventoContable(app(ContextoEmpresa::class)->idRequerido(), 'interes.devengado', (string) Str::uuid7(), $fecha, ['interes' => contCentavos($interes), 'iva_interes' => contCentavos($iva)], terceros: $base);
            $intereses[$credito] += $interes;
            $totalEsperado += $interes + $iva;
        } else {
            $pagoCapital = mt_rand(0, $capital[$credito]);
            $pagoInteres = mt_rand(0, $intereses[$credito]);
            if ($pagoCapital + $pagoInteres === 0) {
                $pagoCapital = $capital[$credito];
            }
            $evento = new EventoContable(app(ContextoEmpresa::class)->idRequerido(), 'pago.aplicado', (string) Str::uuid7(), $fecha, ['capital' => contCentavos($pagoCapital), 'interes' => contCentavos($pagoInteres)], terceros: $base, cuentas: ['medio_pago' => '1.1.01']);
            $capital[$credito] -= $pagoCapital;
            $intereses[$credito] -= $pagoInteres;
            $totalEsperado += $pagoCapital + $pagoInteres;
        }

        $poliza = $motor->contabilizar($evento);
        // Reintento del mismo evento: nunca duplica.
        expect($motor->contabilizar($evento)->id)->toBe($poliza->id);
        $contabilizadas[] = $poliza;

        // De vez en cuando, una póliza manual con N renglones aleatorios cuadrados.
        if (mt_rand(1, 5) === 1) {
            $renglones = mt_rand(1, 4);
            $partidas = [];
            for ($r = 0; $r < $renglones; $r++) {
                $importe = mt_rand(1, 1_000_00);
                $partidas[] = new DatosPartida(E::cuenta('5.3.01')->id, contCentavos($importe), '0');
                $partidas[] = new DatosPartida(E::cuenta('2.3.05')->id, '0', contCentavos($importe));
                $totalEsperado += $importe;
            }
            $manual = $polizas->crearBorrador(new DatosPoliza(TipoPoliza::Diario, E::fecha($fecha), 'Manual aleatoria'), $partidas);
            $contabilizadas[] = $polizas->contabilizar($manual);
        }
    }

    // Algunos reversos de pólizas al azar (en junio): duplican sus importes en sentido contrario.
    for ($k = 0; $k < 5; $k++) {
        $original = $contabilizadas[mt_rand(0, count($contabilizadas) - 1)];
        if (Poliza::query()->where('poliza_reversada_id', $original->id)->exists()) {
            continue;
        }
        $total = (string) DB::table('partidas_contables')->where('poliza_id', $original->id)->sum('cargo');
        $polizas->reversar($original, 'Reverso aleatorio', fecha: E::fecha('2026-06-30'));
        $totalEsperado += BigDecimal::of($total)->multipliedBy(100)->toInt();

        // Ajusta el modelo independiente si el reverso afecta cartera.
        $porCuenta = DB::select(
            "SELECT c.codigo, p.tercero_id, SUM(p.cargo - p.abono) AS neto FROM partidas_contables p JOIN cuentas_contables c ON c.id = p.cuenta_id
              WHERE p.poliza_id = ? AND c.codigo IN ('1.2.01', '1.2.02') GROUP BY c.codigo, p.tercero_id",
            [$original->id]
        );
        foreach ($porCuenta as $fila) {
            $neto = BigDecimal::of((string) $fila->neto)->multipliedBy(100)->toInt();
            if ($fila->codigo === '1.2.01') {
                $capital[(int) $fila->tercero_id] -= $neto;
            } else {
                $intereses[(int) $fila->tercero_id] -= $neto;
            }
        }
    }

    // 1) Toda póliza cuadra por moneda (SQL independiente del servicio).
    $descuadradas = DB::select(
        'SELECT poliza_id FROM partidas_contables GROUP BY poliza_id, moneda HAVING SUM(cargo) <> SUM(abono)
         UNION ALL
         SELECT poliza_id FROM partidas_contables GROUP BY poliza_id
         HAVING SUM(CASE WHEN cargo > 0 THEN importe_moneda_base ELSE 0 END) <> SUM(CASE WHEN abono > 0 THEN importe_moneda_base ELSE 0 END)'
    );
    expect($descuadradas)->toBe([]);

    // 2) Los triggers diferidos aceptan todo el libro.
    DB::statement('SET CONSTRAINTS ALL IMMEDIATE');
    DB::statement('SET CONSTRAINTS ALL DEFERRED');

    // 3) La balanza del semestre cuadra y sus totales igualan el modelo independiente.
    $balanza = app(ReportesContables::class)->balanza(E::fecha('2026-01-01'), E::fecha('2026-06-30'));
    expect($balanza['cuadrada'])->toBeTrue()
        ->and($balanza['totales']['cargos'])->toBe(contCentavos($totalEsperado))
        ->and($balanza['totales']['abonos'])->toBe(contCentavos($totalEsperado));

    // Cada mes también cuadra.
    for ($mes = 1; $mes <= 6; $mes++) {
        $inicio = E::fecha(sprintf('2026-%02d-01', $mes));
        expect(app(ReportesContables::class)->balanza($inicio, $inicio->endOfMonth())['cuadrada'])->toBeTrue();
    }

    // 4) Conciliación: auxiliar contable por crédito = modelo de cartera independiente.
    $conciliacion = app(ConciliacionContable::class);
    expect($conciliacion->diferencias('1.2.01', 'credito', array_map('contCentavos', $capital)))->toBe([])
        ->and($conciliacion->diferencias('1.2.02', 'credito', array_map('contCentavos', $intereses)))->toBe([]);
})->with('semillas');
