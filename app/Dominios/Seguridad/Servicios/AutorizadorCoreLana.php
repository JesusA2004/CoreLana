<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Servicios;

use App\Dominios\Seguridad\Datos\AlcanceUsuario;
use App\Dominios\Seguridad\Datos\CadenaAmbito;
use App\Dominios\Seguridad\Enums\NivelAmbito;
use App\Dominios\Seguridad\Excepciones\AutorizacionDenegada;
use App\Dominios\Seguridad\Modelos\Permiso;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;
use stdClass;

/**
 * Implementación del contrato App\Nucleo\Seguridad\Autorizador.
 *
 * Orden de evaluación (falla cerrado en cada paso):
 *  1. Empresa: la del ámbito o la del contexto; un ámbito de otra empresa distinta al contexto se niega.
 *  2. El permiso existe en el catálogo sincronizado.
 *  3. Restricciones: usuario bloqueado, dispositivo del token no autorizado, token de otra empresa.
 *  4. Superadministrador de plataforma: permitido y AUDITADO (no omite segregación).
 *  5. Permiso + ámbito: alguna asignación vigente que CUBRE el ámbito y que otorga el permiso
 *     (por su rol si tiene role_id; si no, por los roles/permisos spatie del usuario en la empresa).
 *  6. Monto: si se envía, no debe exceder el límite (usuario > máximo de sus roles otorgantes).
 *     Permisos `por_monto` sin límite configurado se niegan.
 *  7. Si nada lo otorga, se intentan delegaciones vigentes: el delegante debe cumplir 5 y 6.
 *
 * Semántica del ámbito: null = "en algún lugar de la empresa" (basta una asignación que otorgue
 * el permiso); AmbitoOperacion::empresa() = toda la empresa (exige asignación de nivel empresa).
 */
final class AutorizadorCoreLana implements Autorizador
{
    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly ResolutorAmbito $resolutor,
        private readonly Auditoria $auditoria,
    ) {}

    public function verificar(User $usuario, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): void
    {
        $this->evaluar($usuario, $permiso, $ambito, $monto, null);
    }

    public function puede(User $usuario, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): bool
    {
        try {
            $this->evaluar($usuario, $permiso, $ambito, $monto, null, auditarSuperadministrador: false);

            return true;
        } catch (AutorizacionDenegada) {
            return false;
        }
    }

    public function verificarAprobacion(User $aprobador, int $solicitanteId, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): void
    {
        $this->verificarAprobacionConDelegacion($aprobador, $solicitanteId, $permiso, $ambito, $monto);
    }

    /**
     * Igual que verificarAprobacion() pero devuelve el id de la delegación usada (o null).
     */
    public function verificarAprobacionConDelegacion(User $aprobador, int $solicitanteId, string $permiso, ?AmbitoOperacion $ambito = null, ?BigDecimal $monto = null): ?int
    {
        if ($aprobador->id === $solicitanteId) {
            throw new AutorizacionDenegada('segregacion_funciones', 'Segregación de funciones: nadie puede aprobar una operación propia.');
        }

        return $this->evaluar($aprobador, $permiso, $ambito, $monto, $solicitanteId);
    }

    /**
     * Unidades donde el usuario tiene el permiso (incluye delegaciones). Para filtrar listados.
     */
    public function alcance(User $usuario, string $permiso, ?int $empresaId = null): AlcanceUsuario
    {
        $empresaId ??= $this->contexto->id();

        if ($empresaId === null) {
            return new AlcanceUsuario(false);
        }

        if ($usuario->esSuperadministrador()) {
            return new AlcanceUsuario(true);
        }

        $definicion = $this->definicion($permiso);

        if ($definicion === null || $this->restriccion($usuario, $empresaId) !== null) {
            return new AlcanceUsuario(false);
        }

        $asignaciones = $this->asignacionesQueOtorgan($usuario, $empresaId, $definicion);

        foreach ($this->delegacionesVigentes($usuario->id, $empresaId, (int) $definicion->id, null) as $delegacion) {
            $delegante = User::query()->find((int) $delegacion->delegante_id);

            if ($delegante !== null && ! $delegante->estaBloqueado()) {
                $asignaciones = array_merge($asignaciones, $this->asignacionesQueOtorgan($delegante, $empresaId, $definicion));
            }
        }

        $total = false;
        $ids = ['region' => [], 'zona' => [], 'sucursal' => [], 'nodo' => [], 'caja' => []];

        foreach ($asignaciones as $a) {
            match (NivelAmbito::from($a->nivel)) {
                NivelAmbito::Empresa => $total = true,
                NivelAmbito::Region => $ids['region'][] = (int) $a->region_id,
                NivelAmbito::Zona => $ids['zona'][] = (int) $a->zona_id,
                NivelAmbito::Sucursal => $ids['sucursal'][] = (int) $a->sucursal_id,
                NivelAmbito::Nodo => $ids['nodo'][] = (int) $a->nodo_operativo_id,
                NivelAmbito::Caja => $ids['caja'][] = (int) $a->caja_id,
            };
        }

        $u = static fn (array $v): array => array_values(array_unique($v));

        return new AlcanceUsuario($total, $u($ids['region']), $u($ids['zona']), $u($ids['sucursal']), $u($ids['nodo']), $u($ids['caja']));
    }

    /**
     * Permisos efectivos del usuario en la empresa (roles de sus asignaciones vigentes,
     * roles/permisos spatie si tiene asignaciones sin rol, y delegaciones vigentes).
     *
     * @return list<string>
     */
    public function permisosEfectivos(User $usuario, int $empresaId): array
    {
        if ($usuario->esSuperadministrador()) {
            /** @var list<string> $todos */
            $todos = Permiso::query()->where('guard_name', Permiso::GUARD)->orderBy('name')->pluck('name')->all();

            return $todos;
        }

        $asignaciones = $this->asignacionesVigentes($usuario, $empresaId);
        $rolesAsignacion = array_values(array_filter(array_map(fn (stdClass $a) => $a->role_id === null ? null : (int) $a->role_id, $asignaciones)));
        $usaSpatie = $asignaciones === [] ? $this->esClienteDe($usuario, $empresaId) : count($rolesAsignacion) < count($asignaciones);

        $consulta = DB::table('permissions as p')->where('p.guard_name', Permiso::GUARD)
            ->where(function ($q) use ($rolesAsignacion, $usaSpatie, $usuario, $empresaId): void {
                $q->whereIn('p.id', DB::table('role_has_permissions')->whereIn('role_id', $rolesAsignacion === [] ? [0] : $rolesAsignacion)->select('permission_id'));

                if ($usaSpatie) {
                    $q->orWhereIn('p.id', $this->subconsultaPermisosSpatie($usuario, $empresaId));
                }

                $q->orWhereIn('p.id', DB::table('delegaciones_permisos as dp')
                    ->join('delegaciones as d', 'd.id', '=', 'dp.delegacion_id')
                    ->where('d.empresa_id', $empresaId)->where('d.delegado_id', $usuario->id)
                    ->whereNull('d.revocada_en')->where('d.vigente_desde', '<=', now())->where('d.vigente_hasta', '>', now())
                    ->select('dp.permission_id'));
            });

        /** @var list<string> $nombres */
        $nombres = $consulta->orderBy('p.name')->distinct()->pluck('p.name')->all();

        return $nombres;
    }

    /**
     * ¿El permiso exige autorización dual en la empresa? (bandera del catálogo o
     * configuración `seguridad.dual.<permiso>` de la empresa).
     */
    public function requiereDual(string $permiso, int $empresaId): bool
    {
        $configurado = DB::table('configuraciones')->where('empresa_id', $empresaId)->where('clave', 'seguridad.dual.'.$permiso)->value('valor');

        if ($configurado !== null) {
            return (bool) json_decode((string) $configurado, true);
        }

        return (bool) ($this->definicion($permiso)->dual ?? false);
    }

    // ------------------------------------------------------------------------------------------

    /**
     * @return int|null id de la delegación usada, si aplica
     */
    private function evaluar(User $usuario, string $permiso, ?AmbitoOperacion $ambito, ?BigDecimal $monto, ?int $excluirDelegante, bool $auditarSuperadministrador = true): ?int
    {
        $empresaContexto = $this->contexto->id();
        $empresaId = $ambito !== null ? $ambito->empresaId : $empresaContexto;

        if ($empresaId === null) {
            throw new AutorizacionDenegada('sin_contexto_empresa');
        }

        if ($empresaContexto !== null && $empresaContexto !== $empresaId && ! $this->contexto->esSistema()) {
            throw new AutorizacionDenegada('ambito_de_otra_empresa');
        }

        $definicion = $this->definicion($permiso);

        if ($definicion === null) {
            throw new AutorizacionDenegada('permiso_inexistente');
        }

        $restriccion = $this->restriccion($usuario, $empresaId);

        if ($restriccion !== null) {
            throw new AutorizacionDenegada($restriccion);
        }

        $cadena = null;

        if ($ambito !== null) {
            $cadena = $this->resolutor->resolver($ambito);

            if ($cadena === null) {
                throw new AutorizacionDenegada('ambito_invalido');
            }
        }

        if ($usuario->esSuperadministrador()) {
            if ($auditarSuperadministrador) {
                $this->auditoria->registrar('seguridad.superadministrador.autorizacion', $usuario, null, null, [
                    'permiso' => $permiso,
                    'empresa_id' => $empresaId,
                    'monto' => $monto === null ? null : (string) $monto,
                ]);
            }

            return null;
        }

        $motivo = $this->evaluarPropio($usuario, $empresaId, $definicion, $cadena, $monto);

        if ($motivo === null) {
            return null;
        }

        foreach ($this->delegacionesVigentes($usuario->id, $empresaId, (int) $definicion->id, $excluirDelegante) as $delegacion) {
            $delegante = User::query()->find((int) $delegacion->delegante_id);

            if ($delegante === null || $this->restriccionUsuario($delegante) !== null) {
                continue;
            }

            if ($this->evaluarPropio($delegante, $empresaId, $definicion, $cadena, $monto) === null) {
                return (int) $delegacion->id;
            }
        }

        throw new AutorizacionDenegada($motivo);
    }

    /**
     * @return string|null motivo de denegación o null si el usuario (por sí mismo) está autorizado
     */
    private function evaluarPropio(User $usuario, int $empresaId, stdClass $definicion, ?CadenaAmbito $cadena, ?BigDecimal $monto): ?string
    {
        $permisoId = (int) $definicion->id;

        if ($this->esClienteDe($usuario, $empresaId)) {
            // Usuarios de la app cliente: sin jerarquía organizacional; solo permisos spatie
            // sin ámbito específico (el dominio verifica que el recurso sea del propio cliente).
            if ($cadena !== null || ! $this->tienePermisoSpatie($usuario, $empresaId, $permisoId)) {
                return 'sin_permiso';
            }

            return $monto === null ? null : $this->evaluarMonto($usuario, $empresaId, $definicion, $this->rolesSpatieConPermiso($usuario, $empresaId, $permisoId), $monto);
        }

        $asignaciones = $this->asignacionesVigentes($usuario, $empresaId);

        if ($asignaciones === []) {
            return 'sin_permiso';
        }

        $cubren = $cadena === null
            ? $asignaciones
            : array_values(array_filter($asignaciones, fn (stdClass $a) => $cadena->esSoloEmpresa()
                ? $a->nivel === NivelAmbito::Empresa->value
                : ResolutorAmbito::cubre(NivelAmbito::from($a->nivel), self::id($a->region_id), self::id($a->zona_id), self::id($a->sucursal_id), self::id($a->nodo_operativo_id), self::id($a->caja_id), $cadena)));

        $otorgantes = array_values(array_filter($cubren, fn (stdClass $a) => $this->asignacionOtorga($usuario, $empresaId, $a, $permisoId)));

        if ($otorgantes === []) {
            $algunaOtorga = array_filter($asignaciones, fn (stdClass $a) => $this->asignacionOtorga($usuario, $empresaId, $a, $permisoId)) !== [];

            return $algunaOtorga ? 'fuera_de_ambito' : 'sin_permiso';
        }

        if ($monto === null) {
            return null;
        }

        $roles = [];

        foreach ($otorgantes as $a) {
            $roles = $a->role_id !== null
                ? [...$roles, (int) $a->role_id]
                : [...$roles, ...$this->rolesSpatieConPermiso($usuario, $empresaId, $permisoId)];
        }

        return $this->evaluarMonto($usuario, $empresaId, $definicion, array_values(array_unique($roles)), $monto);
    }

    /**
     * @param  list<int>  $roles
     */
    private function evaluarMonto(User $usuario, int $empresaId, stdClass $definicion, array $roles, BigDecimal $monto): ?string
    {
        $moneda = (string) DB::table('empresas')->where('id', $empresaId)->value('moneda_base');

        $base = DB::table('limites_autorizacion')
            ->where('empresa_id', $empresaId)
            ->where('permission_id', $definicion->id)
            ->where('moneda', $moneda)
            ->where('activo', true);

        $limiteUsuario = (clone $base)->where('usuario_id', $usuario->id)->value('monto_maximo');

        $limite = $limiteUsuario ?? ($roles === [] ? null : (clone $base)->whereIn('role_id', $roles)->max('monto_maximo'));

        if ($limite === null) {
            return $definicion->por_monto ? 'sin_limite_autorizacion' : null;
        }

        return $monto->isGreaterThan(BigDecimal::of((string) $limite)) ? 'monto_excede_limite' : null;
    }

    private function asignacionOtorga(User $usuario, int $empresaId, stdClass $asignacion, int $permisoId): bool
    {
        if ($asignacion->role_id !== null) {
            return DB::table('role_has_permissions as rp')
                ->join('roles as r', 'r.id', '=', 'rp.role_id')
                ->where('rp.role_id', $asignacion->role_id)
                ->where('r.empresa_id', $empresaId)
                ->where('rp.permission_id', $permisoId)
                ->exists();
        }

        return $this->tienePermisoSpatie($usuario, $empresaId, $permisoId);
    }

    private function tienePermisoSpatie(User $usuario, int $empresaId, int $permisoId): bool
    {
        return DB::table('permissions')->where('id', $permisoId)->whereIn('id', $this->subconsultaPermisosSpatie($usuario, $empresaId))->exists();
    }

    /**
     * Permisos del usuario en la empresa vía roles spatie (team) + permisos directos.
     */
    private function subconsultaPermisosSpatie(User $usuario, int $empresaId): Builder
    {
        $tipo = $usuario->getMorphClass();

        $porRoles = DB::table('model_has_roles as mr')
            ->join('role_has_permissions as rp', 'rp.role_id', '=', 'mr.role_id')
            ->where('mr.model_type', $tipo)->where('mr.model_id', $usuario->id)->where('mr.empresa_id', $empresaId)
            ->select('rp.permission_id');

        return DB::table('model_has_permissions as mp')
            ->where('mp.model_type', $tipo)->where('mp.model_id', $usuario->id)->where('mp.empresa_id', $empresaId)
            ->select('mp.permission_id')
            ->union($porRoles);
    }

    /**
     * @return list<int>
     */
    private function rolesSpatieConPermiso(User $usuario, int $empresaId, int $permisoId): array
    {
        /** @var list<int> $ids */
        $ids = DB::table('model_has_roles as mr')
            ->join('role_has_permissions as rp', 'rp.role_id', '=', 'mr.role_id')
            ->where('mr.model_type', $usuario->getMorphClass())->where('mr.model_id', $usuario->id)
            ->where('mr.empresa_id', $empresaId)->where('rp.permission_id', $permisoId)
            ->pluck('mr.role_id')->map(fn ($v) => (int) $v)->all();

        return $ids;
    }

    /**
     * @return list<stdClass>
     */
    private function asignacionesVigentes(User $usuario, int $empresaId): array
    {
        /** @var list<stdClass> $filas */
        $filas = DB::table('asignaciones_organizacionales')
            ->where('empresa_id', $empresaId)
            ->where('usuario_id', $usuario->id)
            ->where('activa', true)
            ->where('vigente_desde', '<=', now())
            ->where(fn ($q) => $q->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>', now()))
            ->get(['id', 'role_id', 'nivel', 'region_id', 'zona_id', 'sucursal_id', 'nodo_operativo_id', 'caja_id'])
            ->all();

        return $filas;
    }

    /**
     * @return list<stdClass>
     */
    private function asignacionesQueOtorgan(User $usuario, int $empresaId, stdClass $definicion): array
    {
        return array_values(array_filter(
            $this->asignacionesVigentes($usuario, $empresaId),
            fn (stdClass $a) => $this->asignacionOtorga($usuario, $empresaId, $a, (int) $definicion->id),
        ));
    }

    /**
     * @return list<stdClass>
     */
    private function delegacionesVigentes(int $delegadoId, int $empresaId, int $permisoId, ?int $excluirDelegante): array
    {
        /** @var list<stdClass> $filas */
        $filas = DB::table('delegaciones as d')
            ->join('delegaciones_permisos as dp', 'dp.delegacion_id', '=', 'd.id')
            ->where('d.empresa_id', $empresaId)
            ->where('d.delegado_id', $delegadoId)
            ->where('dp.permission_id', $permisoId)
            ->whereNull('d.revocada_en')
            ->where('d.vigente_desde', '<=', now())
            ->where('d.vigente_hasta', '>', now())
            ->when($excluirDelegante !== null, fn ($q) => $q->where('d.delegante_id', '<>', $excluirDelegante))
            ->get(['d.id', 'd.delegante_id'])
            ->all();

        return $filas;
    }

    private function definicion(string $permiso): ?stdClass
    {
        $fila = DB::table('permissions')->where('name', $permiso)->where('guard_name', Permiso::GUARD)->first(['id', 'por_monto', 'dual', 'sensible']);

        return $fila instanceof stdClass ? $fila : null;
    }

    private function restriccion(User $usuario, int $empresaId): ?string
    {
        $motivo = $this->restriccionUsuario($usuario);

        if ($motivo !== null) {
            return $motivo;
        }

        $token = $usuario->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $tokenEmpresa = $token->getAttribute('empresa_id');

            if ($tokenEmpresa !== null && (int) $tokenEmpresa !== $empresaId) {
                return 'token_de_otra_empresa';
            }

            $dispositivoId = $token->getAttribute('dispositivo_id');

            if ($dispositivoId !== null) {
                $estado = DB::table('dispositivos')->where('id', $dispositivoId)->value('estado');

                if ($estado !== 'autorizado') {
                    return 'dispositivo_no_autorizado';
                }
            }
        }

        return null;
    }

    private function restriccionUsuario(User $usuario): ?string
    {
        $bloqueado = DB::table('users')->where('id', $usuario->id)->value('bloqueado_en');

        return $bloqueado !== null ? 'usuario_bloqueado' : null;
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
