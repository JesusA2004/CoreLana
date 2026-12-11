<?php

namespace App\Dominios\Tesoreria\Servicios;

use App\Dominios\Tesoreria\Contratos\FuenteFlujoProyectado;
use App\Dominios\Tesoreria\Enums\EstadoCuentaBancaria;
use App\Dominios\Tesoreria\Enums\SentidoMovimiento;
use App\Dominios\Tesoreria\Modelos\CuentaBancaria;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;

/**
 * Proyección diaria de flujo de efectivo (andamiaje): saldo actual + flujos programados de las
 * fuentes registradas (FuenteFlujoProyectado::ETIQUETA) + traslados comprometidos de tesorería.
 * No inventa cifras: sin fuentes externas, solo refleja lo que existe.
 */
final class ProyeccionFlujoEfectivo
{
    public function __construct(
        private readonly ServicioPosicionEfectivo $posicion,
        private readonly FuenteFlujoTraslados $traslados,
    ) {}

    /**
     * @return array{moneda: string, saldo_inicial: string, fuentes: list<string>, dias: list<array{fecha: string, entradas: string, salidas: string, saldo_proyectado: string, detalle: list<array<string, mixed>>}>}
     */
    public function proyectar(CarbonImmutable $desde, CarbonImmutable $hasta, string $moneda = 'MXN'): array
    {
        $saldo = BigDecimal::zero();
        foreach (CuentaBancaria::query()->where('estado', EstadoCuentaBancaria::Activa->value)->where('moneda', $moneda)->get() as $cuenta) {
            $saldo = $saldo->plus($this->posicion->saldoCuenta($cuenta, $desde->subDay()));
        }
        $inicial = $saldo;

        /** @var list<FuenteFlujoProyectado> $fuentes */
        $fuentes = [$this->traslados];
        foreach (app()->tagged(FuenteFlujoProyectado::ETIQUETA) as $fuente) {
            if ($fuente instanceof FuenteFlujoProyectado) {
                $fuentes[] = $fuente;
            }
        }

        $porDia = [];
        foreach ($fuentes as $fuente) {
            foreach ($fuente->proyectar($desde, $hasta, $moneda) as $flujo) {
                $porDia[$flujo->fecha->toDateString()][] = $flujo;
            }
        }

        $dias = [];
        for ($dia = $desde; $dia->lessThanOrEqualTo($hasta); $dia = $dia->addDay()) {
            $entradas = BigDecimal::zero();
            $salidas = BigDecimal::zero();
            $detalle = [];
            foreach ($porDia[$dia->toDateString()] ?? [] as $flujo) {
                if ($flujo->sentido === SentidoMovimiento::Abono) {
                    $entradas = $entradas->plus($flujo->monto);
                } else {
                    $salidas = $salidas->plus($flujo->monto);
                }
                $detalle[] = ['origen' => $flujo->origen, 'concepto' => $flujo->concepto, 'sentido' => $flujo->sentido->value, 'monto' => Decimal::texto($flujo->monto), 'referencia_uuid' => $flujo->referenciaUuid];
            }
            $saldo = $saldo->plus($entradas)->minus($salidas);
            $dias[] = ['fecha' => $dia->toDateString(), 'entradas' => Decimal::texto($entradas), 'salidas' => Decimal::texto($salidas), 'saldo_proyectado' => Decimal::texto($saldo), 'detalle' => $detalle];
        }

        return [
            'moneda' => $moneda,
            'saldo_inicial' => Decimal::texto($inicial),
            'fuentes' => array_map(fn (FuenteFlujoProyectado $f) => $f->nombre(), $fuentes),
            'dias' => $dias,
        ];
    }
}
