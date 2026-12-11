<?php

declare(strict_types=1);

namespace App\Dominios\Sincronizacion\Servicios;

use App\Dominios\Rutas\Servicios\ResolutorCoberturaRuta;
use App\Models\User;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Sucursales en las que un gestor opera hoy: las de sus rutas (propias no suspendidas + coberturas de volante)
 * y las de sus asignaciones organizacionales vigentes de nivel sucursal o nodo. La "principal" es la de su
 * primera ruta del día o, sin ruta, la de su primera asignación (ámbito de revisión de sus operaciones offline).
 */
final class ResolutorSucursalesOperativas
{
    public function __construct(private readonly ResolutorCoberturaRuta $rutas) {}

    /**
     * @return list<int>
     */
    public function de(User $usuario, ?CarbonImmutable $instante = null): array
    {
        $ids = [];
        foreach ($this->rutas->rutasQueOperaHoy($usuario, $instante) as $r) {
            $ids[] = $r['ruta']->sucursal_id;
        }

        foreach ($this->deAsignaciones($usuario, $instante ?? CarbonImmutable::now()) as $id) {
            $ids[] = $id;
        }

        return array_values(array_unique($ids));
    }

    public function principal(User $usuario, ?CarbonImmutable $instante = null): ?int
    {
        return $this->de($usuario, $instante)[0] ?? null;
    }

    /**
     * @return list<int>
     */
    private function deAsignaciones(User $usuario, CarbonImmutable $instante): array
    {
        $empresaId = app(ContextoEmpresa::class)->idRequerido();

        return array_values(DB::table('asignaciones_organizacionales as a')
            ->leftJoin('nodos_operativos as n', 'n.id', '=', 'a.nodo_operativo_id')
            ->where('a.empresa_id', $empresaId)
            ->where('a.usuario_id', $usuario->id)
            ->where('a.activa', true)
            ->whereIn('a.nivel', ['sucursal', 'nodo'])
            ->where('a.vigente_desde', '<=', $instante)
            ->where(fn ($q) => $q->whereNull('a.vigente_hasta')->orWhere('a.vigente_hasta', '>', $instante))
            ->orderBy('a.id')
            ->selectRaw('COALESCE(a.sucursal_id, n.sucursal_id) AS sucursal_id')
            ->pluck('sucursal_id')
            ->filter()
            ->map(fn ($v) => (int) $v)
            ->all());
    }
}
