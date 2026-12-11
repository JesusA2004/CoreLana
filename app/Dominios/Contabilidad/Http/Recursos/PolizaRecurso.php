<?php

namespace App\Dominios\Contabilidad\Http\Recursos;

use App\Dominios\Contabilidad\Modelos\PartidaContable;
use App\Dominios\Contabilidad\Modelos\Poliza;
use Brick\Math\BigDecimal;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Póliza con sus partidas (si están cargadas con 'partidas.cuenta'). Montos como cadena.
 *
 * @mixin Poliza
 */
final class PolizaRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Poliza $poliza */
        $poliza = $this->resource;

        $datos = [
            'uuid' => $poliza->uuid,
            'folio' => $poliza->folio,
            'tipo' => $poliza->tipo->value,
            'estado' => $poliza->estado->value,
            'fecha_contable' => $poliza->fecha_contable->toDateString(),
            'moneda' => $poliza->moneda,
            'tipo_cambio' => (string) $poliza->tipo_cambio,
            'concepto' => $poliza->concepto,
            'origen' => $poliza->evento_tipo !== null ? ['evento_tipo' => $poliza->evento_tipo, 'evento_uuid' => $poliza->evento_uuid] : null,
            'poliza_reversada_uuid' => $poliza->relationLoaded('polizaReversada') ? $poliza->polizaReversada?->uuid : null,
            'reversada_por_uuid' => $poliza->relationLoaded('reverso') ? $poliza->reverso?->uuid : null,
            'motivo_reverso' => $poliza->motivo_reverso,
            'contabilizada_en' => $poliza->contabilizada_en?->toIso8601String(),
        ];

        if ($poliza->relationLoaded('partidas')) {
            $cargos = BigDecimal::zero();
            $abonos = BigDecimal::zero();
            $datos['partidas'] = $poliza->partidas->map(function (PartidaContable $p) use (&$cargos, &$abonos) {
                $cargos = $cargos->plus($p->cargo);
                $abonos = $abonos->plus($p->abono);

                return [
                    'linea' => $p->numero_linea,
                    'cuenta' => $p->relationLoaded('cuenta') ? $p->cuenta?->codigo : null,
                    'cargo' => (string) $p->cargo,
                    'abono' => (string) $p->abono,
                    'moneda' => $p->moneda,
                    'tipo_cambio' => (string) $p->tipo_cambio,
                    'importe_moneda_base' => (string) $p->importe_moneda_base,
                    'tercero_tipo' => $p->tercero_tipo,
                    'tercero_uuid' => $p->tercero_uuid,
                    'descripcion' => $p->descripcion,
                ];
            })->all();
            $datos['total_cargos'] = (string) $cargos->toScale(2);
            $datos['total_abonos'] = (string) $abonos->toScale(2);
        }

        return $datos;
    }
}
