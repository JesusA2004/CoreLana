<?php

declare(strict_types=1);

namespace App\Dominios\Impresion\Http\Recursos;

use App\Dominios\Impresion\Modelos\VersionPlantillaTicket;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin VersionPlantillaTicket
 */
final class RecursoVersionPlantilla extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var VersionPlantillaTicket $v */
        $v = $this->resource;

        return [
            'uuid' => $v->uuid,
            'version' => $v->version,
            'ancho_papel' => $v->ancho_papel,
            'hash_diseno' => $v->hash_diseno,
            'recursos' => $v->recursos,
            'vigente_desde' => $v->vigente_desde->toIso8601String(),
            'restaurada_de' => $v->restaurada_de,
            'publicada_en' => $v->publicada_en->toIso8601String(),
            'diseno' => $this->when($request->boolean('con_diseno'), fn () => $v->diseno),
        ];
    }
}
