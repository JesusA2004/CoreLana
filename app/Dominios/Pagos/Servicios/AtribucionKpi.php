<?php

declare(strict_types=1);

namespace App\Dominios\Pagos\Servicios;

use App\Dominios\Creditos\Enums\RolAsignacionCartera;
use App\Dominios\Creditos\Modelos\AsignacionCartera;
use App\Dominios\Creditos\Modelos\Credito;
use App\Dominios\Pagos\Enums\CanalPago;
use App\Dominios\Rutas\Enums\RolAsignacionRuta;
use App\Dominios\Rutas\Modelos\Ruta;
use App\Dominios\Rutas\Servicios\ResolutorCoberturaRuta;
use App\Dominios\Rutas\Servicios\ServicioRutas;
use App\Models\User;
use DateTimeInterface;

/**
 * Atribución de KPI de un pago (CLAUDE.md «Caja por persona y KPIs por persona»):
 *  - ruta_id: ruta del crédito al cobrar.
 *  - gestor_vigente_id: titular de la ruta en ese instante (historial de Rutas); sin ruta, el titular
 *    vigente de la cartera (asignaciones_cartera). KPI de la RUTA.
 *  - gestor_operativo_id: quien operó. En campo es el operador (el volante si cubre la ruta); en
 *    caja/banco, quien opera la ruta en ese instante (ResolutorCoberturaRuta::gestorOperativo).
 *  - cobertura_id: cobertura vigente (en campo, solo si el operador es su volante).
 */
final class AtribucionKpi
{
    public function __construct(
        private readonly ResolutorCoberturaRuta $coberturas,
        private readonly ServicioRutas $rutas,
    ) {}

    /**
     * @return array{ruta_id: int|null, cobertura_id: int|null, gestor_vigente_id: int|null, gestor_operativo_id: int|null}
     */
    public function resolver(Credito $credito, ?User $operador, CanalPago $canal, DateTimeInterface $instante): array
    {
        $enCampo = $canal === CanalPago::Campo && $operador !== null;
        $ruta = $credito->ruta_id !== null ? Ruta::query()->find($credito->ruta_id) : null;

        if ($ruta === null) {
            $titular = AsignacionCartera::query()->where('credito_id', $credito->id)
                ->where('rol', RolAsignacionCartera::Titular->value)
                ->where('vigente_desde', '<=', $instante)
                ->where(fn ($q) => $q->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>', $instante))
                ->orderByDesc('vigente_desde')->value('usuario_id');
            $titular = $titular === null ? null : (int) $titular;

            return [
                'ruta_id' => null,
                'cobertura_id' => null,
                'gestor_vigente_id' => $titular,
                'gestor_operativo_id' => $enCampo ? $operador->id : $titular,
            ];
        }

        $cobertura = $this->coberturas->coberturaVigente($ruta, $instante);
        $vigente = $this->rutas->gestorVigente($ruta, $instante, RolAsignacionRuta::Titular) ?? $ruta->gestor_titular_id;

        if ($enCampo) {
            return [
                'ruta_id' => $ruta->id,
                'cobertura_id' => $cobertura !== null && $cobertura->gestor_volante_id === $operador->id ? $cobertura->id : null,
                'gestor_vigente_id' => $vigente,
                'gestor_operativo_id' => $operador->id,
            ];
        }

        return [
            'ruta_id' => $ruta->id,
            'cobertura_id' => $cobertura?->id,
            'gestor_vigente_id' => $vigente,
            'gestor_operativo_id' => $this->coberturas->gestorOperativo($ruta, $instante) ?? $vigente,
        ];
    }
}
