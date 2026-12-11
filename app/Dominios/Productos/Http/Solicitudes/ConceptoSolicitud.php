<?php

namespace App\Dominios\Productos\Http\Solicitudes;

use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\MotorFinanciero\Enums\TipoConcepto;
use App\Dominios\Productos\Enums\FormaCobro;
use App\Dominios\Productos\Enums\MomentoConcepto;
use App\Dominios\Productos\Enums\TipoCalculoConcepto;
use App\Dominios\Productos\Permisos;
use Illuminate\Validation\Rule;

/**
 * Cargo o seguro de una versión (la ruta determina cuál: nombre de ruta *.seguros.* / seguros-producto).
 */
final class ConceptoSolicitud extends SolicitudProductos
{
    protected function permiso(): string
    {
        return Permisos::VERSION_EDITAR_BORRADOR;
    }

    public function esSeguro(): bool
    {
        return str_contains((string) $this->route()?->getName(), 'seguros');
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $r = $this->requerido();

        $reglas = [
            'clave' => [$r, 'string', 'max:40', 'regex:/^[A-Za-z0-9_\-]+$/'],
            'nombre' => [$r, 'string', 'max:150'],
            'momento' => [$r, Rule::enum(MomentoConcepto::class)],
            'forma_cobro' => [$r, Rule::enum(FormaCobro::class)],
            'tipo_calculo' => [$r, Rule::enum(TipoCalculoConcepto::class)],
            'monto' => ['sometimes', 'nullable', DecimalCadena::monto()],
            'tasa' => ['sometimes', 'nullable', DecimalCadena::tasa()],
            'periodicidad' => ['sometimes', 'nullable', Rule::enum(Frecuencia::class)],
            'aplica_iva' => ['sometimes', 'boolean:strict'],
            'cuenta_contable_concepto' => [$r, 'string', 'max:60', 'regex:/^[A-Za-z0-9._\-]+$/'],
        ];

        if ($this->esSeguro()) {
            $reglas['aseguradora'] = [$r, 'string', 'max:200'];
            $reglas['obligatorio'] = ['sometimes', 'boolean:strict'];
        } else {
            $reglas['tipo_concepto'] = [$r, Rule::in([TipoConcepto::Comision->value, TipoConcepto::CargoInicial->value, TipoConcepto::CargoAdicional->value])];
        }

        return $reglas;
    }
}
