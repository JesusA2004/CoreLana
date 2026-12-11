<?php

declare(strict_types=1);

namespace App\Dominios\Impresion\Http\Recursos;

use App\Dominios\Impresion\Modelos\RecursoTicket;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Logotipo/fondo de ticket (sin rutas de almacenamiento).
 *
 * @mixin RecursoTicket
 */
final class RecursoArchivoTicket extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var RecursoTicket $r */
        $r = $this->resource;

        return [
            'uuid' => $r->uuid,
            'nombre' => $r->nombre,
            'tipo' => $r->tipo->value,
            'ancho_papel' => $r->ancho_papel,
            'mime' => $r->mime,
            'tamano_bytes' => $r->tamano_bytes,
            'original' => ['ancho' => $r->ancho_original, 'alto' => $r->alto_original, 'sha256' => $r->sha256_original],
            'raster' => ['ancho' => $r->ancho_px, 'alto' => $r->alto_px, 'sha256' => $r->sha256_raster, 'intensidad' => $r->intensidad],
            'eliminado' => $r->eliminado_en !== null,
            'creado_en' => $r->created_at?->toIso8601String(),
        ];
    }
}
