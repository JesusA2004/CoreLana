<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Servicios;

use App\Dominios\Sincronizacion\Permisos;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A quién alertar de una operación en revisión: usuarios con asignación organizacional VIGENTE (Seguridad) en la
 * sucursal de la operación (nivel sucursal o nodo de esa sucursal) cuyo rol tiene sincronizacion.revision.resolver.
 * Se excluyen el propio gestor y los usuarios bloqueados. Sin nadie, el responsable de la sucursal.
 */
final class DestinatariosRevision
{
    /**
     * @return list<string> uuids de usuarios
     */
    public function supervisores(int $empresaId, ?int $sucursalId, int $gestorId): array
    {
        if ($sucursalId === null) {
            return [];
        }

        $ahora = CarbonImmutable::now();

        $uuids = DB::table('asignaciones_organizacionales as a')
            ->join('role_has_permissions as rp', 'rp.role_id', '=', 'a.role_id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->join('users as u', 'u.id', '=', 'a.usuario_id')
            ->leftJoin('nodos_operativos as n', 'n.id', '=', 'a.nodo_operativo_id')
            ->where('a.empresa_id', $empresaId)
            ->where('a.activa', true)
            ->where('a.vigente_desde', '<=', $ahora)
            ->where(fn ($q) => $q->whereNull('a.vigente_hasta')->orWhere('a.vigente_hasta', '>', $ahora))
            ->where('p.name', Permisos::REVISION_RESOLVER)
            ->where(fn ($q) => $q->where(fn ($s) => $s->where('a.nivel', 'sucursal')->where('a.sucursal_id', $sucursalId))
                ->orWhere(fn ($s) => $s->where('a.nivel', 'nodo')->where('n.sucursal_id', $sucursalId)))
            ->whereNull('u.bloqueado_en')
            ->where('u.id', '<>', $gestorId)
            ->distinct()
            ->orderBy('u.uuid')
            ->pluck('u.uuid')
            ->map(fn ($v) => (string) $v)
            ->all();

        if ($uuids !== []) {
            return array_values($uuids);
        }

        $responsable = DB::table('sucursales as s')->join('users as u', 'u.id', '=', 's.responsable_usuario_id')
            ->where('s.id', $sucursalId)->whereNull('u.bloqueado_en')->where('u.id', '<>', $gestorId)->value('u.uuid');

        return $responsable === null ? [] : [(string) $responsable];
    }
}
