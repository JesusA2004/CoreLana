<?php

use App\Dominios\Contabilidad\Acciones\InstalarCatalogoBase;
use App\Dominios\Creditos\Datos\DatosNuevaVersionCondiciones;
use App\Dominios\Creditos\Enums\EstrategiaExcedente;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Servicios\FechaNegocio;
use App\Dominios\Creditos\Servicios\ReestructuradorCredito;
use App\Dominios\Creditos\Servicios\ServicioCredito;
use App\Dominios\Creditos\Servicios\ServicioDevengo;
use App\Dominios\Creditos\Servicios\VerificadorIntegridad;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Soporte/apoyo.php';

/*
| Pendientes financieros 1 y 2: devengo sin doble conteo tras abono a capital / reestructura y
| recálculo retroactivo (moratorio y devengo) ante pagos con fecha valor anterior.
|
| Crédito base (calculado a mano, ver ActivacionCreditoTest): 10,000.00 al 1 % mensual (convención
| periódica), 12 cuotas niveladas de 888.49, desembolso 2026-01-15.
|   cuota 1: 01-15 → 02-15 (31 días)  interés 10,000.00 × 0.01 = 100.00   capital 788.49   saldo 9,211.51
|   cuota 2: 02-15 → 03-15 (28 días)  interés  9,211.51 × 0.01 =  92.12   capital 796.37
| Devengo lineal: objetivo(d) = interés × días transcurridos / días del periodo.
|   cuota 2 al 02-25 (10 días): 92.12 × 10/28 = 32.90 exacto;  al 02-28 (13 días): 92.12 × 13/28 = 42.77 exacto.
| Moratorio: 18 % anual real/360 sobre capital vencido, desde el día siguiente al vencimiento.
*/

function devengarA(Credito $c, string $fecha): array
{
    return app(ServicioDevengo::class)->devengarCredito($c->id, FechaNegocio::de($fecha));
}

function contableDevengado(Credito $c): string
{
    return (string) DB::table('devengos')->where('credito_id', $c->id)->sum('monto_contable');
}

function interesCuota(Credito $c, int $numero): string
{
    return (string) DB::table('conceptos_cuota as cc')->join('cuotas as cu', 'cu.id', '=', 'cc.cuota_id')
        ->where('cc.credito_id', $c->id)->where('cu.vigente', true)->where('cu.numero', $numero)
        ->where('cc.categoria', 'interes_ordinario')->value('cc.exigible');
}

function moratorioCuota(Credito $c, int $numero, string $columna = 'exigible'): string
{
    return (string) DB::table('conceptos_cuota as cc')->join('cuotas as cu', 'cu.id', '=', 'cc.cuota_id')
        ->where('cc.credito_id', $c->id)->where('cu.vigente', true)->where('cu.numero', $numero)
        ->where('cc.categoria', 'interes_moratorio')->value('cc.'.$columna);
}

function polizasBalanceadas(): bool
{
    return DB::table('partidas_contables')->selectRaw('poliza_id')->groupBy('poliza_id')->havingRaw('SUM(cargo) <> SUM(abono)')->count() === 0;
}

beforeEach(function () {
    $this->c = prepararCreditos($this);
    app(InstalarCatalogoBase::class)->ejecutar();
});

it('abono a capital: la cuota nueva hereda lo devengado y solo devenga el saldo nuevo (sin doble conteo)', function () {
    $credito = creditoActivo($this->c);
    pagar($credito, '888.49', '2026-02-15', $this->c['usuario']);
    devengarA($credito, '2026-02-25');
    expect(contableDevengado($credito))->toBe('132.90'); // 100.00 + 32.90

    // Abono de 2,000.00 el 02-25 (reduce cuota). Motor (a mano):
    //   interés al abono = 9,211.51 × 0.01 × 10/28 = 32.898 → 32.90; saldo nuevo 7,211.51
    //   interés del tramo restante = 7,211.51 × 0.01 × 18/28 = 46.3597 → 46.36
    //   interés de la cuota 2 nueva = 32.90 + 46.36 = 79.26
    pagar($credito, '2000.00', '2026-02-25', $this->c['usuario'], EstrategiaExcedente::AbonoCapitalReduceCuota);
    expect(interesCuota($credito, 2))->toBe('79.26');

    // Al vencimiento: 100.00 + 32.90 (cuota reemplazada hasta 02-25) + (79.26 − 32.90 = 46.36) = 179.26.
    // Antes de la corrección la cuota nueva devengaba sus 79.26 completos: 212.16 (doble conteo de 32.90).
    // El diario después del abono = 46.36 / 18 = 2.5756 ≈ 7,211.51 × 0.01 / 28 = 2.5755 (saldo real).
    devengarA($credito, '2026-03-15');
    expect(contableDevengado($credito))->toBe('179.26');
    $diario = DB::table('devengos')->where('credito_id', $credito->id)->where('fecha', '2026-03-01')->value('monto');
    expect((string) $diario)->toStartWith('2.5755555555'); // 46.36 / 18 (fila de la cuota nueva; la reemplazada ya no devenga)
    expect(DB::table('devengos')->where('credito_id', $credito->id)->where('origen', 'ajuste')->count())->toBe(0);
    expect(app(VerificadorIntegridad::class)->verificar())->toBe([])->and(polizasBalanceadas())->toBeTrue();
});

it('abono a capital con fecha valor anterior a lo devengado: compensa y llega al mismo resultado', function () {
    $credito = creditoActivo($this->c);
    pagar($credito, '888.49', '2026-02-15', $this->c['usuario']);
    devengarA($credito, '2026-02-28');
    expect(contableDevengado($credito))->toBe('142.77'); // 100.00 + 42.77

    // Llega días después un abono con fecha valor 02-25 (mismo recálculo que la prueba anterior).
    pagar($credito, '2000.00', '2026-02-25', $this->c['usuario'], EstrategiaExcedente::AbonoCapitalReduceCuota);
    // Conciliación al último día devengado (02-28):
    //   cuota 2 reemplazada: objetivo congelado en 02-25 = 32.90; devengado 42.77 → −9.87
    //   cuota 2 nueva: (79.26 − 32.90) × 3/18 = 7.726667 → contable 7.73
    //   neto −2.14 → póliza interes.devengo_ajustado
    $ajustes = DB::table('devengos')->where('credito_id', $credito->id)->where('origen', 'ajuste')->orderBy('id')->pluck('monto_contable')->map(fn ($v) => (string) $v)->all();
    expect($ajustes)->toBe(['-9.87', '7.73']);
    $ajuste = DB::table('polizas')->where('empresa_id', $this->c['empresa']->id)->where('evento_tipo', 'interes.devengo_ajustado')->first();
    expect($ajuste)->not->toBeNull()
        ->and((string) DB::table('partidas_contables')->where('poliza_id', $ajuste->id)->sum('cargo'))->toBe('2.14');

    // Al vencimiento: 142.77 − 2.14 + (46.36 − 7.73 = 38.63) = 179.26, igual que con el abono a tiempo.
    devengarA($credito, '2026-03-15');
    expect(contableDevengado($credito))->toBe('179.26');
    // Idempotente: repetir la corrida no asienta nada.
    expect(devengarA($credito, '2026-03-15'))->toBe(['dias' => 0, 'interes' => '0.00']);
    expect(app(VerificadorIntegridad::class)->verificar())->toBe([])->and(polizasBalanceadas())->toBeTrue();
});

it('reestructura en el periodo en curso: el periodo partido se devenga una sola vez', function () {
    $credito = creditoActivo($this->c);
    pagar($credito, '888.49', '2026-02-15', $this->c['usuario']);
    devengarA($credito, '2026-02-25'); // cuota 2: 32.90

    // Reestructura al 02-25, 12 cuotas mensuales, sin capitalizar: principal 9,211.51; el calendario nuevo
    // inicia el 02-15 (inicio de la cuota en curso): cuota 2 nueva = 9,211.51 × 0.01 = 92.12.
    app(ReestructuradorCredito::class)->aplicarNuevaVersionCondiciones(new DatosNuevaVersionCondiciones(
        creditoUuid: $credito->uuid, fecha: '2026-02-25', plazo: 12, origenUuid: (string) Str::uuid7(), operador: $this->c['usuario'],
    ));
    expect(interesCuota($credito, 2))->toBe('92.12');

    // Al 03-15: 100.00 + 32.90 (heredado) + (92.12 − 32.90 = 59.22) = 192.12  (antes: 225.02).
    devengarA($credito, '2026-03-15');
    expect(contableDevengado($credito))->toBe('192.12');
    $credito->refresh();
    expect($credito->pago_sostenido_requerido)->toBeTrue()->and($credito->pago_sostenido_motivo)->toBe('reestructura')
        ->and($credito->pago_sostenido_desde->toDateString())->toBe('2026-02-25');
    expect(app(VerificadorIntegridad::class)->verificar())->toBe([])->and(polizasBalanceadas())->toBeTrue();
});

it('pago con fecha valor anterior al moratorio calculado: recalcula desde la fecha valor (determinista)', function () {
    $tarde = creditoActivo($this->c);
    // El job corre varios días: el moratorio se recalcula desde el vencimiento en cada corrida.
    //   02-20 (5 días):  788.49 × 0.18 × 5/360  = 1.971225 → 1.97
    //   03-01 (14 días): 788.49 × 0.18 × 14/360 = 5.519430 → 5.52
    //   03-07 (20 días): 788.49 × 0.18 × 20/360 = 7.884900 → 7.88
    foreach (['2026-02-20', '2026-03-01', '2026-03-07'] as $f) {
        devengarA($tarde, $f);
    }
    expect(moratorioCuota($tarde, 1))->toBe('7.88');

    // Pago de campo con fecha valor 02-25 sincronizado el 03-07:
    //   moratorio a 02-25 (10 días) = 788.49 × 0.18 × 10/360 = 3.94245 → 3.94 (se compensan 3.94)
    //   prelación: moratorio 3.94 + interés 100.00 + capital 784.55 = 888.49 → capital vencido 3.94
    //   02-25 → 03-07 (10 días) sobre 3.94: 3.94 × 0.18 × 10/360 = 0.0197 → 0.02; moratorio total 3.96
    $origen = (string) Str::uuid7();
    $r = pagar($tarde, '888.49', '2026-02-25', $this->c['usuario'], origen: $origen);
    expect(collect($r->aplicaciones)->map(fn ($a) => [$a->categoria, $a->monto])->all())
        ->toBe([['interes_moratorio', '3.94'], ['interes_ordinario', '100.00'], ['capital', '784.55']]);
    expect(moratorioCuota($tarde, 1))->toBe('3.96')->and(moratorioCuota($tarde, 1, 'saldo'))->toBe('0.02');
    expect(saldosCuotas($tarde)[1])->toBe(['capital' => '3.94', 'interes_moratorio' => '0.02', 'interes_ordinario' => '0.00']);
    // Idempotente: el mismo pago y la misma corrida no vuelven a mover nada.
    expect(pagar($tarde, '888.49', '2026-02-25', $this->c['usuario'], origen: $origen)->repetida)->toBeTrue();
    devengarA($tarde, '2026-03-07');
    expect(moratorioCuota($tarde, 1))->toBe('3.96');
    // Ningún movimiento se modificó: la compensación es un movimiento nuevo con renglón negativo.
    expect(DB::table('detalles_movimiento_credito')->where('credito_id', $tarde->id)->where('categoria', 'interes_moratorio')->where('monto', '<', 0)->sum('monto'))->toEqual('-3.94');

    // Mismo pago registrado a tiempo en otro crédito: idéntico resultado.
    $atiempo = creditoActivo($this->c);
    devengarA($atiempo, '2026-02-20');
    pagar($atiempo, '888.49', '2026-02-25', $this->c['usuario']);
    devengarA($atiempo, '2026-03-07');
    expect(saldosCuotas($atiempo))->toBe(saldosCuotas($tarde))->and(moratorioCuota($atiempo, 1))->toBe('3.96');

    // El reverso del pago retroactivo restaura el moratorio sobre el saldo completo: 7.88.
    app(ServicioCredito::class)->reversarAplicacion($origen, 'Pago duplicado en campo', $this->c['usuario']);
    expect(moratorioCuota($tarde, 1))->toBe('7.88')->and(moratorioCuota($tarde, 1, 'saldo'))->toBe('7.88');
    expect(saldosCuotas($tarde)[1]['capital'])->toBe('788.49');
    expect(app(VerificadorIntegridad::class)->verificar())->toBe([])->and(polizasBalanceadas())->toBeTrue();
});

it('libera a saldo a favor el moratorio ya cobrado que resultó no adeudado', function () {
    $credito = creditoActivo($this->c);
    devengarA($credito, '2026-03-07'); // 7.88 de moratorio (20 días)
    // Pago 1 (a tiempo, 03-07): 7.88 moratorio + 100.00 interés + 92.12 capital = 200.00 → capital vencido 696.37
    pagar($credito, '200.00', '2026-03-07', $this->c['usuario']);
    // Pago 2 llega después con fecha valor 02-25 por 788.49:
    //   moratorio a 02-25 = 3.94 → se compensan 3.94, que ya estaban cobrados → saldo a favor 3.94
    //   el pago 2 cubre capital 696.37 (interés y moratorio a 02-25 ya pagados) → excedente 92.12 adelantado a la cuota 2
    //   tramos con la nueva historia (el pago 1 conserva su aplicación; su capital cuenta desde el 03-07):
    //   (02-15, 02-25] base 788.49 = 3.94; (02-25, 03-07] base 788.49 − 696.37 = 92.12 → 92.12 × 0.18 × 10/360 = 0.4606 → 0.46
    //   moratorio total 4.40 (3.94 cobrado + 0.46 pendiente)
    $r = pagar($credito, '788.49', '2026-02-25', $this->c['usuario']);
    expect(collect($r->aplicaciones)->map(fn ($a) => [$a->numeroCuota, $a->categoria, $a->monto])->all())
        ->toBe([[1, 'capital', '696.37'], [2, 'interes_ordinario', '92.12']]);
    expect(moratorioCuota($credito, 1))->toBe('4.40')->and(moratorioCuota($credito, 1, 'saldo'))->toBe('0.46');
    expect((string) DB::table('saldos_credito')->where('credito_id', $credito->id)->value('saldo_a_favor'))->toBe('3.94');
    expect(app(VerificadorIntegridad::class)->verificar())->toBe([])->and(polizasBalanceadas())->toBeTrue();
});
