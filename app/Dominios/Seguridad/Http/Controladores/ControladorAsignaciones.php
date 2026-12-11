<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Http\Controladores;

use App\Dominios\Organizacion\Modelos\NodoOperativo;
use App\Dominios\Organizacion\Modelos\Region;
use App\Dominios\Organizacion\Modelos\Sucursal;
use App\Dominios\Organizacion\Modelos\Zona;
use App\Dominios\Seguridad\Acciones\AsignarUsuarioOrganizacion;
use App\Dominios\Seguridad\Acciones\RevocarAsignacion;
use App\Dominios\Seguridad\Enums\NivelAmbito;
use App\Dominios\Seguridad\Excepciones\AutorizacionDenegada;
use App\Dominios\Seguridad\Excepciones\ExcepcionApi;
use App\Dominios\Seguridad\Modelos\AsignacionOrganizacional;
use App\Dominios\Seguridad\Modelos\Permiso;
use App\Dominios\Seguridad\Modelos\Rol;
use App\Dominios\Seguridad\Servicios\AutorizadorCoreLana;
use App\Dominios\Seguridad\Servicios\ServicioTitulares;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Asignaciones organizacionales (dónde opera un usuario y con qué rol): listar (filtrado por el
 * alcance del actor), crear, cambiar vigencia y revocar. Anti-escalamiento y último administrador.
 */
final class ControladorAsignaciones
{
    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly AutorizadorCoreLana $autorizador,
        private readonly ServicioTitulares $titulares,
        private readonly Auditoria $auditoria,
    ) {}

    public function listar(Request $request): JsonResponse
    {
        $actor = self::usuario($request);
        $this->autorizador->verificar($actor, 'seguridad.asignacion.ver');
        $filtros = $request->validate([
            'usuario' => ['sometimes', 'uuid'],
            'solo_vigentes' => ['sometimes', 'boolean'],
            'por_pagina' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $alcance = $this->autorizador->alcance($actor, 'seguridad.asignacion.ver');

        $pagina = DB::table('asignaciones_organizacionales as a')
            ->join('users as u', 'u.id', '=', 'a.usuario_id')
            ->leftJoin('roles as r', 'r.id', '=', 'a.role_id')
            ->leftJoin('regiones as rg', 'rg.id', '=', 'a.region_id')
            ->leftJoin('zonas as z', 'z.id', '=', 'a.zona_id')
            ->leftJoin('sucursales as s', 's.id', '=', 'a.sucursal_id')
            ->leftJoin('nodos_operativos as n', 'n.id', '=', 'a.nodo_operativo_id')
            ->where('a.empresa_id', $this->contexto->idRequerido())
            ->when(isset($filtros['usuario']), fn ($q) => $q->where('u.uuid', $filtros['usuario']))
            ->when((bool) ($filtros['solo_vigentes'] ?? false), fn ($q) => $q->where('a.activa', true)
                ->where(fn ($w) => $w->whereNull('a.vigente_hasta')->orWhere('a.vigente_hasta', '>', now())))
            ->when(! $alcance->total, fn ($q) => $q->where(fn ($w) => $w
                ->whereIn('a.region_id', $alcance->regiones ?: [0])->orWhereIn('a.zona_id', $alcance->zonas ?: [0])
                ->orWhereIn('a.sucursal_id', $alcance->sucursales ?: [0])->orWhereIn('a.nodo_operativo_id', $alcance->nodos ?: [0])
                ->orWhereIn('a.caja_id', $alcance->cajas ?: [0])))
            ->orderByDesc('a.id')
            ->select(['a.id', 'a.uuid', 'a.nivel', 'a.activa', 'a.vigente_desde', 'a.vigente_hasta', 'a.revocada_en', 'a.caja_id', 'u.uuid as usuario_uuid',
                'u.name as usuario_nombre', 'r.name as rol', 'rg.uuid as region_uuid', 'z.uuid as zona_uuid', 's.uuid as sucursal_uuid', 'n.uuid as nodo_uuid'])
            ->cursorPaginate((int) ($filtros['por_pagina'] ?? 25));

        $cajas = DB::table('cajas')->whereIn('id', collect($pagina->items())->pluck('caja_id')->filter()->all())->pluck('uuid', 'id');

        return new JsonResponse([
            'data' => array_map(fn ($a) => [
                'uuid' => $a->uuid, 'nivel' => $a->nivel, 'activa' => (bool) $a->activa,
                'usuario' => ['uuid' => $a->usuario_uuid, 'nombre' => $a->usuario_nombre], 'rol' => $a->rol,
                'region_uuid' => $a->region_uuid, 'zona_uuid' => $a->zona_uuid, 'sucursal_uuid' => $a->sucursal_uuid,
                'nodo_uuid' => $a->nodo_uuid, 'caja_uuid' => $a->caja_id === null ? null : $cajas[$a->caja_id] ?? null,
                'vigente_desde' => self::fecha($a->vigente_desde), 'vigente_hasta' => self::fecha($a->vigente_hasta), 'revocada_en' => self::fecha($a->revocada_en),
            ], $pagina->items()),
            'meta' => ['por_pagina' => $pagina->perPage(), 'siguiente_cursor' => $pagina->nextCursor()?->encode()],
        ]);
    }

    public function crear(Request $request, AsignarUsuarioOrganizacion $accion): JsonResponse
    {
        $actor = self::usuario($request);
        $datos = $request->validate([
            'usuario' => ['required', 'uuid'],
            'nivel' => ['required', Rule::enum(NivelAmbito::class)],
            'unidad' => ['required_unless:nivel,empresa', 'nullable', 'uuid'],
            'rol' => ['sometimes', 'nullable', 'string', 'max:80'],
            'vigente_desde' => ['sometimes', 'nullable', 'date'],
            'vigente_hasta' => ['sometimes', 'nullable', 'date', 'after:now'],
        ]);
        $titular = $this->titulares->resolver($datos['usuario']);

        if ($titular->id === $actor->id) {
            throw new AutorizacionDenegada('segregacion_funciones', 'Nadie puede asignarse ámbitos a sí mismo.');
        }

        if ($titular->esSuperadministrador() && ! $actor->esSuperadministrador()) {
            throw new AutorizacionDenegada('titular_protegido', 'No puede administrar a un superadministrador de plataforma.');
        }

        if (DB::table('users')->where('id', $titular->id)->value('dado_de_baja_en') !== null) {
            throw new ExcepcionApi(409, 'usuario_dado_de_baja', 'El usuario está dado de baja; reactívelo primero.');
        }

        $rol = null;

        if (! empty($datos['rol'])) {
            $rol = Rol::query()->where('empresa_id', $this->contexto->idRequerido())->where('name', $datos['rol'])->where('guard_name', Permiso::GUARD)->first();

            if (! $rol instanceof Rol) {
                throw new ExcepcionApi(404, 'rol_no_encontrado', 'El rol no existe.');
            }

            $this->titulares->verificarSinEscalamiento($actor, $this->titulares->permisosDeRol($rol->id));
        }

        $nivel = NivelAmbito::from($datos['nivel']);
        $uuid = $datos['unidad'] ?? null;
        $cajaId = null;
        $unidad = match ($nivel) {
            NivelAmbito::Empresa => null,
            NivelAmbito::Region => Region::query()->where('uuid', $uuid)->first() ?? self::noEncontrada(),
            NivelAmbito::Zona => Zona::query()->where('uuid', $uuid)->first() ?? self::noEncontrada(),
            NivelAmbito::Sucursal => Sucursal::query()->where('uuid', $uuid)->first() ?? self::noEncontrada(),
            NivelAmbito::Nodo => NodoOperativo::query()->where('uuid', $uuid)->first() ?? self::noEncontrada(),
            NivelAmbito::Caja => null,
        };

        if ($nivel === NivelAmbito::Caja) {
            $id = DB::table('cajas')->where('empresa_id', $this->contexto->idRequerido())->where('uuid', $uuid)->value('id');
            $cajaId = $id === null ? self::noEncontrada() : (int) $id;
        }

        $asignacion = $accion->ejecutar(
            $titular, $unidad, $rol, $cajaId,
            isset($datos['vigente_desde']) ? CarbonImmutable::parse($datos['vigente_desde']) : null,
            isset($datos['vigente_hasta']) ? CarbonImmutable::parse($datos['vigente_hasta']) : null,
            $actor,
        );

        return new JsonResponse(['data' => ['uuid' => $asignacion->uuid, 'nivel' => $nivel->value, 'rol' => $rol?->name, 'usuario_uuid' => $titular->uuid]], 201);
    }

    public function editar(Request $request, string $asignacion): JsonResponse
    {
        $actor = self::usuario($request);
        $datos = $request->validate(['vigente_hasta' => ['present', 'nullable', 'date', 'after:now']]);
        $modelo = $this->asignacion($asignacion);
        $this->autorizador->verificar($actor, 'seguridad.asignacion.editar', self::ambito($modelo));
        $this->exigirNoPropiaNiProtegida($actor, $modelo);

        DB::transaction(function () use ($modelo, $datos): void {
            $antes = $modelo->vigente_hasta?->toIso8601String();
            $modelo->forceFill(['vigente_hasta' => $datos['vigente_hasta'] === null ? null : CarbonImmutable::parse($datos['vigente_hasta'])])->save();
            $this->auditoria->registrar('seguridad.asignacion.editada', $modelo, ['vigente_hasta' => $antes], ['vigente_hasta' => $modelo->vigente_hasta?->toIso8601String()]);
        });

        return new JsonResponse(['data' => ['uuid' => $modelo->uuid, 'vigente_hasta' => $modelo->vigente_hasta?->toIso8601String()]]);
    }

    public function revocar(Request $request, string $asignacion, RevocarAsignacion $accion): JsonResponse
    {
        $actor = self::usuario($request);
        $modelo = $this->asignacion($asignacion);
        $this->autorizador->verificar($actor, 'seguridad.asignacion.revocar', self::ambito($modelo));
        $this->exigirNoPropiaNiProtegida($actor, $modelo, permitirPropia: true);

        if (! $modelo->activa) {
            throw new ExcepcionApi(409, 'asignacion_revocada', 'La asignación ya está revocada.');
        }

        if ($this->otorgaAdministrador($modelo)) {
            $this->titulares->protegerUltimoAdministrador($modelo->usuario_id, $modelo->empresa_id);
        }

        if ($modelo->role_id !== null) {
            $this->titulares->verificarSinEscalamiento($actor, $this->titulares->permisosDeRol($modelo->role_id));
        }

        $accion->ejecutar($modelo, $actor);

        return new JsonResponse(null, 204);
    }

    private function exigirNoPropiaNiProtegida(User $actor, AsignacionOrganizacional $modelo, bool $permitirPropia = false): void
    {
        if (! $permitirPropia && $modelo->usuario_id === $actor->id) {
            throw new AutorizacionDenegada('segregacion_funciones', 'Nadie puede modificar sus propias asignaciones.');
        }

        $titular = User::query()->findOrFail($modelo->usuario_id);

        if ($titular->esSuperadministrador() && ! $actor->esSuperadministrador()) {
            throw new AutorizacionDenegada('titular_protegido', 'No puede administrar a un superadministrador de plataforma.');
        }
    }

    private function otorgaAdministrador(AsignacionOrganizacional $a): bool
    {
        $rolAdmin = DB::table('roles')->where('empresa_id', $a->empresa_id)->where('name', ServicioTitulares::ROL_ADMINISTRADOR)->value('id');

        if ($rolAdmin === null) {
            return false;
        }

        return $a->role_id !== null
            ? $a->role_id === (int) $rolAdmin
            : DB::table('model_has_roles')->where('role_id', $rolAdmin)->where('model_id', $a->usuario_id)->where('empresa_id', $a->empresa_id)->exists();
    }

    private function asignacion(string $uuid): AsignacionOrganizacional
    {
        $modelo = AsignacionOrganizacional::query()->where('uuid', $uuid)->first();

        if ($modelo === null) {
            throw new ExcepcionApi(404, 'asignacion_no_encontrada', 'La asignación no existe.');
        }

        return $modelo;
    }

    private static function ambito(AsignacionOrganizacional $a): AmbitoOperacion
    {
        return new AmbitoOperacion($a->empresa_id, $a->region_id, $a->zona_id, $a->sucursal_id, $a->nodo_operativo_id, $a->caja_id);
    }

    private static function noEncontrada(): never
    {
        throw new ExcepcionApi(404, 'unidad_no_encontrada', 'La unidad organizacional no existe en la empresa.');
    }

    private static function fecha(mixed $valor): ?string
    {
        return $valor === null ? null : CarbonImmutable::parse((string) $valor)->toIso8601String();
    }

    private static function usuario(Request $request): User
    {
        /** @var User $usuario */
        $usuario = $request->user();

        return $usuario;
    }
}
