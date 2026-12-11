<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Servicios;

use App\Dominios\Cobranza\Permisos;
use App\Dominios\Creditos\Enums\RolAsignacionCartera;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * A quién avisar de una alerta de cobranza.
 *
 *  - gestor: titular vigente del crédito (asignaciones_cartera) y, si hay, el volante con tarea vigente.
 *  - supervisores: usuarios con asignación organizacional VIGENTE que cubre la sucursal del crédito (nivel
 *    sucursal, nodo de la sucursal, zona o región de la sucursal) cuyo rol tiene `cobranza.alerta.recibir`.
 *    Sin ninguno: el responsable de la sucursal. Se excluyen usuarios bloqueados y el propio gestor.
 */
final class DestinatariosCobranza
{
    /** @return list<int> */
    public function gestoresDe(int $creditoId): array
    {
        $ahora = CarbonImmutable::now();
        $ids = DB::table('asignaciones_cartera')->where('credito_id', $creditoId)
            ->where('rol', RolAsignacionCartera::Titular->value)->whereNull('vigente_hasta')->pluck('usuario_id')->all();
        $volantes = DB::table('asignaciones_tarea_cobranza')->where('credito_id', $creditoId)->where('estado', 'vigente')
            ->where('desde', '<=', $ahora)->where('hasta', '>', $ahora)->pluck('volante_id')->all();

        return array_values(array_unique(array_map('intval', [...$ids, ...$volantes])));
    }

    /**
     * @param  list<int>  $excluir
     * @return list<int>
     */
    public function supervisoresDe(int $empresaId, int $sucursalId, array $excluir = []): array
    {
        $ahora = CarbonImmutable::now();
        $sucursal = DB::table('sucursales')->where('empresa_id', $empresaId)->where('id', $sucursalId)->first(['id', 'zona_id', 'responsable_usuario_id']);
        if ($sucursal === null) {
            return [];
        }
        $regionId = $sucursal->zona_id !== null ? DB::table('zonas')->where('id', $sucursal->zona_id)->value('region_id') : null;

        $ids = DB::table('asignaciones_organizacionales as a')
            ->join('role_has_permissions as rp', 'rp.role_id', '=', 'a.role_id')
            ->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->join('users as u', 'u.id', '=', 'a.usuario_id')
            ->where('a.empresa_id', $empresaId)->where('a.activa', true)
            ->where('a.vigente_desde', '<=', $ahora)
            ->where(fn ($q) => $q->whereNull('a.vigente_hasta')->orWhere('a.vigente_hasta', '>', $ahora))
            ->where('p.name', Permisos::ALERTA_RECIBIR)
            ->where(function ($q) use ($sucursalId, $sucursal, $regionId): void {
                $q->where(fn ($s) => $s->where('a.nivel', 'sucursal')->where('a.sucursal_id', $sucursalId))
                    ->orWhere(fn ($n) => $n->where('a.nivel', 'nodo')->whereIn('a.nodo_operativo_id', fn ($s) => $s->select('id')->from('nodos_operativos')->where('sucursal_id', $sucursalId)));
                if ($sucursal->zona_id !== null) {
                    $q->orWhere(fn ($z) => $z->where('a.nivel', 'zona')->where('a.zona_id', $sucursal->zona_id));
                }
                if ($regionId !== null) {
                    $q->orWhere(fn ($r) => $r->where('a.nivel', 'region')->where('a.region_id', $regionId));
                }
            })
            ->whereNull('u.bloqueado_en')
            ->when($excluir !== [], fn ($q) => $q->whereNotIn('u.id', $excluir))
            ->distinct()->orderBy('u.id')->pluck('u.id')->map(fn ($v) => (int) $v)->all();

        if ($ids === [] && $sucursal->responsable_usuario_id !== null && ! in_array((int) $sucursal->responsable_usuario_id, $excluir, true)) {
            $ids = [(int) $sucursal->responsable_usuario_id];
        }

        return array_values($ids);
    }

    /**
     * @param  list<int>  $ids
     * @return list<string>
     */
    public static function uuids(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return array_values(DB::table('users')->whereIn('id', $ids)->orderBy('id')->pluck('uuid')->map(fn ($v) => (string) $v)->all());
    }
}
