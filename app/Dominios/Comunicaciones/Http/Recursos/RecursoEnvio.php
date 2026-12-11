<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Http\Recursos;

use App\Dominios\Comunicaciones\Modelos\EnvioNotificacion;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Vista administrativa: destino siempre enmascarado.
 *
 * @mixin EnvioNotificacion
 */
final class RecursoEnvio extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'uuid' => $this->uuid,
            'canal' => $this->canal->value,
            'proveedor' => $this->proveedor,
            'estado' => $this->estado->value,
            'destino' => $this->destino_enmascarado,
            'asunto' => $this->asunto,
            'intentos' => $this->intentos,
            'error' => $this->error,
            'motivo_descarte' => $this->motivo_descarte,
            'id_externo' => $this->id_externo,
            'programado_para' => $this->programado_para?->toIso8601String(),
            'enviado_en' => $this->enviado_en?->toIso8601String(),
            'creado_en' => $this->created_at?->toIso8601String(),
            'notificacion' => $this->whenLoaded('notificacion', fn () => [
                'uuid' => $this->notificacion->uuid,
                'categoria' => $this->notificacion->categoria->value,
                'titulo' => $this->notificacion->titulo,
                'origen' => $this->notificacion->origen,
                'plantilla_clave' => $this->notificacion->plantilla_clave,
            ]),
        ];
    }
}
