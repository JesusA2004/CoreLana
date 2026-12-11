<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Http\Controladores;

use App\Dominios\Seguridad\Acciones\ConfigurarLimiteAutorizacion;
use App\Dominios\Seguridad\Excepciones\AutorizacionDenegada;
use App\Dominios\Seguridad\Excepciones\ExcepcionApi;
use App\Dominios\Seguridad\Modelos\LimiteAutorizacion;
use App\Dominios\Seguridad\Modelos\Permiso;
use App\Dominios\Seguridad\Modelos\Rol;
use App\Dominios\Seguridad\Servicios\ServicioTitulares;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Límites de autorización por monto (rol o usuario). Montos como cadena decimal.
 *
 * Anti-escalamiento: el actor solo configura límites de permisos que él mismo puede ejercer por
 * ese monto (Autorizador::puede con el monto); nadie configura su propio límite; los límites del
 * rol administrador_empresa o de superadministradores solo los cambia la plataforma.
 */
final class ControladorLimites
{
    private const MONTO = ['required', 'string', 'regex:/^\d{1,22}(\.\d{1,2})?$/'];

    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly Autorizador $autorizador,
        private readonly ServicioTitulares $titulares,
        private readonly Auditoria $auditoria,
    ) {}

    public function listar(Request $request): JsonResponse
    {
        $this->autorizador->verificar(self::usuario($request), 'seguridad.limite.ver');

        $filas = DB::table('limites_autorizacion as l')
            ->join('permissions as p', 'p.id', '=', 'l.permission_id')
            ->leftJoin('roles as r', 'r.id', '=', 'l.role_id')
            ->leftJoin('users as u', 'u.id', '=', 'l.usuario_id')
            ->where('l.empresa_id', $this->contexto->idRequerido())->where('l.activo', true)
            ->orderBy('p.name')->orderBy('l.id')
            ->get(['l.uuid', 'p.name as permiso', 'r.name as rol', 'u.uuid as usuario_uuid', 'l.monto_maximo', 'l.moneda']);

        return new JsonResponse(['data' => $filas->map(fn ($l) => [
            'uuid' => $l->uuid, 'permiso' => $l->permiso, 'rol' => $l->rol, 'usuario_uuid' => $l->usuario_uuid,
            'monto_maximo' => (string) BigDecimal::of((string) $l->monto_maximo)->toScale(2), 'moneda' => $l->moneda,
        ])->values()]);
    }

    public function crear(Request $request, ConfigurarLimiteAutorizacion $accion): JsonResponse
    {
        $actor = self::usuario($request);
        $datos = $request->validate([
            'permiso' => ['required', 'string', 'max:150'],
            'monto_maximo' => self::MONTO,
            'rol' => ['required_without:usuario', 'prohibits:usuario', 'nullable', 'string', 'max:80'],
            'usuario' => ['required_without:rol', 'nullable', 'uuid'],
        ]);

        $rol = isset($datos['rol']) ? $this->rol($datos['rol']) : null;
        $usuario = isset($datos['usuario']) ? $this->titulares->resolver($datos['usuario']) : null;
        $monto = BigDecimal::of($datos['monto_maximo']);

        $this->exigirSinEscalamiento($actor, $datos['permiso'], $monto, $rol, $usuario, 'seguridad.limite.crear');
        $limite = $accion->ejecutar($datos['permiso'], $monto, $rol, $usuario, null, $actor);

        return new JsonResponse(['data' => $this->recurso($limite)], 201);
    }

    public function editar(Request $request, string $limite, ConfigurarLimiteAutorizacion $accion): JsonResponse
    {
        $actor = self::usuario($request);
        $datos = $request->validate(['monto_maximo' => self::MONTO]);
        $actual = $this->limite($limite);
        $permiso = (string) DB::table('permissions')->where('id', $actual->permission_id)->value('name');
        $rol = $actual->role_id === null ? null : Rol::query()->find($actual->role_id);
        $usuario = $actual->usuario_id === null ? null : User::query()->find($actual->usuario_id);
        $monto = BigDecimal::of($datos['monto_maximo']);

        $this->autorizador->verificar($actor, 'seguridad.limite.editar', AmbitoOperacion::empresa($this->contexto->idRequerido()));
        $this->exigirSinEscalamiento($actor, $permiso, $monto, $rol instanceof Rol ? $rol : null, $usuario, 'seguridad.limite.editar');
        // El permiso de gestión (editar) ya se verificó; la acción solo reemplaza el límite y audita.
        $nuevo = $accion->ejecutar($permiso, $monto, $rol instanceof Rol ? $rol : null, $usuario, $actual->moneda);

        return new JsonResponse(['data' => $this->recurso($nuevo)]);
    }

    public function eliminar(Request $request, string $limite): JsonResponse
    {
        $actor = self::usuario($request);
        $actual = $this->limite($limite);
        $this->autorizador->verificar($actor, 'seguridad.limite.eliminar', AmbitoOperacion::empresa($this->contexto->idRequerido()));

        if ($actual->usuario_id === $actor->id) {
            throw new AutorizacionDenegada('segregacion_funciones', 'Nadie modifica sus propios límites.');
        }

        DB::transaction(function () use ($actual): void {
            $actual->forceFill(['activo' => false])->save();
            $this->auditoria->registrar('seguridad.limite.desactivado', $actual, ['activo' => true, 'monto_maximo' => (string) $actual->monto_maximo], ['activo' => false]);
        });

        return new JsonResponse(null, 204);
    }

    private function exigirSinEscalamiento(User $actor, string $permiso, BigDecimal $monto, ?Rol $rol, ?User $usuario, string $permisoGestion): void
    {
        $this->autorizador->verificar($actor, $permisoGestion, AmbitoOperacion::empresa($this->contexto->idRequerido()));

        if ($actor->esSuperadministrador()) {
            return;
        }

        if ($usuario !== null && $usuario->id === $actor->id) {
            throw new AutorizacionDenegada('segregacion_funciones', 'Nadie configura sus propios límites.');
        }

        if ($usuario !== null && $usuario->esSuperadministrador()) {
            throw new AutorizacionDenegada('titular_protegido', 'No puede administrar a un superadministrador de plataforma.');
        }

        if ($rol !== null && $rol->name === ServicioTitulares::ROL_ADMINISTRADOR) {
            throw new AutorizacionDenegada('rol_protegido', 'Los límites del rol administrador_empresa solo los modifica la plataforma.');
        }

        if (! DB::table('permissions')->where('name', $permiso)->where('guard_name', Permiso::GUARD)->exists()) {
            throw new ExcepcionApi(422, 'permiso_inexistente', 'El permiso no existe.');
        }

        // El actor debe poder ejercer el permiso por ese monto (su propio límite lo acota).
        if (! $this->autorizador->puede($actor, $permiso, null, $monto)) {
            throw new AutorizacionDenegada('escalamiento_privilegios', 'No puede otorgar un límite mayor al que usted tiene para ese permiso.');
        }
    }

    private function rol(string $nombre): Rol
    {
        $rol = Rol::query()->where('empresa_id', $this->contexto->idRequerido())->where('name', $nombre)->where('guard_name', Permiso::GUARD)->first();

        if (! $rol instanceof Rol) {
            throw new ExcepcionApi(404, 'rol_no_encontrado', 'El rol no existe.');
        }

        return $rol;
    }

    private function limite(string $uuid): LimiteAutorizacion
    {
        $limite = LimiteAutorizacion::query()->where('uuid', $uuid)->where('activo', true)->first();

        if ($limite === null) {
            throw new ExcepcionApi(404, 'limite_no_encontrado', 'El límite no existe.');
        }

        return $limite;
    }

    /**
     * @return array<string, mixed>
     */
    private function recurso(LimiteAutorizacion $l): array
    {
        return [
            'uuid' => $l->uuid,
            'permiso' => DB::table('permissions')->where('id', $l->permission_id)->value('name'),
            'rol' => $l->role_id === null ? null : DB::table('roles')->where('id', $l->role_id)->value('name'),
            'usuario_uuid' => $l->usuario_id === null ? null : DB::table('users')->where('id', $l->usuario_id)->value('uuid'),
            'monto_maximo' => (string) $l->monto_maximo->toScale(2),
            'moneda' => $l->moneda,
        ];
    }

    private static function usuario(Request $request): User
    {
        /** @var User $usuario */
        $usuario = $request->user();

        return $usuario;
    }
}
