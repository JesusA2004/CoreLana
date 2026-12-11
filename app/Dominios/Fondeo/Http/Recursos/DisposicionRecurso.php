<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Http\Recursos;

use App\Dominios\Fondeo\Modelos\CuotaPasivoFondeo;
use App\Dominios\Fondeo\Modelos\DisposicionFondeo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin DisposicionFondeo
 */
final class DisposicionRecurso extends JsonResource
{
    public bool $conCalendario = false;

    public function conCalendario(): self
    {
        $this->conCalendario = true;

        return $this;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var DisposicionFondeo $d */
        $d = $this->resource;
        $datos = [
            'uuid' => $d->uuid,
            'folio' => $d->folio,
            'linea_uuid' => $d->linea->uuid,
            'fuente_uuid' => $d->fuente->uuid,
            'fecha_disposicion' => $d->fecha_disposicion->toDateString(),
            'monto' => (string) $d->monto,
            'comision' => (string) $d->comision,
            'tasa_anual' => (string) $d->tasa_anual,
            'metodo_amortizacion' => $d->metodo_amortizacion->value,
            'frecuencia' => $d->frecuencia->value,
            'plazo' => $d->plazo,
            'convencion_dias' => $d->convencion_dias->value,
            'saldo_capital' => (string) $d->saldo_capital,
            'interes_devengado' => (string) $d->interes_devengado,
            'interes_pagado' => (string) $d->interes_pagado,
            'interes_devengado_pendiente' => (string) $d->interesDevengadoPendiente(),
            'devengado_hasta' => $d->devengado_hasta?->toDateString(),
            'estado' => $d->estado->value,
            'referencia' => $d->referencia,
            'registrado_en' => $d->registrado_en->toIso8601String(),
        ];
        if ($this->conCalendario) {
            $datos['calendario'] = $d->cuotas->map(fn (CuotaPasivoFondeo $c) => [
                'numero' => $c->numero,
                'fecha_inicio' => $c->fecha_inicio->toDateString(),
                'fecha_vencimiento' => $c->fecha_vencimiento->toDateString(),
                'dias' => $c->dias,
                'saldo_inicial' => (string) $c->saldo_inicial,
                'capital' => (string) $c->capital,
                'interes' => (string) $c->interes,
                'total' => (string) $c->total,
                'saldo_final' => (string) $c->saldo_final,
                'capital_pagado' => (string) $c->capital_pagado,
                'interes_pagado' => (string) $c->interes_pagado,
                'estado' => $c->estado->value,
            ])->values()->all();
        }

        return $datos;
    }
}
