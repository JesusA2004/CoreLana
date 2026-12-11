<?php

declare(strict_types=1);

namespace App\Dominios\Impresion\Servicios;

use App\Dominios\Impresion\Modelos\RecursoTicket;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Lee los raster PBM de los recursos (de la empresa en contexto) para la vista previa y el
 * paquete offline. Incluye recursos dados de baja: las versiones publicadas los siguen citando.
 */
final class RecursosRaster
{
    /**
     * @param  list<string>  $uuids
     * @return array<string, array{ancho: int, alto: int, sha256: string, pbm_base64: string}>
     */
    public function cargar(array $uuids): array
    {
        if ($uuids === []) {
            return [];
        }
        $salida = [];
        foreach (RecursoTicket::query()->whereIn('uuid', $uuids)->orderBy('id')->get() as $recurso) {
            $bytes = Storage::disk($recurso->disco)->get($recurso->ruta_raster);
            if ($bytes === null || ! hash_equals($recurso->sha256_raster, hash('sha256', $bytes))) {
                throw new RuntimeException("El raster del recurso {$recurso->uuid} no existe o no coincide con su SHA-256.");
            }
            $salida[$recurso->uuid] = [
                'ancho' => $recurso->ancho_px,
                'alto' => $recurso->alto_px,
                'sha256' => $recurso->sha256_raster,
                'pbm_base64' => base64_encode($bytes),
            ];
        }

        return $salida;
    }
}
