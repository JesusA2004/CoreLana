<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Servicios;

use App\Dominios\Seguridad\Excepciones\AutorizacionDenegada;
use App\Dominios\Seguridad\Excepciones\ExcepcionApi;
use App\Dominios\Seguridad\Modelos\Permiso;
use App\Models\User;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Support\Facades\DB;

/**
 * Reglas comunes cuando un usuario (actor) administra a OTRO usuario (titular):
 *  - el titular debe pertenecer a la empresa en contexto (si no, 404: no se revela su existencia);
 *  - el actor debe tener el permiso en un ámbito que cubra alguna asignación del titular
 *    (clientes de la app: ámbito empresa);
 *  - nadie que no sea superadministrador administra a un superadministrador;
 *  - anti-escalamiento: no se otorgan permisos que el actor no tiene;
 *  - protección del último administrador_empresa.
 */
final class ServicioTitulares
{
    public const ROL_ADMINISTRADOR = 'administrador_empresa';

    public function __construct(private readonly AutorizadorCoreLana $autorizador, private readonly ContextoEmpresa $contexto) {}

    public function resolver(string $uuid): User
    {
        $usuario = preg_match('/^[0-9a-f-]{36}$/i', $uuid) === 1 ? User::query()->where('uuid', $uuid)->first() : null;

        if ($usuario === null) {
            throw new ExcepcionApi(404, 'usuario_no_encontrado', 'El usuario no existe.');
        }

        return $usuario;
    }

    /**
     * Verifica permiso + ámbito del actor sobre el titular en la empresa en contexto.
     *
     * @param  bool  $incluirHistoricas  considerar asignaciones ya revocadas (usuarios dados de baja)
     */
    public function verificar(User $actor, User $titular, string $permiso, bool $incluirHistoricas = true): void
    {
        $empresaId = $this->contexto->idRequerido();
        $this->autorizador->verificar($actor, $permiso);

        if ($titular->esSuperadministrador() && ! $actor->esSuperadministrador()) {
            throw new AutorizacionDenegada('titular_protegido', 'No puede administrar a un superadministrador de plataforma.');
        }

        if ($actor->esSuperadministrador()) {
            if (! $this->perteneceAEmpresa($titular, $empresaId, true)) {
                throw new ExcepcionApi(404, 'usuario_no_encontrado', 'El usuario no existe.');
            }

            return;
        }

        if ($this->esClienteDe($titular, $empresaId)) {
            $this->autorizador->verificar($actor, $permiso, AmbitoOperacion::empresa($empresaId));

            return;
        }

        $asignaciones = DB::table('asignaciones_organizacionales')
            ->where('empresa_id', $empresaId)->where('usuario_id', $titular->id)
            ->when(! $incluirHistoricas, fn ($q) => $q->where('activa', true))
            ->orderByDesc('activa')->orderByDesc('id')->limit(50)
            ->get(['region_id', 'zona_id', 'sucursal_id', 'nodo_operativo_id', 'caja_id']);

        if ($asignaciones->isEmpty()) {
            throw new ExcepcionApi(404, 'usuario_no_encontrado', 'El usuario no existe.');
        }

        foreach ($asignaciones as $a) {
            $ambito = new AmbitoOperacion($empresaId, self::id($a->region_id), self::id($a->zona_id), self::id($a->sucursal_id), self::id($a->nodo_operativo_id), self::id($a->caja_id));

            if ($this->autorizador->puede($actor, $permiso, $ambito)) {
                return;
            }
        }

        throw new AutorizacionDenegada('fuera_de_ambito', 'El usuario está fuera de su ámbito organizacional.');
    }

    public function perteneceAEmpresa(User $titular, int $empresaId, bool $incluirHistoricas): bool
    {
        return $this->esClienteDe($titular, $empresaId)
            || DB::table('asignaciones_organizacionales')->where('empresa_id', $empresaId)->where('usuario_id', $titular->id)
                ->when(! $incluirHistoricas, fn ($q) => $q->where('activa', true))->exists();
    }

    /**
     * Anti-escalamiento: todos los permisos deben estar entre los efectivos del actor en la empresa.
     *
     * @param  list<string>  $permisos
     */
    public function verificarSinEscalamiento(User $actor, array $permisos): void
    {
        if ($actor->esSuperadministrador() || $permisos === []) {
            return;
        }

        $faltantes = array_values(array_diff($permisos, $this->autorizador->permisosEfectivos($actor, $this->contexto->idRequerido())));

        if ($faltantes !== []) {
            throw new AutorizacionDenegada('escalamiento_privilegios', 'No puede otorgar permisos que usted no tiene: '.implode(', ', array_slice($faltantes, 0, 10)));
        }
    }

    /**
     * @return list<string>
     */
    public function permisosDeRol(int $rolId): array
    {
        /** @var list<string> $nombres */
        $nombres = DB::table('role_has_permissions as rp')->join('permissions as p', 'p.id', '=', 'rp.permission_id')
            ->where('rp.role_id', $rolId)->where('p.guard_name', Permiso::GUARD)->orderBy('p.name')->pluck('p.name')->all();

        return $nombres;
    }

    /** ¿El titular es hoy administrador efectivo de la empresa? */
    public function esAdministrador(int $usuarioId, int $empresaId): bool
    {
        return in_array($usuarioId, $this->administradores($empresaId), true);
    }

    /**
     * Lanza 409 si quitarle al titular su condición de administrador dejaría a la empresa sin
     * ningún administrador_empresa activo.
     */
    public function protegerUltimoAdministrador(int $usuarioId, int $empresaId): void
    {
        $administradores = $this->administradores($empresaId);

        if (in_array($usuarioId, $administradores, true) && count($administradores) <= 1) {
            throw new ExcepcionApi(409, 'ultimo_administrador', 'No se puede retirar al último administrador de la empresa.');
        }
    }

    /**
     * Usuarios no bloqueados con rol administrador_empresa efectivo: por una asignación vigente con ese
     * rol, o por el rol spatie en la empresa junto con una asignación vigente sin rol.
     *
     * @return list<int>
     */
    private function administradores(int $empresaId): array
    {
        $rolId = DB::table('roles')->where('empresa_id', $empresaId)->where('name', self::ROL_ADMINISTRADOR)->value('id');

        if ($rolId === null) {
            return [];
        }

        $tipo = (new User)->getMorphClass();

        /** @var list<int> $ids */
        $ids = DB::table('asignaciones_organizacionales as a')
            ->join('users as u', 'u.id', '=', 'a.usuario_id')
            ->whereNull('u.bloqueado_en')
            ->where('a.empresa_id', $empresaId)->where('a.activa', true)->where('a.vigente_desde', '<=', now())
            ->where(fn ($q) => $q->whereNull('a.vigente_hasta')->orWhere('a.vigente_hasta', '>', now()))
            ->where(fn ($q) => $q->where('a.role_id', $rolId)->orWhere(fn ($w) => $w->whereNull('a.role_id')->whereExists(
                fn ($e) => $e->selectRaw('1')->from('model_has_roles as mr')->where('mr.role_id', $rolId)->where('mr.empresa_id', $empresaId)
                    ->where('mr.model_type', $tipo)->whereColumn('mr.model_id', 'a.usuario_id')
            )))
            ->distinct()->pluck('a.usuario_id')->map(fn ($v) => (int) $v)->all();

        return $ids;
    }

    private function esClienteDe(User $usuario, int $empresaId): bool
    {
        $fila = DB::table('users')->where('id', $usuario->id)->first(['tipo_usuario', 'empresa_id']);

        return $fila !== null && ($fila->tipo_usuario ?? 'interno') === 'cliente' && (int) $fila->empresa_id === $empresaId;
    }

    private static function id(mixed $valor): ?int
    {
        return $valor === null ? null : (int) $valor;
    }
}
