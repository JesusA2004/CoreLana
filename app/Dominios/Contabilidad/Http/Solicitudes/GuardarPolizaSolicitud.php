<?php

namespace App\Dominios\Contabilidad\Http\Solicitudes;

use App\Dominios\Contabilidad\Enums\TipoPoliza;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Póliza manual. Montos como cadena decimal (máx. 2 decimales); nunca números JSON.
 * Las partidas referencian la cuenta por código del catálogo vigente.
 */
final class GuardarPolizaSolicitud extends FormRequest
{
    public const MONTO = 'regex:/^\d{1,22}(\.\d{1,2})?$/';

    public function authorize(): bool
    {
        return true; // La autorización de negocio la hace el controlador vía Autorizador.
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'tipo' => ['required', Rule::in(array_map(fn (TipoPoliza $t) => $t->value, TipoPoliza::manuales()))],
            'fecha_contable' => ['required', 'date_format:Y-m-d'],
            'concepto' => ['required', 'string', 'max:2000'],
            'moneda' => ['nullable', 'string', 'regex:/^[A-Z]{3}$/'],
            'tipo_cambio' => ['nullable', 'string', 'regex:/^\d{1,10}(\.\d{1,10})?$/'],
            'contabilizar' => ['sometimes', 'boolean'],
            'partidas' => ['required', 'array', 'min:2', 'max:1000'],
            'partidas.*.cuenta' => ['required', 'string', 'max:40'],
            'partidas.*.cargo' => ['nullable', 'string', self::MONTO],
            'partidas.*.abono' => ['nullable', 'string', self::MONTO],
            'partidas.*.descripcion' => ['nullable', 'string', 'max:300'],
            'partidas.*.moneda' => ['nullable', 'string', 'regex:/^[A-Z]{3}$/'],
            'partidas.*.tipo_cambio' => ['nullable', 'string', 'regex:/^\d{1,10}(\.\d{1,10})?$/'],
            'partidas.*.tercero_tipo' => ['nullable', 'string', 'regex:/^[a-z][a-z0-9_]{1,39}$/', 'required_with:partidas.*.tercero_uuid'],
            'partidas.*.tercero_uuid' => ['nullable', 'uuid', 'required_with:partidas.*.tercero_tipo'],
            'partidas.*.centro_costo' => ['nullable', 'string', 'max:40'],
        ];
    }
}
