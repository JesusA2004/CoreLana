<?php

declare(strict_types=1);

namespace App\Dominios\Cobranza\Servicios;

use App\Dominios\Cobranza\Enums\OrigenCartera;
use App\Dominios\Creditos\Enums\EstadoCredito;
use App\Dominios\Creditos\Enums\RolAsignacionCartera;
use App\Dominios\Rutas\Enums\EstadoCobertura;
use App\Dominios\Rutas\Enums\RolAsignacionRuta;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Dominios\Rutas\Servicios\ResolutorCoberturaRuta;
use App\Models\User;
use App\Nucleo\Tenancy\ContextoEmpresa;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Créditos activos (vigente/vencido) que un gestor trabaja en un instante:
 *
 *  1. titular: asignación titular vigente (asignaciones_cartera de Créditos), excepto los de rutas donde está
 *     suspendido por una cobertura de ausencia (incapacidad, vacaciones…: los opera el volante).
 *  2. cobertura: si `cobranza.cola.volante_ve_ruta_completa` = true, todos los créditos de las rutas que cubre
 *     hoy como volante (ResolutorCoberturaRuta::rutasQueOperaHoy). Por omisión es false: el volante ve la
 *     cartera de la sucursal en consulta, pero COBRA lo que el gerente le asigna (CLAUDE.md).
 *  3. tarea: cuentas asignadas por el gerente (asignaciones_tarea_cobranza vigente con desde ≤ instante < hasta;
 *     si la tarea está ligada a una cobertura, la cobertura debe seguir vigente).
 * Si un crédito llega por varios orígenes gana el primero (titular > cobertura > tarea).
 */
final class CarteraGestor
{
    public function __construct(
        private readonly ResolutorCoberturaRuta $coberturas,
        private readonly ConfiguracionCobranza $config,
        private readonly ContextoEmpresa $contexto,
    ) {}

    /**
     * @return array<int, OrigenCartera> credito_id => origen
     */
    public function creditosDe(User $gestor, ?CarbonImmutable $instante = null): array
    {
        $instante ??= CarbonImmutable::now();
        $activos = [EstadoCredito::Vigente->value, EstadoCredito::Vencido->value];
        $resultado = [];

        $titulares = DB::table('asignaciones_cartera as a')->join('creditos as c', 'c.id', '=', 'a.credito_id')
            ->where('a.empresa_id', $this->contexto->idRequerido())
            ->where('a.usuario_id', $gestor->id)->where('a.rol', RolAsignacionCartera::Titular->value)->whereNull('a.vigente_hasta')
            ->whereIn('c.estado', $activos)
            ->orderBy('c.id')->get(['c.id', 'c.ruta_id']);
        $suspendida = [];
        foreach ($titulares as $t) {
            $rutaId = $t->ruta_id !== null ? (int) $t->ruta_id : null;
            if ($rutaId !== null && ! array_key_exists($rutaId, $suspendida)) {
                $ruta = Ruta::query()->find($rutaId);
                $suspendida[$rutaId] = $ruta !== null && $this->coberturas->gestorSuspendido($ruta, $gestor->id, $instante);
            }
            if ($rutaId === null || ! $suspendida[$rutaId]) {
                $resultado[(int) $t->id] = OrigenCartera::Titular;
            }
        }

        if ($this->config->booleano('cobranza.cola.volante_ve_ruta_completa')) {
            $rutas = [];
            foreach ($this->coberturas->rutasQueOperaHoy($gestor, $instante) as $r) {
                if ($r['rol'] === RolAsignacionRuta::Volante) {
                    $rutas[] = $r['ruta']->id;
                }
            }
            if ($rutas !== []) {
                foreach (DB::table('creditos')->where('empresa_id', $this->contexto->idRequerido())->whereIn('ruta_id', $rutas)->whereIn('estado', $activos)->orderBy('id')->pluck('id') as $id) {
                    $resultado[(int) $id] ??= OrigenCartera::Cobertura;
                }
            }
        }

        $tareas = DB::table('asignaciones_tarea_cobranza as t')->join('creditos as c', 'c.id', '=', 't.credito_id')
            ->leftJoin('coberturas_ruta as cb', 'cb.id', '=', 't.cobertura_id')
            ->where('t.empresa_id', $this->contexto->idRequerido())->where('t.volante_id', $gestor->id)->where('t.estado', 'vigente')
            ->where('t.desde', '<=', $instante)->where('t.hasta', '>', $instante)
            ->whereIn('c.estado', $activos)
            ->where(fn ($q) => $q->whereNull('t.cobertura_id')->orWhere(fn ($w) => $w->whereNotNull('cb.autorizada_por')
                ->whereIn('cb.estado', [EstadoCobertura::Programada->value, EstadoCobertura::Activa->value])
                ->where('cb.desde', '<=', $instante)->where(fn ($h) => $h->whereNull('cb.hasta')->orWhere('cb.hasta', '>', $instante))))
            ->orderBy('c.id')->pluck('c.id');
        foreach ($tareas as $id) {
            $resultado[(int) $id] ??= OrigenCartera::Tarea;
        }

        return $resultado;
    }
}
