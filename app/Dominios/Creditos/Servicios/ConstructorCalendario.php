<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Servicios;

use App\Dominios\Creditos\Enums\CategoriaConcepto;
use App\Dominios\Creditos\Enums\EstadoCuota;
use App\Dominios\Creditos\Modelos\CalendarioPago;
use App\Dominios\Creditos\Modelos\ConceptoCuota;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Creditos\Modelos\Cuota;
use App\Dominios\Creditos\Modelos\VersionCondicionesCredito;
use App\Dominios\MotorFinanciero\Datos\Cuota as CuotaMotor;
use App\Dominios\MotorFinanciero\Enums\TipoConcepto;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Carbon;

/**
 * Persiste una versión de condiciones, su calendario y las cuotas/conceptos programados que produjo
 * el Motor Financiero. No asienta movimientos: devuelve los conceptos creados para que el llamador
 * registre el cargo (exigible) en el libro.
 *
 * Mapeo cuota del motor → conceptos_cuota (código único por cuota):
 *   capital → capital | interes → interes_ordinario | ivaInteres → iva_interes_ordinario
 *   concepto periódico (seguro/comisión/cargo) → categoria según tipo, código del producto,
 *   y su IVA como iva_<código>.
 */
final class ConstructorCalendario
{
    /**
     * @param  array<string, mixed>  $atributos  columnas de versiones_condiciones_credito
     */
    public function crearVersion(Credito $credito, array $atributos): VersionCondicionesCredito
    {
        $numero = (int) VersionCondicionesCredito::query()->where('credito_id', $credito->id)->max('numero') + 1;

        /** @var VersionCondicionesCredito $v */
        $v = VersionCondicionesCredito::query()->create($atributos + [
            'credito_id' => $credito->id,
            'numero' => $numero,
            'created_at' => Carbon::now(),
        ]);

        return $v;
    }

    /**
     * @param  list<CuotaMotor>  $cuotasMotor
     * @return array{calendario: CalendarioPago, cuotas: list<Cuota>, conceptos: list<ConceptoCuota>}
     */
    public function crearCalendario(Credito $credito, VersionCondicionesCredito $version, array $cuotasMotor, string $motivo, int $diasTolerancia): array
    {
        $numeroVersion = (int) CalendarioPago::query()->where('credito_id', $credito->id)->max('numero_version') + 1;

        /** @var CalendarioPago $calendario */
        $calendario = CalendarioPago::query()->create([
            'credito_id' => $credito->id,
            'version_condiciones_id' => $version->id,
            'numero_version' => $numeroVersion,
            'desde_cuota' => $cuotasMotor === [] ? 1 : $cuotasMotor[0]->numero,
            'motivo' => $motivo,
            'created_at' => Carbon::now(),
        ]);

        $cuotas = [];
        $conceptos = [];
        foreach ($cuotasMotor as $cm) {
            $vencimiento = CarbonImmutable::instance($cm->fechaVencimiento)->startOfDay();
            /** @var Cuota $cuota */
            $cuota = Cuota::query()->create([
                'credito_id' => $credito->id,
                'calendario_pago_id' => $calendario->id,
                'numero' => $cm->numero,
                'fecha_inicio' => CarbonImmutable::instance($cm->fechaInicio)->toDateString(),
                'fecha_vencimiento' => $vencimiento->toDateString(),
                'fecha_limite' => $vencimiento->addDays($diasTolerancia)->toDateString(),
                'dias' => $cm->dias,
                'saldo_capital_inicial' => Decimal::monto($cm->saldoInicial),
                'saldo_capital_final' => Decimal::monto($cm->saldoFinal),
                'monto_programado' => Decimal::monto($cm->total),
                'es_gracia' => $cm->esGracia,
                'estado' => EstadoCuota::Pendiente,
                'vigente' => true,
            ]);
            $cuotas[] = $cuota;

            $filas = [
                [CategoriaConcepto::Capital, TipoConcepto::Capital, 'capital', $cm->capital],
                [CategoriaConcepto::InteresOrdinario, TipoConcepto::InteresOrdinario, 'interes_ordinario', $cm->interes],
            ];
            if ($cm->ivaInteres->isPositive() || $version->iva_sobre_interes) {
                $filas[] = [CategoriaConcepto::IvaInteresOrdinario, TipoConcepto::IvaInteresOrdinario, 'iva_interes_ordinario', $cm->ivaInteres];
            }
            foreach ($cm->conceptos as $mc) {
                $categoria = CategoriaConcepto::desdeConceptoTabla($mc->tipo);
                $filas[] = [$categoria, $mc->tipo, $mc->codigo, $mc->monto];
                if ($mc->iva->isPositive()) {
                    $filas[] = [$categoria->iva() ?? CategoriaConcepto::IvaCargoCalendario, $mc->tipo->tipoIva() ?? TipoConcepto::IvaCargo, 'iva_'.$mc->codigo, $mc->iva];
                }
            }
            foreach ($filas as [$categoria, $tipo, $codigo, $monto]) {
                $conceptos[] = $this->crearConcepto($credito, $cuota, $categoria, $tipo, $codigo, $monto);
            }
        }

        return ['calendario' => $calendario, 'cuotas' => $cuotas, 'conceptos' => $conceptos];
    }

    public function crearConcepto(Credito $credito, Cuota $cuota, CategoriaConcepto $categoria, TipoConcepto $tipo, string $codigo, BigDecimal $programado): ConceptoCuota
    {
        /** @var ConceptoCuota $c */
        $c = ConceptoCuota::query()->create([
            'credito_id' => $credito->id,
            'cuota_id' => $cuota->id,
            'categoria' => $categoria,
            'tipo_concepto' => $tipo,
            'codigo' => mb_substr($codigo, 0, 60),
            'monto_programado' => Decimal::monto($programado),
        ]);

        return $c->refresh();
    }
}
