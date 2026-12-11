<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Proveedores;

use App\Dominios\Organizacion\Modelos\Dispositivo;
use App\Dominios\Productos\Enums\EstadoProducto;
use App\Dominios\Productos\Enums\EstadoVersion;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Sección "productos": productos activos con su versión vigente publicada, resumidos (montos y plazos
 * permitidos, frecuencias). Para mostrar en campo; nunca para calcular (el backend es la autoridad).
 *
 * Clave: "producto:<uuid>".
 */
final class ProveedorProductos extends ProveedorPorInstantanea
{
    public function seccion(): string
    {
        return 'productos';
    }

    protected function instantanea(User $usuario, Dispositivo $dispositivo, CarbonImmutable $instante): iterable
    {
        $productos = ProductoCrediticio::query()
            ->with('versionVigente')
            ->where('estado', EstadoProducto::Activo->value)
            ->whereNotNull('version_vigente_id')
            ->orderBy('clave')
            ->get();

        foreach ($productos as $p) {
            $v = $p->versionVigente;
            if ($v === null || $v->estado !== EstadoVersion::Publicada) {
                continue;
            }
            if ($v->vigente_hasta !== null && $v->vigente_hasta->lessThanOrEqualTo($instante)) {
                continue;
            }

            yield 'producto:'.$p->uuid => [
                'uuid' => $p->uuid,
                'clave' => $p->clave,
                'nombre' => $p->nombre,
                'tipo' => $p->tipo->value,
                'version_uuid' => $v->uuid,
                'numero_version' => $v->numero_version,
                'moneda' => $v->moneda,
                'monto_minimo' => $v->monto_minimo === null ? null : (string) $v->monto_minimo,
                'monto_maximo' => $v->monto_maximo === null ? null : (string) $v->monto_maximo,
                'plazo_minimo' => $v->plazo_minimo,
                'plazo_maximo' => $v->plazo_maximo,
                'frecuencias' => $v->frecuencias,
            ];
        }
    }
}
