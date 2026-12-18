<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Http\Recursos;

use App\Dominios\Comunicaciones\Enums\AppMovil;
use App\Dominios\Comunicaciones\Modelos\Notificacion;
use App\Dominios\Comunicaciones\Servicios\ResolutorDestinoApp;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\DB;

/**
 * @mixin Notificacion
 */
final class RecursoNotificacion extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        // Misma decisión que el push (ResolutorDestinoApp): un cliente abre la app cliente; el resto, la de gestor.
        if (! $request->attributes->has('comunicaciones.tipo_usuario')) {
            // Se lee de la BD (la instancia autenticada puede no traer la columna) una vez por solicitud.
            $request->attributes->set('comunicaciones.tipo_usuario', (string) DB::table('users')->where('id', $request->user()?->getAuthIdentifier())->value('tipo_usuario'));
        }
        $app = $request->attributes->get('comunicaciones.tipo_usuario') === 'cliente' ? AppMovil::Cliente : AppMovil::Gestor;
        $destino = app(ResolutorDestinoApp::class)->resolver($this->datos, $app);

        return [
            'uuid' => $this->uuid,
            'categoria' => $this->categoria->value,
            'prioridad' => $this->prioridad->value,
            'titulo' => $this->titulo,
            'cuerpo' => $this->cuerpo,
            'datos' => $this->datos ?? (object) [],
            'destino' => $destino['destino'],
            'enlace' => $destino['enlace'],
            'leida' => $this->leida_en !== null,
            'leida_en' => $this->leida_en?->toIso8601String(),
            'creada_en' => $this->created_at?->toIso8601String(),
        ];
    }
}
