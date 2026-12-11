<?php

use App\Dominios\Contabilidad\Acciones\InstalarCatalogoBase;
use App\Dominios\Creditos\Datos\DatosNuevaVersionCondiciones;
use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Enums\EstrategiaExcedente;
use App\Dominios\Creditos\Excepciones\ErrorCredito;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Servicios\FechaNegocio;
use App\Dominios\Creditos\Servicios\PoliticasCartera;
use App\Dominios\Creditos\Servicios\ReestructuradorCredito;
use App\Dominios\Creditos\Servicios\ServicioCredito;
use App\Dominios\Creditos\Servicios\ServicioDevengo;
use App\Dominios\Creditos\Servicios\VerificadorIntegridad;
use App\Dominios\Creditos\Trabajos\AplicarSaldosAFavor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

require_once __DIR__.'/Soporte/apoyo.php';

/*
| Pendientes 3, 4 y 5: uso del saldo a favor, pago sostenido y traspaso a cartera vencida configurables.
| Crédito base (a mano): 10,000.00 al 1 % mensual, 12 cuotas de 888.49, desembolso 2026-01-15.
|   cuota 1 (vence 02-15): interés 100.00, capital 788.49 → saldo 9,211.51
|   cuota 2 (vence 03-15): interés 9,211.51 × 0.01 = 92.12, capital 796.37
*/

function politica(array $c, array $datos, ?int $productoId = null): void
{
    app(PoliticasCartera::class)->configurar($productoId, $datos, $c['usuario']);
}

function saldoAFavor(Credito $credito): string
{
    return (string) DB::table('saldos_credito')->where('credito_id', $credito->id)->value('saldo_a_favor');
}

function correrSaldosAFavor(array $c, string $fecha): void
{
    (new AplicarSaldosAFavor($c['empresa']->id, $fecha))->handle(app(ServicioCredito::class));
}

beforeEach(function () {
    $this->c = prepararCreditos($this);
    app(InstalarCatalogoBase::class)->ejecutar();
});

it('conserva el saldo a favor por omisión y lo aplica al vencimiento cuando la política es automática', function () {
    $credito = creditoActivo($this->c);
    // 1,000.00 el 02-15: cuota 1 (888.49) y 111.51 a saldo a favor.
    $pago = pagar($credito, '1000.00', '2026-02-15', $this->c['usuario'], EstrategiaExcedente::SaldoAFavor);
    expect(saldoAFavor($credito))->toBe('111.51');

    // Política por omisión «conservar»: el comando no lo toca aunque venza la cuota 2.
    correrSaldosAFavor($this->c, '2026-03-15');
    expect(saldoAFavor($credito))->toBe('111.51');

    politica($this->c, ['uso_saldo_a_favor' => 'aplicar_siguiente_vencimiento']);
    correrSaldosAFavor($this->c, '2026-03-14'); // la cuota 2 aún no vence
    expect(saldoAFavor($credito))->toBe('111.51');

    // 03-15: 111.51 → interés 92.12 + capital 19.39; la cuota 2 queda con capital 796.37 − 19.39 = 776.98.
    correrSaldosAFavor($this->c, '2026-03-15');
    expect(saldoAFavor($credito))->toBe('0.00');
    expect(saldosCuotas($credito)[2])->toBe(['capital' => '776.98', 'interes_ordinario' => '0.00']);
    $mov = DB::table('movimientos_credito')->where('credito_id', $credito->id)->where('tipo', 'aplicacion_saldo')->first();
    expect($mov->clase_transaccion)->toBe('SALDO_FAVOR')->and((string) $mov->monto)->toBe('111.51')->and($mov->fecha_valor)->toBe('2026-03-15');
    $meta = json_decode((string) $mov->metadatos, true);
    expect($meta['movimientos_origen'])->toBe([$pago->movimientoUuid])
        ->and($meta['saldo_a_favor_antes'])->toBe('111.51')->and($meta['saldo_a_favor_despues'])->toBe('0.00');
    expect(DB::table('eventos_outbox')->where('tipo', 'creditos.saldo_a_favor_aplicado')->count())->toBe(1);
    // No es dinero nuevo: no aparece como pago ni en la fecha de último pago.
    expect(DB::table('saldos_credito')->where('credito_id', $credito->id)->value('fecha_ultimo_pago'))->toBe('2026-02-15');

    // Idempotente: repetir el mismo día no aplica de nuevo.
    expect(app(ServicioCredito::class)->aplicarSaldoAFavor($credito->uuid, '2026-03-15')?->repetida)->toBeTrue();
    expect(DB::table('movimientos_credito')->where('credito_id', $credito->id)->where('tipo', 'aplicacion_saldo')->count())->toBe(1);
    // Contabilidad: pago.aplicado contra 2.3.03 (saldo a favor), póliza cuadrada por 111.51.
    $poliza = DB::table('polizas')->where('evento_uuid', $mov->uuid)->first();
    expect($poliza->evento_tipo)->toBe('pago.aplicado')->and((string) DB::table('partidas_contables')->where('poliza_id', $poliza->id)->sum('cargo'))->toBe('111.51');
    expect(app(VerificadorIntegridad::class)->verificar())->toBe([]);
});

it('aplica el saldo a favor a solicitud por API (Idempotency-Key) y no deja reversar el pago que lo generó', function () {
    $credito = creditoActivo($this->c);
    $origen = (string) Str::uuid7();
    pagar($credito, '1000.00', '2026-02-15', $this->c['usuario'], EstrategiaExcedente::SaldoAFavor, $origen);
    // Nada exigible aún (hoy de prueba < 03-15): sin incluir futuras no hay a qué aplicarlo.
    $this->postJson("/api/v1/creditos/{$credito->uuid}/saldo-a-favor/aplicar", [], claveIdem())->assertStatus(409);
    $clave = claveIdem();
    // Incluyendo futuras: 111.51 al interés de la cuota 2 (92.12) y 19.39 a su capital, como pago adelantado.
    $r = $this->postJson("/api/v1/creditos/{$credito->uuid}/saldo-a-favor/aplicar", ['incluir_futuras' => true], $clave)->assertCreated();
    expect($r->json('data.aplicado'))->toBe('111.51');
    $this->postJson("/api/v1/creditos/{$credito->uuid}/saldo-a-favor/aplicar", ['incluir_futuras' => true], $clave)->assertOk();
    expect(saldoAFavor($credito))->toBe('0.00');

    expect(fn () => app(ServicioCredito::class)->reversarAplicacion($origen, 'Cheque devuelto', $this->c['usuario']))
        ->toThrow(ErrorCredito::class, 'reverse primero la aplicación del saldo a favor');
});

it('expone y configura la política de cartera por empresa y por producto', function () {
    $this->getJson('/api/v1/creditos/politica-cartera')->assertOk()
        ->assertJsonPath('data.origen', 'por_defecto')->assertJsonPath('data.dias_traspaso_vencida', 90)
        ->assertJsonPath('data.uso_saldo_a_favor', 'conservar')->assertJsonPath('data.pago_sostenido_periodos', 3);
    $this->putJson('/api/v1/creditos/politica-cartera', ['dias_traspaso_vencida' => 60, 'pago_sostenido_porcentaje_capital' => '0.2', 'pago_sostenido_modo' => 'cualquiera'])->assertOk()
        ->assertJsonPath('data.origen', 'empresa')->assertJsonPath('data.dias_traspaso_vencida', 60)->assertJsonPath('data.pago_sostenido_porcentaje_capital', '0.200000000000');
    $this->putJson('/api/v1/creditos/politica-cartera', ['producto' => $this->c['producto']->uuid, 'dias_traspaso_vencida' => 30])->assertOk()->assertJsonPath('data.origen', 'producto');
    $this->getJson('/api/v1/creditos/politica-cartera?producto='.$this->c['producto']->uuid)->assertOk()->assertJsonPath('data.dias_traspaso_vencida', 30);
    $this->putJson('/api/v1/creditos/politica-cartera', ['pago_sostenido_porcentaje_capital' => 0.2])->assertUnprocessable();
    $this->putJson('/api/v1/creditos/politica-cartera', ['pago_sostenido_periodos' => 0, 'pago_sostenido_porcentaje_capital' => '0'])->assertUnprocessable();
    expect(DB::table('bitacoras_auditoria')->where('accion', 'creditos.politica_cartera.configurada')->count())->toBe(2);
});

it('traspasa a vencida con los días de la política del producto', function () {
    politica($this->c, ['dias_traspaso_vencida' => 30], $this->c['producto']->id);
    $credito = creditoActivo($this->c);
    $servicio = app(ServicioDevengo::class);
    // Cuota 1 vence 02-15: al 03-16 lleva 29 días, al 03-17 lleva 30.
    expect($servicio->marcarVencido($credito->id, FechaNegocio::de('2026-03-16')))->toBeFalse();
    expect($servicio->marcarVencido($credito->id, FechaNegocio::de('2026-03-17')))->toBeTrue();
    $mov = DB::table('movimientos_credito')->where('credito_id', $credito->id)->where('tipo', 'traspaso_vencida')->first();
    expect(json_decode((string) $mov->metadatos, true)['dias_traspaso_vencida'])->toBe(30);
    expect(DB::table('historial_estado_credito')->where('credito_id', $credito->id)->orderBy('id')->pluck('estado_nuevo')->last())->toBe('vencido');
});

it('regresa a vigente en cuanto queda al corriente si la política no exige pago sostenido', function () {
    politica($this->c, ['regreso_vigente_requiere_pago_sostenido' => false]);
    $credito = creditoActivo($this->c);
    app(ServicioDevengo::class)->marcarVencido($credito->id, FechaNegocio::de('2026-05-16'));
    expect(Credito::query()->find($credito->id)->pago_sostenido_requerido)->toBeFalse();
    $vencido = app(ServicioCredito::class)->cotizarLiquidacion($credito->uuid, '2026-05-16')['vencido'];
    pagar($credito, $vencido, '2026-05-16', estrategia: EstrategiaExcedente::SaldoAFavor);
    expect(Credito::query()->find($credito->id)->estado)->toBe(EstadoCredito::Vigente);
});

it('mide el pago sostenido tras una reestructura: una cuota tardía reinicia la racha', function () {
    $credito = creditoActivo($this->c);
    pagar($credito, '888.49', '2026-02-15');
    // Reestructura al 02-25, 12 cuotas: principal 9,211.51; cuota nivelada = 9,211.51 × 0.01 / (1 − 1.01^−12)
    // = 818.4317 → 818.43, vencimientos 03-15, 04-15, 05-15, ...
    app(ReestructuradorCredito::class)->aplicarNuevaVersionCondiciones(new DatosNuevaVersionCondiciones(
        creditoUuid: $credito->uuid, fecha: '2026-02-25', plazo: 12, origenUuid: (string) Str::uuid7(),
    ));
    pagar($credito, '818.43', '2026-03-15');
    expect(Credito::query()->find($credito->id)->pagos_sostenidos_consecutivos)->toBe(1);
    // La cuota del 04-15 se paga el 04-20 (tarde): la racha se reinicia. 900.00 cubre cuota + moratorio; el resto a saldo a favor.
    pagar($credito, '900.00', '2026-04-20', estrategia: EstrategiaExcedente::SaldoAFavor);
    expect(Credito::query()->find($credito->id)->pagos_sostenidos_consecutivos)->toBe(0);
    foreach (['2026-05-15', '2026-06-15'] as $f) {
        pagar($credito, '818.43', $f);
    }
    $credito->refresh();
    expect($credito->pagos_sostenidos_consecutivos)->toBe(2)->and($credito->pago_sostenido_alcanzado_en)->toBeNull();
    pagar($credito, '818.43', '2026-07-15');
    $credito->refresh();
    expect($credito->pagos_sostenidos_consecutivos)->toBe(3)->and($credito->pago_sostenido_alcanzado_en->toDateString())->toBe('2026-07-15')
        ->and($credito->estado)->toBe(EstadoCredito::Vigente);
    $evento = DB::table('eventos_outbox')->where('tipo', 'creditos.pago_sostenido_alcanzado')->first();
    expect(json_decode((string) $evento->carga, true))->toMatchArray(['credito_uuid' => $credito->uuid, 'motivo' => 'reestructura', 'pagos_consecutivos' => 3, 'fecha' => '2026-07-15']);
    // Expuesto en la API para Regulatorio / Riesgos.
    $this->getJson("/api/v1/creditos/{$credito->uuid}")->assertOk()
        ->assertJsonPath('data.pago_sostenido.alcanzado', true)->assertJsonPath('data.pago_sostenido.periodos_requeridos', 3)
        ->assertJsonPath('data.pago_sostenido.alcanzado_en', '2026-07-15')
        ->assertJsonPath('data.pago_sostenido.pagos_consecutivos', 3);
});

it('acepta el criterio de porcentaje de capital en modo «cualquiera»', function () {
    politica($this->c, ['pago_sostenido_periodos' => 3, 'pago_sostenido_porcentaje_capital' => '0.2', 'pago_sostenido_modo' => 'cualquiera']);
    $credito = creditoActivo($this->c);
    pagar($credito, '888.49', '2026-02-15');
    app(ReestructuradorCredito::class)->aplicarNuevaVersionCondiciones(new DatosNuevaVersionCondiciones(
        creditoUuid: $credito->uuid, fecha: '2026-02-25', plazo: 12, origenUuid: (string) Str::uuid7(),
    ));
    // Capital base 9,211.51; 20 % = 1,842.302. Calendario nuevo (cuota 818.43):
    //   03-15: interés 9,211.51 × 0.01 = 92.12, capital 726.31 → 8,485.20
    //   04-15: interés 84.85, capital 733.58 → 7,751.62;  05-15: interés 77.52
    // Pago de 2,200.00 el 03-15 (pago adelantado): 818.43 + 818.43 + 77.52 de interés = 1,714.38;
    // resto 485.62 a capital de la cuota 05-15. Capital pagado = 726.31 + 733.58 + 485.62 = 1,945.51
    // → 1,945.51 / 9,211.51 = 21.12 % ≥ 20 % (con 2,000.00 serían 1,745.51 = 18.95 %, insuficiente).
    pagar($credito, '2200.00', '2026-03-15');
    $credito->refresh();
    expect($credito->pago_sostenido_alcanzado_en?->toDateString())->toBe('2026-03-15')->and($credito->pagos_sostenidos_consecutivos)->toBe(1);
});
