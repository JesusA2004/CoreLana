<?php

declare(strict_types=1);

namespace App\Dominios\Impresion\Servicios;

use App\Dominios\Impresion\Enums\EstadoPlantilla;
use App\Dominios\Impresion\Enums\TipoComprobante;
use App\Dominios\Impresion\Modelos\PlantillaTicket;
use App\Dominios\Impresion\Modelos\VersionPlantillaTicket;
use Carbon\CarbonImmutable;

/**
 * Resuelve la versión vigente para un tipo de comprobante: primero la variante publicada
 * de la sucursal, si no la de la empresa. Dentro de la plantilla, la versión más alta con
 * vigente_desde ≤ momento (una versión programada a futuro aún no aplica).
 */
final class ResolutorPlantilla
{
    public function vigente(TipoComprobante $tipo, ?int $sucursalId, ?CarbonImmutable $momento = null): ?VersionPlantillaTicket
    {
        $momento ??= CarbonImmutable::now();
        $candidatas = $sucursalId === null ? [null] : [$sucursalId, null];

        foreach ($candidatas as $sucursal) {
            /** @var PlantillaTicket|null $plantilla */
            $plantilla = PlantillaTicket::query()
                ->where('tipo_comprobante', $tipo->value)
                ->where('estado', EstadoPlantilla::Publicada->value)
                ->when($sucursal === null, fn ($q) => $q->whereNull('sucursal_id'), fn ($q) => $q->where('sucursal_id', $sucursal))
                ->first();
            if ($plantilla === null) {
                continue;
            }
            /** @var VersionPlantillaTicket|null $version */
            $version = VersionPlantillaTicket::query()
                ->where('plantilla_id', $plantilla->id)
                ->where('vigente_desde', '<=', $momento)
                ->orderByDesc('version')
                ->first();
            if ($version !== null) {
                $version->setRelation('plantilla', $plantilla);

                return $version;
            }
        }

        return null;
    }
}
