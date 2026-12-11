<?php

namespace App\Dominios\Productos\Http\Solicitudes;

use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\Productos\Permisos;
use Illuminate\Validation\Rule;

/**
 * Regla de tasa. Rangos inclusivos; null = sin límite / todas.
 */
final class ReglaTasaSolicitud extends SolicitudProductos
{
    protected function permiso(): string
    {
        return Permisos::VERSION_EDITAR_BORRADOR;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $r = $this->requerido();
        $enteroNulo = fn (int $min, int $max) => ['sometimes', 'nullable', 'integer:strict', "min:{$min}", "max:{$max}"];
        $lista = ['sometimes', 'nullable', 'array', 'list', 'min:1'];

        return [
            'nombre' => ['sometimes', 'nullable', 'string', 'max:150'],
            'prioridad' => [$r, 'integer:strict', 'min:1', 'max:10000'],
            'monto_minimo' => ['sometimes', 'nullable', DecimalCadena::monto()],
            'monto_maximo' => ['sometimes', 'nullable', DecimalCadena::monto()],
            'plazo_minimo' => $enteroNulo(1, 10000),
            'plazo_maximo' => $enteroNulo(1, 10000),
            'frecuencias' => $lista,
            'frecuencias.*' => ['distinct', Rule::enum(Frecuencia::class)],
            'ciclo_minimo' => $enteroNulo(1, 1000),
            'ciclo_maximo' => $enteroNulo(1, 1000),
            'segmentos' => $lista,
            'segmentos.*' => ['string', 'distinct', 'regex:/^[A-Za-z0-9_\-]{1,60}$/'],
            'sucursales' => $lista,
            'sucursales.*' => ['uuid', 'distinct'],
            'vigente_desde' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'vigente_hasta' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'tasa_anual' => [$r, DecimalCadena::tasa()],
            'tasa_moratoria_anual' => ['sometimes', 'nullable', DecimalCadena::tasa()],
        ];
    }
}
