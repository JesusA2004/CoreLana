<?php

declare(strict_types=1);

namespace App\Dominios\Fondeo\Http\Recursos;

use App\Dominios\Fondeo\Modelos\FuenteFondeo;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin FuenteFondeo
 */
final class FuenteFondeoRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var FuenteFondeo $f */
        $f = $this->resource;
        $d = static fn ($v) => $v === null ? null : (string) $v;

        return [
            'uuid' => $f->uuid,
            'clave' => $f->clave,
            'nombre' => $f->nombre,
            'tipo' => $f->tipo->value,
            'estado' => $f->estado->value,
            'moneda' => $f->moneda,
            'persona_uuid' => $f->persona_id !== null ? Persona::query()->whereKey($f->persona_id)->value('uuid') : null,
            'condiciones' => [
                'tipo_tasa' => $f->tipo_tasa->value,
                'tasa_pasiva_anual' => $d($f->tasa_pasiva_anual),
                'tasa_referencia' => $f->tasa_referencia,
                'convencion_dias' => $f->convencion_dias,
                'comision_apertura' => (string) $f->comision_apertura,
                'comision_disposicion' => (string) $f->comision_disposicion,
                'comision_no_disposicion' => (string) $f->comision_no_disposicion,
                'garantia_requerida' => $f->garantia_requerida->value,
                'porcentaje_garantia_liquida' => $d($f->porcentaje_garantia_liquida),
                'aforo' => $d($f->aforo),
                'porcentaje_cartera_elegible' => $d($f->porcentaje_cartera_elegible),
                'limite_exposicion' => $d($f->limite_exposicion),
            ],
            'elegibilidad' => [
                'monto_minimo_credito' => $d($f->monto_minimo_credito),
                'monto_maximo_credito' => $d($f->monto_maximo_credito),
                'plazo_maximo_dias' => $f->plazo_maximo_dias,
                'productos' => ProductoCrediticio::query()->whereIn('id', $f->productosElegibles->pluck('producto_crediticio_id'))->orderBy('clave')->pluck('uuid')->all(),
                'sucursales' => Sucursal::query()->whereIn('id', $f->sucursalesElegibles->pluck('sucursal_id'))->orderBy('codigo')->pluck('uuid')->all(),
            ],
            'prioridad' => $f->prioridad,
            'observaciones' => $f->observaciones,
            'creado_en' => $f->created_at?->toIso8601String(),
        ];
    }
}
