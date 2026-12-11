<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Acciones;

use App\Dominios\Organizacion\Enums\EstadoOperativoNodo;
use App\Dominios\Organizacion\Enums\EstadoUnidad;
use App\Dominios\Organizacion\Modelos\Region;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Organizacion\Modelos\Zona;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Desactiva o reactiva una región, zona o sucursal. No se puede desactivar una unidad
 * con unidades hijas activas (zonas/sucursales/nodos).
 */
final class CambiarEstadoUnidad
{
    public function __construct(private readonly Auditoria $auditoria) {}

    public function ejecutar(Region|Zona|Sucursal $unidad, EstadoUnidad $estado, ?string $motivo = null): Region|Zona|Sucursal
    {
        return DB::transaction(function () use ($unidad, $estado, $motivo): Region|Zona|Sucursal {
            $unidad = $unidad->newQuery()->whereKey($unidad->getKey())->lockForUpdate()->firstOrFail();
            /** @var Region|Zona|Sucursal $unidad */
            $anterior = $unidad->estado;

            if ($anterior === $estado) {
                return $unidad;
            }

            if ($estado === EstadoUnidad::Inactiva && $this->tieneHijasActivas($unidad)) {
                throw new HttpException(422, 'No se puede desactivar: tiene unidades dependientes activas.');
            }

            $unidad->estado = $estado;
            $unidad->save();

            $tipo = match (true) {
                $unidad instanceof Region => 'region',
                $unidad instanceof Zona => 'zona',
                default => 'sucursal',
            };

            $this->auditoria->registrar("organizacion.{$tipo}.estado_cambiado", $unidad, ['estado' => $anterior->value], ['estado' => $estado->value], ['motivo' => $motivo]);

            return $unidad;
        });
    }

    private function tieneHijasActivas(Region|Zona|Sucursal $unidad): bool
    {
        return match (true) {
            $unidad instanceof Region => Zona::query()->where('region_id', $unidad->id)->where('estado', EstadoUnidad::Activa->value)->exists()
                || Sucursal::query()->where('region_id', $unidad->id)->where('estado', EstadoUnidad::Activa->value)->exists(),
            $unidad instanceof Zona => Sucursal::query()->where('zona_id', $unidad->id)->where('estado', EstadoUnidad::Activa->value)->exists(),
            default => DB::table('nodos_operativos')->where('sucursal_id', $unidad->id)
                ->whereIn('estado_operativo', [EstadoOperativoNodo::Activo->value, EstadoOperativoNodo::Suspendido->value])->exists(),
        };
    }
}
