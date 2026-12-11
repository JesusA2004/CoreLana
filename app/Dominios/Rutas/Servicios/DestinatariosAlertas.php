<?php

declare(strict_types=1);

namespace App\Dominios\Rutas\Servicios;

use App\Dominios\Rutas\Modelos\JornadaCampo;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Resuelve a quién avisar de una alerta de rastreo.
 *
 * - gestor: el usuario de la jornada.
 * - supervisores: usuarios con asignación organizacional VIGENTE (Seguridad) cuyo rol está en
 *   rutas.alertas.roles_destinatarios (por defecto supervisor, gerente_sucursal) y cuyo nivel es la
 *   sucursal de la ruta o el nodo de la ruta. Si no hay ninguno, el responsable de la sucursal.
 *   Se excluye al propio gestor y a usuarios bloqueados.
 */
final class DestinatariosAlertas
{
    public function __construct(private readonly ConfiguracionRutas $config) {}

    /**
     * @return array{gestor: list<string>, supervisores: list<string>}
     */
    public function para(JornadaCampo $jornada): array
    {
        $ahora = CarbonImmutable::now();
        $roles = $this->config->lista($jornada->empresa_id, 'rutas.alertas.roles_destinatarios');

        $supervisores = DB::table('asignaciones_organizacionales as a')
            ->join('roles as r', 'r.id', '=', 'a.role_id')
            ->join('users as u', 'u.id', '=', 'a.usuario_id')
            ->where('a.empresa_id', $jornada->empresa_id)
            ->where('a.activa', true)
            ->where('a.vigente_desde', '<=', $ahora)
            ->where(fn ($q) => $q->whereNull('a.vigente_hasta')->orWhere('a.vigente_hasta', '>', $ahora))
            ->whereIn('r.name', $roles === [] ? [''] : $roles)
            ->where(function ($q) use ($jornada): void {
                $q->where(fn ($s) => $s->where('a.nivel', 'sucursal')->where('a.sucursal_id', $jornada->sucursal_id));

                if ($jornada->nodo_id !== null) {
                    $q->orWhere(fn ($n) => $n->where('a.nivel', 'nodo')->where('a.nodo_operativo_id', $jornada->nodo_id));
                }
            })
            ->whereNull('u.bloqueado_en')
            ->where('u.id', '<>', $jornada->usuario_id)
            ->orderBy('u.uuid')
            ->distinct()
            ->pluck('u.uuid')
            ->map(fn ($v) => (string) $v)
            ->all();

        // Gestor volante: también su propio gerente/supervisor (sucursales donde está asignado).
        if ($jornada->cobertura_id !== null) {
            $sucursalesVolante = DB::table('asignaciones_organizacionales')->where('empresa_id', $jornada->empresa_id)
                ->where('usuario_id', $jornada->usuario_id)->where('activa', true)->where('nivel', 'sucursal')
                ->where('vigente_desde', '<=', $ahora)->where(fn ($q) => $q->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>', $ahora))
                ->pluck('sucursal_id')->all();

            $propios = DB::table('asignaciones_organizacionales as a')
                ->join('roles as r', 'r.id', '=', 'a.role_id')->join('users as u', 'u.id', '=', 'a.usuario_id')
                ->where('a.empresa_id', $jornada->empresa_id)->where('a.activa', true)->where('a.nivel', 'sucursal')
                ->whereIn('a.sucursal_id', $sucursalesVolante === [] ? [0] : $sucursalesVolante)
                ->where('a.vigente_desde', '<=', $ahora)->where(fn ($q) => $q->whereNull('a.vigente_hasta')->orWhere('a.vigente_hasta', '>', $ahora))
                ->whereIn('r.name', $roles === [] ? [''] : $roles)->whereNull('u.bloqueado_en')->where('u.id', '<>', $jornada->usuario_id)
                ->distinct()->pluck('u.uuid')->map(fn ($v) => (string) $v)->all();

            $supervisores = array_values(array_unique([...$supervisores, ...$propios]));
            sort($supervisores);
        }

        if ($supervisores === []) {
            $responsable = DB::table('sucursales as s')->join('users as u', 'u.id', '=', 's.responsable_usuario_id')
                ->where('s.id', $jornada->sucursal_id)->whereNull('u.bloqueado_en')->where('u.id', '<>', $jornada->usuario_id)
                ->value('u.uuid');
            $supervisores = $responsable === null ? [] : [(string) $responsable];
        }

        $gestor = (string) DB::table('users')->where('id', $jornada->usuario_id)->value('uuid');

        return ['gestor' => [$gestor], 'supervisores' => array_values($supervisores)];
    }
}
