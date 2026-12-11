<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Http\Controladores;

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Dominios\Seguridad\Http\Recursos\RecursoEmpresaResumen;
use App\Dominios\Seguridad\Servicios\AccesoEmpresas;
use App\Dominios\Seguridad\Servicios\AutorizadorCoreLana;
use App\Models\User;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * GET /api/v1/yo — perfil, empresa activa, empresas accesibles, roles, permisos efectivos y asignaciones.
 */
final class ControladorPerfil
{
    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly AccesoEmpresas $acceso,
        private readonly AutorizadorCoreLana $autorizador,
    ) {}

    public function mostrar(Request $request): JsonResponse
    {
        /** @var User $usuario */
        $usuario = $request->user();
        $empresaId = $this->contexto->idRequerido();
        $empresas = $this->acceso->empresas($usuario);
        $token = $usuario->currentAccessToken();
        $dispositivoId = $token instanceof PersonalAccessToken ? $token->getAttribute('dispositivo_id') : null;

        $roles = DB::table('model_has_roles as mr')->join('roles as r', 'r.id', '=', 'mr.role_id')
            ->where('mr.model_type', $usuario->getMorphClass())->where('mr.model_id', $usuario->id)->where('mr.empresa_id', $empresaId)
            ->orderBy('r.name')->pluck('r.name');

        $asignaciones = DB::table('asignaciones_organizacionales as a')
            ->leftJoin('roles as r', 'r.id', '=', 'a.role_id')
            ->leftJoin('regiones as rg', 'rg.id', '=', 'a.region_id')
            ->leftJoin('zonas as z', 'z.id', '=', 'a.zona_id')
            ->leftJoin('sucursales as s', 's.id', '=', 'a.sucursal_id')
            ->leftJoin('nodos_operativos as n', 'n.id', '=', 'a.nodo_operativo_id')
            ->where('a.empresa_id', $empresaId)->where('a.usuario_id', $usuario->id)->where('a.activa', true)
            ->where('a.vigente_desde', '<=', now())
            ->where(fn ($q) => $q->whereNull('a.vigente_hasta')->orWhere('a.vigente_hasta', '>', now()))
            ->get(['a.uuid', 'a.nivel', 'r.name as rol', 'rg.uuid as region_uuid', 'z.uuid as zona_uuid', 's.uuid as sucursal_uuid', 'n.uuid as nodo_uuid', 'a.vigente_hasta']);

        $activa = $empresas->firstWhere('id', $empresaId) ?? Empresa::query()->findOrFail($empresaId);

        return new JsonResponse(['data' => [
            'uuid' => $usuario->uuid,
            'nombre' => $usuario->name,
            'correo' => $usuario->email,
            'es_superadministrador' => $usuario->esSuperadministrador(),
            'empresa_activa' => (new RecursoEmpresaResumen($activa))->resolve(),
            'empresas' => RecursoEmpresaResumen::collection($empresas)->resolve(),
            'roles' => $roles->values(),
            'permisos' => $this->autorizador->permisosEfectivos($usuario, $empresaId),
            'asignaciones' => $asignaciones->map(fn ($a) => [
                'uuid' => $a->uuid,
                'nivel' => $a->nivel,
                'rol' => $a->rol,
                'region_uuid' => $a->region_uuid,
                'zona_uuid' => $a->zona_uuid,
                'sucursal_uuid' => $a->sucursal_uuid,
                'nodo_uuid' => $a->nodo_uuid,
                'vigente_hasta' => $a->vigente_hasta === null ? null : now()->parse((string) $a->vigente_hasta)->toIso8601String(),
            ])->values(),
            'dispositivo_uuid' => $dispositivoId === null ? null : DB::table('dispositivos')->where('id', $dispositivoId)->value('uuid'),
        ]]);
    }
}
