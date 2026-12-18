<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Http\Controladores;

use App\Dominios\Seguridad\Datos\AlcanceUsuario;
use App\Dominios\Seguridad\Servicios\AutorizadorCoreLana;
use App\Models\User;
use App\Nucleo\Api\Paginacion\PaginaCursor;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Directorio de usuarios de la empresa (para asignar casos, elegir gestor/coordinadora y mostrar
 * nombres): `GET /api/v1/seguridad/usuarios`, permiso `seguridad.usuario.ver`.
 *
 * Solo usuarios con una asignación vigente en la empresa dentro del alcance del actor para ese
 * permiso. Filtros: `q` (nombre), `permiso` (rol de la asignación otorga ese permiso), `sucursal`
 * (uuid: asignaciones que cubren esa sucursal, incluida la de nivel empresa/zona/región), `rol`.
 * Respuesta: uuid, nombre, roles, sucursales y si tiene alcance de empresa; nunca correo ni id interno.
 * Paginación por cursor estándar.
 */
final class ControladorDirectorioUsuarios
{
    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly AutorizadorCoreLana $autorizador,
    ) {}

    public function listar(Request $request): JsonResponse
    {
        /** @var User $actor */
        $actor = $request->user();
        $this->autorizador->verificar($actor, 'seguridad.usuario.ver');
        $f = $request->validate([
            'q' => ['sometimes', 'string', 'min:2', 'max:100'],
            'permiso' => ['sometimes', 'string', 'max:120', 'regex:/^[a-z_]+\.[a-z_]+\.[a-z_]+$/'],
            'rol' => ['sometimes', 'string', 'max:80'],
            'sucursal' => ['sometimes', 'uuid'],
            'por_pagina' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $empresaId = $this->contexto->idRequerido();
        $alcance = $this->autorizador->alcance($actor, 'seguridad.usuario.ver', $empresaId);
        $sucursal = isset($f['sucursal'])
            ? DB::table('sucursales as s')->leftJoin('zonas as z', 'z.id', '=', 's.zona_id')->where('s.empresa_id', $empresaId)
                ->where('s.uuid', $f['sucursal'])->first(['s.id', 's.zona_id', DB::raw('COALESCE(s.region_id, z.region_id) AS region_id')])
            : null;
        $ahora = CarbonImmutable::now();

        $pagina = User::query()->whereNull('bloqueado_en')
            ->whereExists(function (Builder $a) use ($empresaId, $alcance, $f, $sucursal, $ahora): void {
                $a->selectRaw('1')->from('asignaciones_organizacionales as a')->whereColumn('a.usuario_id', 'users.id')
                    ->where('a.empresa_id', $empresaId)->where('a.activa', true)->whereNull('a.revocada_en')
                    ->where('a.vigente_desde', '<=', $ahora)->where(fn ($w) => $w->whereNull('a.vigente_hasta')->orWhere('a.vigente_hasta', '>', $ahora));
                self::dentroDeAlcance($a, $alcance);
                if (isset($f['permiso'])) {
                    $a->whereIn('a.role_id', fn ($r) => $r->select('rp.role_id')->from('role_has_permissions as rp')
                        ->join('permissions as p', 'p.id', '=', 'rp.permission_id')->where('p.name', $f['permiso']));
                }
                if (isset($f['rol'])) {
                    $a->whereIn('a.role_id', fn ($r) => $r->select('id')->from('roles')->where('name', $f['rol']));
                }
                if (isset($f['sucursal'])) {
                    $a->where(function ($w) use ($sucursal): void {
                        $w->where('a.nivel', 'empresa')->orWhere('a.sucursal_id', $sucursal->id ?? 0);
                        if ($sucursal?->zona_id !== null) {
                            $w->orWhere(fn ($z) => $z->where('a.nivel', 'zona')->where('a.zona_id', $sucursal->zona_id));
                        }
                        if ($sucursal?->region_id !== null) {
                            $w->orWhere(fn ($z) => $z->where('a.nivel', 'region')->where('a.region_id', $sucursal->region_id));
                        }
                    });
                }
            })
            ->when(isset($f['q']), fn ($q) => $q->where('name', 'ilike', '%'.addcslashes((string) $f['q'], '%_\\').'%'))
            ->orderBy('name')->orderBy('id')
            ->cursorPaginate((int) ($f['por_pagina'] ?? 25), ['id', 'uuid', 'name']);

        $ids = collect($pagina->items())->pluck('id')->all();
        $asignaciones = DB::table('asignaciones_organizacionales as a')
            ->leftJoin('roles as r', 'r.id', '=', 'a.role_id')->leftJoin('sucursales as s', 's.id', '=', 'a.sucursal_id')
            ->where('a.empresa_id', $empresaId)->whereIn('a.usuario_id', $ids === [] ? [0] : $ids)
            ->where('a.activa', true)->whereNull('a.revocada_en')
            ->where(fn ($w) => $w->whereNull('a.vigente_hasta')->orWhere('a.vigente_hasta', '>', $ahora))
            ->get(['a.usuario_id', 'a.nivel', 'r.name as rol', 's.uuid as sucursal_uuid', 's.nombre as sucursal_nombre'])
            ->groupBy('usuario_id');

        $datos = array_map(function (User $u) use ($asignaciones): array {
            $suyas = $asignaciones->get($u->id, collect());

            return [
                'uuid' => $u->uuid,
                'nombre' => $u->name,
                'roles' => $suyas->pluck('rol')->filter()->unique()->sort()->values()->all(),
                'sucursales' => $suyas->whereNotNull('sucursal_uuid')->unique('sucursal_uuid')
                    ->map(fn ($a) => ['uuid' => $a->sucursal_uuid, 'nombre' => $a->sucursal_nombre])->values()->all(),
                'alcance_empresa' => $suyas->contains(fn ($a) => $a->nivel === 'empresa'),
            ];
        }, $pagina->items());

        return new JsonResponse(PaginaCursor::respuesta($pagina, $datos));
    }

    private static function dentroDeAlcance(Builder $a, AlcanceUsuario $alcance): void
    {
        if ($alcance->total) {
            return;
        }
        $a->where(fn ($w) => $w
            ->whereIn('a.region_id', $alcance->regiones ?: [0])->orWhereIn('a.zona_id', $alcance->zonas ?: [0])
            ->orWhereIn('a.sucursal_id', $alcance->sucursales ?: [0])->orWhereIn('a.nodo_operativo_id', $alcance->nodos ?: [0])
            ->orWhereIn('a.caja_id', $alcance->cajas ?: [0]));
    }
}
