<?php

namespace App\Dominios\Personas\Http\Recursos;

use App\Dominios\Personas\Modelos\Persona;
use App\Dominios\Personas\Servicios\Enmascarador;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Persona con PII enmascarada salvo permiso personas.persona.ver_datos_sensibles.
 * Nunca expone ids internos. Montos como cadena decimal.
 *
 * @mixin Persona
 */
final class PersonaRecurso extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        /** @var Persona $p */
        $p = $this->resource;
        $ver = (bool) $request->attributes->get('personas.ver_sensibles', false);
        $f = $p->fisica;
        $m = $p->moral;

        return [
            'uuid' => $p->uuid,
            'tipo' => $p->tipo->value,
            'nombre_completo' => $p->nombre_completo,
            'estado' => $p->estado->value,
            'fusionada_en' => $p->fusionada_en?->toIso8601String(),
            'persona_destino_uuid' => $p->persona_destino_id !== null ? $p->personaDestino?->uuid : null,
            'datos_sensibles_visibles' => $ver,
            'fisica' => $f === null ? null : [
                'nombres' => $f->nombres,
                'primer_apellido' => $f->primer_apellido,
                'segundo_apellido' => $f->segundo_apellido,
                'fecha_nacimiento' => $f->fecha_nacimiento?->toDateString(),
                'sexo' => $f->sexo,
                'curp' => $ver ? $f->curp_cifrado : Enmascarador::curp($f->curp_cifrado),
                'rfc' => $ver ? $f->rfc_cifrado : Enmascarador::rfc($f->rfc_cifrado),
                'nacionalidad' => $f->nacionalidad,
                'estado_civil' => $f->estado_civil,
                'ocupacion' => $f->ocupacion,
                'actividad_economica' => $f->actividad_economica,
                'ingresos_mensuales' => $f->ingresos_mensuales !== null ? (string) $f->ingresos_mensuales : null,
                'egresos_mensuales' => $f->egresos_mensuales !== null ? (string) $f->egresos_mensuales : null,
            ],
            'moral' => $m === null ? null : [
                'razon_social' => $m->razon_social,
                'nombre_comercial' => $m->nombre_comercial,
                'rfc' => $ver ? $m->rfc_cifrado : Enmascarador::rfc($m->rfc_cifrado),
                'fecha_constitucion' => $m->fecha_constitucion?->toDateString(),
            ],
            'roles' => [
                'cliente' => $p->cliente === null ? null : ['uuid' => $p->cliente->uuid, 'numero_cliente' => $p->cliente->numero_cliente, 'estado' => $p->cliente->estado->value],
                'colaborador' => $p->colaborador === null ? null : ['uuid' => $p->colaborador->uuid, 'numero_empleado' => $p->colaborador->numero_empleado, 'estado' => $p->colaborador->estado->value],
            ],
            'creado_en' => $p->created_at?->toIso8601String(),
        ];
    }
}
