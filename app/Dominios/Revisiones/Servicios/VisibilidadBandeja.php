<?php

declare(strict_types=1);

namespace App\Dominios\Revisiones\Servicios;

use App\Dominios\Revisiones\Modelos\CasoRevision;
use App\Dominios\Revisiones\Permisos;
use App\Dominios\Seguridad\Datos\AlcanceUsuario;
use App\Dominios\Seguridad\Servicios\AutorizadorCoreLana;
use App\Models\User;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Qué casos ve un usuario:
 *  - revisiones.bandeja.ver_todas con asignación de empresa → todos (incluidos los sin sucursal);
 *  - revisiones.bandeja.ver_sucursal → los de las sucursales de su alcance (región/zona/sucursal/nodo);
 *  - revisiones.bandeja.ver_propia → los asignados a él.
 * Sin ninguno de los tres: 403.
 */
final class VisibilidadBandeja
{
    public function __construct(
        private readonly AutorizadorCoreLana $autorizador,
        private readonly ContextoEmpresa $contexto,
    ) {}

    /**
     * @return Builder<CasoRevision>
     *
     * @throws AuthorizationException
     */
    public function consulta(User $usuario, string $permisoSucursal = Permisos::BANDEJA_VER_SUCURSAL): Builder
    {
        $consulta = CasoRevision::query();
        $empresaId = $this->contexto->idRequerido();

        if ($this->autorizador->puede($usuario, Permisos::BANDEJA_VER_TODAS, AmbitoOperacion::empresa($empresaId))) {
            return $consulta;
        }
        $propia = $this->autorizador->puede($usuario, Permisos::BANDEJA_VER_PROPIA);
        $alcance = $this->autorizador->alcance($usuario, $permisoSucursal, $empresaId);
        if (! $propia && $alcance->vacio()) {
            throw new AuthorizationException('No tiene permiso para ver la bandeja de revisiones.');
        }
        if ($alcance->total) {
            return $consulta->where(fn (Builder $q) => $q->whereNotNull('sucursal_id')->when($propia, fn ($w) => $w->orWhere('asignado_a', $usuario->id)));
        }
        $sucursales = self::sucursalesDe($alcance, $empresaId);

        return $consulta->where(function (Builder $q) use ($propia, $sucursales, $usuario): void {
            $q->whereRaw('1 = 0');
            if ($sucursales !== []) {
                $q->orWhereIn('sucursal_id', $sucursales);
            }
            if ($propia) {
                $q->orWhere('asignado_a', $usuario->id);
            }
        });
    }

    public function puedeVer(User $usuario, CasoRevision $caso): bool
    {
        try {
            return $this->consulta($usuario)->whereKey($caso->id)->exists();
        } catch (AuthorizationException) {
            return false;
        }
    }

    /** @return list<int> */
    public static function sucursalesDe(AlcanceUsuario $alcance, int $empresaId): array
    {
        if ($alcance->vacio()) {
            return [];
        }

        $ids = DB::table('sucursales')->where('empresa_id', $empresaId)
            ->where(function ($q) use ($alcance): void {
                $q->whereRaw('1 = 0');
                if ($alcance->sucursales !== []) {
                    $q->orWhereIn('id', $alcance->sucursales);
                }
                if ($alcance->regiones !== []) {
                    $q->orWhereIn('region_id', $alcance->regiones);
                }
                if ($alcance->zonas !== []) {
                    $q->orWhereIn('zona_id', $alcance->zonas);
                }
                if ($alcance->nodos !== []) {
                    $q->orWhereIn('id', fn ($s) => $s->select('sucursal_id')->from('nodos_operativos')->whereIn('id', $alcance->nodos));
                }
                if ($alcance->cajas !== []) {
                    $q->orWhereIn('id', fn ($s) => $s->select('sucursal_id')->from('cajas')->whereIn('id', $alcance->cajas));
                }
            })
            ->pluck('id')->map(fn ($v) => (int) $v)->all();

        return array_values($ids);
    }
}
