<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Http\Controladores;

use App\Dominios\Seguridad\Acciones\AsignarRolUsuario;
use App\Dominios\Seguridad\Acciones\GuardarRol;
use App\Dominios\Seguridad\Excepciones\ExcepcionApi;
use App\Dominios\Seguridad\Modelos\Permiso;
use App\Dominios\Seguridad\Modelos\Rol;
use App\Dominios\Seguridad\Servicios\ServicioTitulares;
use App\Models\User;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Roles por empresa (incluidos personalizados), su asignación a usuarios y el catálogo de permisos.
 * Los roles se identifican por su nombre (único por empresa); nunca por id interno.
 */
final class ControladorRoles
{
    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly Autorizador $autorizador,
        private readonly ServicioTitulares $titulares,
    ) {}

    public function permisos(Request $request): JsonResponse
    {
        $this->autorizador->verificar(self::usuario($request), 'seguridad.permiso.ver');
        $filas = DB::table('permissions')->where('guard_name', Permiso::GUARD)->orderBy('name')
            ->get(['name', 'dominio', 'descripcion', 'sensible', 'por_monto', 'dual']);

        return new JsonResponse(['data' => $filas->map(fn ($p) => [
            'nombre' => $p->name, 'dominio' => $p->dominio, 'descripcion' => $p->descripcion,
            'sensible' => (bool) $p->sensible, 'por_monto' => (bool) $p->por_monto, 'dual' => (bool) $p->dual,
        ])->values()]);
    }

    public function listar(Request $request): JsonResponse
    {
        $this->autorizador->verificar(self::usuario($request), 'seguridad.rol.ver');
        $filas = DB::table('roles as r')
            ->where('r.empresa_id', $this->contexto->idRequerido())->where('r.guard_name', Permiso::GUARD)
            ->orderBy('r.name')
            ->select(['r.name', 'r.descripcion', 'r.es_base'])
            ->selectSub(DB::table('role_has_permissions as rp')->whereColumn('rp.role_id', 'r.id')->selectRaw('count(*)'), 'total_permisos')
            ->get();

        return new JsonResponse(['data' => $filas->map(fn ($r) => [
            'nombre' => $r->name, 'descripcion' => $r->descripcion, 'es_base' => (bool) $r->es_base, 'total_permisos' => (int) $r->total_permisos,
        ])->values()]);
    }

    public function mostrar(Request $request, string $rol): JsonResponse
    {
        $this->autorizador->verificar(self::usuario($request), 'seguridad.rol.ver');

        return new JsonResponse(['data' => $this->recurso($this->rol($rol))]);
    }

    public function crear(Request $request, GuardarRol $accion): JsonResponse
    {
        $datos = $request->validate([
            'nombre' => ['required', 'string', 'max:80'],
            'descripcion' => ['nullable', 'string', 'max:300'],
            'permisos' => ['required', 'array', 'min:1', 'max:2000'],
            'permisos.*' => ['string', 'max:150'],
        ]);

        /** @var list<string> $permisos */
        $permisos = array_values($datos['permisos']);
        $rol = $accion->crear($datos['nombre'], $datos['descripcion'] ?? null, $permisos, self::usuario($request));

        return new JsonResponse(['data' => $this->recurso($rol)], 201);
    }

    public function editar(Request $request, string $rol, GuardarRol $accion): JsonResponse
    {
        $datos = $request->validate([
            'descripcion' => ['sometimes', 'nullable', 'string', 'max:300'],
            'permisos' => ['sometimes', 'array', 'min:1', 'max:2000'],
            'permisos.*' => ['string', 'max:150'],
        ]);

        /** @var list<string>|null $permisos */
        $permisos = isset($datos['permisos']) ? array_values($datos['permisos']) : null;
        $modelo = $accion->editar($this->rol($rol), $datos['descripcion'] ?? null, $permisos, self::usuario($request));

        return new JsonResponse(['data' => $this->recurso($modelo)]);
    }

    public function eliminar(Request $request, string $rol, GuardarRol $accion): JsonResponse
    {
        $accion->eliminar($this->rol($rol), self::usuario($request));

        return new JsonResponse(null, 204);
    }

    public function rolesUsuario(Request $request, string $usuario): JsonResponse
    {
        $titular = $this->titulares->resolver($usuario);
        $this->titulares->verificar(self::usuario($request), $titular, 'seguridad.rol.ver');

        $nombres = DB::table('model_has_roles as mr')->join('roles as r', 'r.id', '=', 'mr.role_id')
            ->where('mr.model_type', $titular->getMorphClass())->where('mr.model_id', $titular->id)
            ->where('mr.empresa_id', $this->contexto->idRequerido())->orderBy('r.name')->pluck('r.name');

        return new JsonResponse(['data' => $nombres->values()]);
    }

    public function asignar(Request $request, string $usuario, AsignarRolUsuario $accion): JsonResponse
    {
        $datos = $request->validate(['rol' => ['required', 'string', 'max:80']]);
        $titular = $this->titulares->resolver($usuario);
        $nuevo = $accion->asignar($titular, $this->rol($datos['rol']), self::usuario($request));

        return new JsonResponse(['data' => ['usuario_uuid' => $titular->uuid, 'rol' => $datos['rol'], 'asignado' => $nuevo]], $nuevo ? 201 : 200);
    }

    public function retirar(Request $request, string $usuario, string $rol, AsignarRolUsuario $accion): JsonResponse
    {
        $accion->retirar($this->titulares->resolver($usuario), $this->rol($rol), self::usuario($request));

        return new JsonResponse(null, 204);
    }

    private function rol(string $nombre): Rol
    {
        /** @var Rol|null $rol */
        $rol = Rol::query()->where('empresa_id', $this->contexto->idRequerido())->where('name', $nombre)->where('guard_name', Permiso::GUARD)->first();

        if ($rol === null) {
            throw new ExcepcionApi(404, 'rol_no_encontrado', 'El rol no existe.');
        }

        return $rol;
    }

    /**
     * @return array<string, mixed>
     */
    private function recurso(Rol $rol): array
    {
        return [
            'nombre' => $rol->name,
            'descripcion' => $rol->descripcion,
            'es_base' => (bool) $rol->es_base,
            'permisos' => $this->titulares->permisosDeRol($rol->id),
        ];
    }

    private static function usuario(Request $request): User
    {
        /** @var User $usuario */
        $usuario = $request->user();

        return $usuario;
    }
}
