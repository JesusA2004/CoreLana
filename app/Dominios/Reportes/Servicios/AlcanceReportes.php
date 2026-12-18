<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Servicios;

use App\Dominios\Organizacion\Servicios\FiltroAlcance;
use App\Dominios\Revisiones\Servicios\VisibilidadBandeja;
use App\Dominios\Seguridad\Servicios\AutorizadorCoreLana;
use App\Models\User;
use App\Nucleo\Seguridad\AmbitoOperacion;
use App\Nucleo\Seguridad\Autorizador;
use Illuminate\Support\Facades\DB;

/**
 * Sucursales que un usuario puede ver en un reporte según el alcance organizacional de su permiso
 * (null = toda la empresa), intersectadas con las sucursales pedidas (uuid) en los parámetros.
 */
final class AlcanceReportes
{
    public function __construct(private readonly Autorizador $autorizador) {}

    /**
     * @param  list<string>|null  $pedidas  uuid de sucursales
     * @return list<int>|null
     */
    public function sucursales(User $usuario, string $permiso, int $empresaId, ?array $pedidas = null): ?array
    {
        $visibles = null;
        if ($this->autorizador instanceof AutorizadorCoreLana) {
            $alcance = $this->autorizador->alcance($usuario, $permiso, $empresaId);
            if (! $alcance->total) {
                $ids = array_map('intval', FiltroAlcance::sucursales($alcance)->where('empresa_id', $empresaId)->pluck('id')->all());
                $deNodos = array_map('intval', DB::table('nodos_operativos')->whereIn('id', $alcance->nodos === [] ? [0] : $alcance->nodos)->pluck('sucursal_id')->all());
                $visibles = array_values(array_unique(array_merge($ids, $deNodos)));
            }
        }
        if ($pedidas === null || $pedidas === []) {
            return $visibles;
        }
        $ids = array_map('intval', DB::table('sucursales')->where('empresa_id', $empresaId)->whereIn('uuid', $pedidas)->pluck('id')->all());

        return $visibles === null ? array_values($ids) : array_values(array_intersect($ids, $visibles));
    }

    /**
     * Sucursales donde el usuario tiene el permiso, distinguiendo "sin permiso": null = toda la
     * empresa, false = ninguna (la sección/grupo no se muestra), lista = esas sucursales.
     * Con un Autorizador distinto de AutorizadorCoreLana (dobles de prueba) se consulta a nivel empresa.
     *
     * @return list<int>|null|false
     */
    public function sucursalesOFalso(User $usuario, string $permiso, int $empresaId): array|null|false
    {
        if (! $this->autorizador instanceof AutorizadorCoreLana) {
            return $this->autorizador->puede($usuario, $permiso, AmbitoOperacion::empresa($empresaId)) ? null : false;
        }
        $alcance = $this->autorizador->alcance($usuario, $permiso, $empresaId);
        if ($alcance->total) {
            return null;
        }
        $ids = VisibilidadBandeja::sucursalesDe($alcance, $empresaId);
        sort($ids);

        return $ids === [] ? false : $ids;
    }
}
