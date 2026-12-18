<?php

declare(strict_types=1);

namespace App\Dominios\Revisiones\Servicios;

use App\Dominios\Revisiones\Modelos\CasoRevision;
use App\Dominios\Revisiones\Permisos;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * A quién avisar de un caso (asignación organizacional VIGENTE de Seguridad cuyo rol tiene el permiso):
 *  - supervisores (nivel 1): el asignado, o quien tiene revisiones.caso.resolver en la sucursal del caso
 *    (nivel sucursal o nodo de esa sucursal).
 *  - gerentes (nivel 2): quien tiene revisiones.escalamiento.recibir en un nivel que cubre la sucursal
 *    (sucursal, zona, región o empresa) más el responsable de la sucursal.
 * Nunca se incluye a quien generó la operación ni a usuarios bloqueados.
 */
final class DestinatariosCasos
{
    /** @return list<int> */
    public function supervisores(CasoRevision $caso): array
    {
        $excluidos = $caso->excluidosDeResolver();
        if ($caso->asignado_a !== null && ! in_array($caso->asignado_a, $excluidos, true)) {
            return [$caso->asignado_a];
        }

        return $this->supervisoresDeSucursal($caso->empresa_id, $caso->sucursal_id, $excluidos);
    }

    /**
     * @param  list<int>  $excluidos
     * @return list<int>
     */
    public function supervisoresDeSucursal(int $empresaId, ?int $sucursalId, array $excluidos = []): array
    {
        if ($sucursalId === null) {
            return $this->conPermiso($empresaId, Permisos::CASO_RESOLVER, $excluidos, fn (Builder $q) => $q->where('a.nivel', 'empresa'));
        }

        return $this->conPermiso($empresaId, Permisos::CASO_RESOLVER, $excluidos, fn (Builder $q) => $q
            ->where(fn ($s) => $s->where('a.nivel', 'sucursal')->where('a.sucursal_id', $sucursalId))
            ->orWhere(fn ($s) => $s->where('a.nivel', 'nodo')->whereIn('a.nodo_operativo_id', fn ($n) => $n->select('id')->from('nodos_operativos')->where('sucursal_id', $sucursalId))));
    }

    /** @return list<int> */
    public function gerentes(CasoRevision $caso): array
    {
        $excluidos = $caso->excluidosDeResolver();
        $s = $caso->sucursal_id === null ? null : DB::table('sucursales')->where('id', $caso->sucursal_id)->first(['id', 'zona_id', 'region_id', 'responsable_usuario_id']);

        $ids = $this->conPermiso($caso->empresa_id, Permisos::ESCALAMIENTO_RECIBIR, $excluidos, function (Builder $q) use ($s): void {
            $q->where('a.nivel', 'empresa');
            if ($s !== null) {
                $q->orWhere(fn ($w) => $w->where('a.nivel', 'sucursal')->where('a.sucursal_id', $s->id));
                if ($s->zona_id !== null) {
                    $q->orWhere(fn ($w) => $w->where('a.nivel', 'zona')->where('a.zona_id', $s->zona_id));
                }
                if ($s->region_id !== null) {
                    $q->orWhere(fn ($w) => $w->where('a.nivel', 'region')->where('a.region_id', $s->region_id));
                }
            }
        });

        $responsable = $s?->responsable_usuario_id;
        if ($responsable !== null && ! in_array((int) $responsable, $excluidos, true)
            && DB::table('users')->where('id', $responsable)->whereNull('bloqueado_en')->exists()) {
            $ids[] = (int) $responsable;
        }

        return array_values(array_unique($ids));
    }

    /**
     * @param  list<int>  $excluidos
     * @param  callable(Builder): mixed  $niveles
     * @return list<int>
     */
    private function conPermiso(int $empresaId, string $permiso, array $excluidos, callable $niveles): array
    {
        $ahora = CarbonImmutable::now();

        $ids = DB::table('asignaciones_organizacionales as a')
            ->join('role_has_permissions as rp', 'rp.role_id', '=', 'a.role_id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->join('users as u', 'u.id', '=', 'a.usuario_id')
            ->where('a.empresa_id', $empresaId)
            ->where('a.activa', true)
            ->where('a.vigente_desde', '<=', $ahora)
            ->where(fn ($q) => $q->whereNull('a.vigente_hasta')->orWhere('a.vigente_hasta', '>', $ahora))
            ->where('p.name', $permiso)
            ->where(fn (Builder $q) => $niveles($q))
            ->whereNull('u.bloqueado_en')
            ->when($excluidos !== [], fn ($q) => $q->whereNotIn('u.id', $excluidos))
            ->distinct()
            ->orderBy('u.id')
            ->pluck('u.id')
            ->map(fn ($v) => (int) $v)
            ->all();

        return array_values($ids);
    }
}
