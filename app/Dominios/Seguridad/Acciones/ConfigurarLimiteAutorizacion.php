<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Acciones;

use App\Dominios\Seguridad\Modelos\LimiteAutorizacion;
use App\Dominios\Seguridad\Modelos\Permiso;
use App\Dominios\Seguridad\Modelos\Rol;
use App\Models\User;
use App\Nucleo\Auditoria\Auditoria;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Crea o reemplaza el límite por monto de un rol O de un usuario para un permiso.
 */
final class ConfigurarLimiteAutorizacion
{
    public function __construct(
        private readonly ContextoEmpresa $contexto,
        private readonly Auditoria $auditoria,
        private readonly Autorizador $autorizador,
    ) {}

    public function ejecutar(string $permiso, BigDecimal $montoMaximo, ?Rol $rol = null, ?User $usuario = null, ?string $moneda = null, ?User $actor = null): LimiteAutorizacion
    {
        $empresaId = $this->contexto->idRequerido();

        if (($rol === null) === ($usuario === null)) {
            throw new InvalidArgumentException('El límite debe ser de un rol o de un usuario (exactamente uno).');
        }

        if ($rol !== null && $rol->empresa_id !== $empresaId) {
            throw new InvalidArgumentException('El rol no pertenece a la empresa en contexto.');
        }

        if ($montoMaximo->isNegative()) {
            throw new InvalidArgumentException('El monto máximo no puede ser negativo.');
        }

        if ($actor !== null) {
            $this->autorizador->verificar($actor, 'seguridad.limite.crear', AmbitoOperacion::empresa($empresaId));
        }

        $permisoId = Permiso::query()->where('name', $permiso)->where('guard_name', Permiso::GUARD)->value('id');

        if ($permisoId === null) {
            throw new InvalidArgumentException("Permiso inexistente: {$permiso}");
        }

        $moneda ??= (string) DB::table('empresas')->where('id', $empresaId)->value('moneda_base');

        return DB::transaction(function () use ($permisoId, $rol, $usuario, $moneda, $montoMaximo, $permiso): LimiteAutorizacion {
            $anterior = LimiteAutorizacion::query()
                ->where('permission_id', $permisoId)
                ->where('moneda', $moneda)
                ->where('activo', true)
                ->when($rol !== null, fn ($q) => $q->where('role_id', $rol?->id))
                ->when($usuario !== null, fn ($q) => $q->where('usuario_id', $usuario?->id))
                ->lockForUpdate()
                ->first();

            $anterior?->forceFill(['activo' => false])->save();

            $limite = LimiteAutorizacion::query()->create([
                'permission_id' => $permisoId,
                'role_id' => $rol?->id,
                'usuario_id' => $usuario?->id,
                'monto_maximo' => $montoMaximo,
                'moneda' => $moneda,
                'activo' => true,
            ]);

            $this->auditoria->registrar('seguridad.limite.configurado', $limite,
                $anterior === null ? null : ['monto_maximo' => (string) $anterior->monto_maximo],
                ['permiso' => $permiso, 'monto_maximo' => (string) $montoMaximo, 'moneda' => $moneda, 'rol' => $rol?->name, 'usuario_uuid' => $usuario?->uuid],
            );

            return $limite;
        });
    }
}
