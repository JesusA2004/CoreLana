<?php

declare(strict_types=1);

namespace App\Dominios\Impresion\Http\Recursos;

use App\Dominios\Impresion\Modelos\PlantillaTicket;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin PlantillaTicket
 */
final class RecursoPlantillaTicket extends JsonResource
{
    public bool $conDiseno = false;

    public function conDiseno(): self
    {
        $this->conDiseno = true;

        return $this;
    }

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var PlantillaTicket $p */
        $p = $this->resource;
        $ultima = $p->relationLoaded('ultimaVersion') ? $p->ultimaVersion : null;

        return [
            'uuid' => $p->uuid,
            'tipo_comprobante' => $p->tipo_comprobante->value,
            'sucursal' => $p->sucursal === null ? null : ['uuid' => $p->sucursal->uuid, 'nombre' => $p->sucursal->nombre],
            'nombre' => $p->nombre,
            'ancho_papel' => $p->ancho_papel,
            'estado' => $p->estado->value,
            'version' => $p->version,
            'vigente_desde' => $p->vigente_desde?->toIso8601String(),
            'hash_diseno' => $p->hash_diseno,
            'cambios_sin_publicar' => $this->when($p->relationLoaded('ultimaVersion'), fn () => $ultima === null || $ultima->hash_diseno !== $p->hash_diseno),
            'diseno' => $this->when($this->conDiseno, fn () => $p->diseno),
            'publicada_en' => $p->publicada_en?->toIso8601String(),
            'archivada_en' => $p->archivada_en?->toIso8601String(),
            'creada_en' => $p->created_at?->toIso8601String(),
            'actualizada_en' => $p->updated_at?->toIso8601String(),
        ];
    }
}
