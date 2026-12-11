<?php

namespace App\Dominios\Personas\Http\Solicitudes;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Alta/edición de persona. La autorización de negocio la hace el controlador
 * con el Autorizador (aquí solo validación de forma).
 */
final class GuardarPersonaSolicitud extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $creando = $this->isMethod('post');
        $tipo = $creando ? $this->input('tipo') : null;
        $fisica = $tipo === 'fisica';
        $moral = $tipo === 'moral';
        $decimal = ['nullable', 'string', 'regex:/^\d{1,22}(\.\d{1,2})?$/'];

        return [
            'tipo' => [$creando ? 'required' : 'prohibited', Rule::in(['fisica', 'moral'])],
            'nombres' => [$fisica ? 'required' : 'sometimes', 'string', 'max:150'],
            'primer_apellido' => [$fisica ? 'required' : 'sometimes', 'string', 'max:100'],
            'segundo_apellido' => ['nullable', 'string', 'max:100'],
            'fecha_nacimiento' => ['nullable', 'date', 'before:today'],
            'sexo' => ['nullable', Rule::in(['H', 'M', 'X'])],
            'curp' => ['nullable', 'string', 'regex:/^[A-Za-z]{4}\d{6}[HMXhmx][A-Za-z]{5}[A-Za-z0-9]\d$/'],
            'rfc' => ['nullable', 'string', 'regex:/^[A-Za-zÑñ&]{3,4}\d{6}[A-Za-z0-9]{3}$/'],
            'nacionalidad' => ['nullable', 'string', 'size:2'],
            'estado_civil' => ['nullable', 'string', 'max:20'],
            'ocupacion' => ['nullable', 'string', 'max:150'],
            'actividad_economica' => ['nullable', 'string', 'max:150'],
            'ingresos_mensuales' => $decimal,
            'egresos_mensuales' => $decimal,
            'dependientes_economicos' => ['nullable', 'integer', 'min:0', 'max:50'],
            'razon_social' => [$moral ? 'required' : 'sometimes', 'string', 'max:300'],
            'nombre_comercial' => ['nullable', 'string', 'max:200'],
            'fecha_constitucion' => ['nullable', 'date', 'before_or_equal:today'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'ingresos_mensuales.regex' => 'Envíe el monto como cadena decimal con máximo 2 decimales.',
            'egresos_mensuales.regex' => 'Envíe el monto como cadena decimal con máximo 2 decimales.',
        ];
    }
}
