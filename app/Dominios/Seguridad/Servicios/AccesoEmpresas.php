<?php

declare(strict_types=1);

namespace App\Dominios\Seguridad\Servicios;

use App\Dominios\Organizacion\Modelos\Empresa;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * A qué empresas puede entrar un usuario:
 *  - internos: empresas activas donde tiene al menos una asignación organizacional vigente;
 *  - clientes de la app: su empresa (users.empresa_id);
 *  - superadministrador: cualquier empresa activa (cada entrada se audita).
 */
final class AccesoEmpresas
{
    /**
     * @return Collection<int, Empresa>
     */
    public function empresas(User $usuario): Collection
    {
        $consulta = Empresa::query()->where('estado', 'activa')->orderBy('nombre_comercial');

        if ($usuario->esSuperadministrador()) {
            return $consulta->get();
        }

        return $consulta->where(function ($q) use ($usuario): void {
            $q->whereIn('id', DB::table('asignaciones_organizacionales')
                ->where('usuario_id', $usuario->id)
                ->where('activa', true)
                ->where('vigente_desde', '<=', now())
                ->where(fn ($w) => $w->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>', now()))
                ->select('empresa_id'));

            $q->orWhereIn('id', DB::table('users')->where('id', $usuario->id)->where('tipo_usuario', 'cliente')->whereNotNull('empresa_id')->select('empresa_id'));
        })->get();
    }

    public function puedeEntrar(User $usuario, int $empresaId): bool
    {
        return $this->empresas($usuario)->contains('id', $empresaId);
    }

    /**
     * ¿Tendría acceso aunque no fuera superadministrador? (para auditar el uso del privilegio).
     */
    public function puedeEntrarSinPrivilegio(User $usuario, int $empresaId): bool
    {
        return DB::table('asignaciones_organizacionales')
            ->where('usuario_id', $usuario->id)->where('empresa_id', $empresaId)->where('activa', true)
            ->where('vigente_desde', '<=', now())
            ->where(fn ($w) => $w->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>', now()))
            ->exists();
    }
}
