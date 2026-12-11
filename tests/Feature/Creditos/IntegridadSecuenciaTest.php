<?php

use App\Dominios\Creditos\Datos\DatosCondonacion;
use App\Dominios\Creditos\Enums\CategoriaConcepto;
use App\Dominios\Creditos\Enums\EstrategiaExcedente;
use App\Dominios\Creditos\Modelos\SaldoCredito;
use App\Dominios\Creditos\Servicios\FechaNegocio;
use App\Dominios\Creditos\Servicios\ServicioCredito;
use App\Dominios\Creditos\Servicios\ServicioDevengo;
use App\Dominios\Creditos\Servicios\VerificadorIntegridad;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

require_once __DIR__.'/Soporte/apoyo.php';

/*
| Secuencia pseudoaleatoria con semilla fija (reproducible): pagos de monto/fecha/estrategia
| aleatorios, devengos, condonaciones y reversos. Invariantes verificados de forma independiente
| con SQL directo: Σ detalles = proyección, saldo = Σ conceptos, Σ pagos netos = total aplicado.
*/
it('mantiene saldos = Σ movimientos tras una secuencia aleatoria con semilla', function () {
    $c = prepararCreditos($this);
    $credito = creditoActivo($c);
    $servicio = app(ServicioCredito::class);
    $autoriza = usuarioOriginacion($c['empresa']);
    mt_srand(20261211);
    $fecha = FechaNegocio::de('2026-01-20');
    $pagos = [];
    $estrategias = EstrategiaExcedente::cases();

    for ($i = 0; $i < 40; $i++) {
        $fecha = $fecha->addDays(mt_rand(1, 12));
        $accion = mt_rand(1, 10);
        if ($accion <= 6) {
            $monto = sprintf('%d.%02d', mt_rand(1, 1500), mt_rand(0, 99));
            $origen = (string) Str::uuid7();
            pagar($credito, $monto, $fecha->toDateString(), $c['usuario'], $estrategias[mt_rand(0, count($estrategias) - 1)], $origen);
            $pagos[] = $origen;
        } elseif ($accion <= 7 && $pagos !== []) {
            // Reversa el último pago vigente (los posteriores a un recálculo se reversan antes).
            $origen = array_pop($pagos);
            $servicio->reversarAplicacion($origen, 'Reverso en secuencia de prueba', $autoriza);
        } elseif ($accion <= 9) {
            app(ServicioDevengo::class)->devengarCredito($credito->id, $fecha);
        } else {
            $saldoMorat = (string) SaldoCredito::query()->where('credito_id', $credito->id)->value('saldo_moratorio');
            if (bccomp($saldoMorat, '0.01', 2) >= 0) {
                $servicio->condonar(new DatosCondonacion($credito->uuid, '0.01', $fecha, (string) Str::uuid7(), 'Ajuste de prueba', $c['usuario'], $autoriza, [CategoriaConcepto::InteresMoratorio]));
            }
        }
        expect(app(VerificadorIntegridad::class)->verificar())->toBe([], "paso {$i}");
    }

    $s = SaldoCredito::query()->where('credito_id', $credito->id)->firstOrFail();
    $conceptos = DB::table('conceptos_cuota')->where('credito_id', $credito->id)->selectRaw('SUM(saldo) s, SUM(pagado) p, SUM(exigible) e')->first();
    $pagosNetos = DB::table('detalles_movimiento_credito')->where('credito_id', $credito->id)->where('efecto', 'pago')->sum('monto');
    expect((string) $s->saldo_total)->toBe((string) $conceptos->s)
        ->and((string) $s->total_pagado)->toBe((string) $conceptos->p)
        ->and(bccomp((string) $pagosNetos, (string) $conceptos->p, 2))->toBe(0);
    // Dinero recibido = aplicado + saldo a favor (pagos menos reversos).
    $recibido = DB::table('movimientos_credito as m')->where('m.credito_id', $credito->id)->where('m.tipo', 'pago')
        ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('movimientos_credito as r')->whereColumn('r.movimiento_reversado_id', 'm.id'))->sum('m.monto');
    expect(bccomp((string) $recibido, bcadd((string) $pagosNetos, (string) $s->saldo_a_favor, 2), 2))->toBe(0);

    expect(Artisan::call('corelana:creditos:verificar-integridad', ['--empresa' => $c['empresa']->uuid]))->toBe(0);
});
