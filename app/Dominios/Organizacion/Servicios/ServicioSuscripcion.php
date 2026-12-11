<?php

declare(strict_types=1);

namespace App\Dominios\Organizacion\Servicios;

use App\Dominios\Organizacion\Enums\EstadoSuscripcion;
use Illuminate\Support\Facades\DB;
use stdClass;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Reglas SaaS: suscripción vigente, módulos activos y límites de recursos.
 *
 * Política: una empresa SIN suscripciones registradas se considera "plan interno"
 * (sin límites; instalaciones propias). En cuanto exista al menos una suscripción,
 * se exige una vigente en estado prueba/activa.
 */
final class ServicioSuscripcion
{
    public function __construct(private readonly ServicioConfiguracion $configuracion) {}

    public function vigente(int $empresaId): ?stdClass
    {
        $fila = DB::table('suscripciones')
            ->where('empresa_id', $empresaId)
            ->whereIn('estado', [EstadoSuscripcion::Prueba->value, EstadoSuscripcion::Activa->value])
            ->where('vigente_desde', '<=', now())
            ->where(fn ($q) => $q->whereNull('vigente_hasta')->orWhere('vigente_hasta', '>', now()))
            ->orderByDesc('vigente_desde')
            ->first();

        return $fila instanceof stdClass ? $fila : null;
    }

    public function tieneSuscripciones(int $empresaId): bool
    {
        return DB::table('suscripciones')->where('empresa_id', $empresaId)->exists();
    }

    public function permiteOperar(int $empresaId): bool
    {
        return ! $this->tieneSuscripciones($empresaId) || $this->vigente($empresaId) !== null;
    }

    /**
     * Un módulo está activo si modulos_empresa lo marca activo; si la empresa no tiene
     * registros de módulos, se toma el plan vigente; sin suscripción ni registros: activo.
     */
    public function moduloActivo(int $empresaId, string $modulo): bool
    {
        $registro = DB::table('modulos_empresa')->where('empresa_id', $empresaId)->where('modulo', $modulo)->value('activo');

        if ($registro !== null) {
            return (bool) $registro;
        }

        if (DB::table('modulos_empresa')->where('empresa_id', $empresaId)->exists()) {
            return false;
        }

        $suscripcion = $this->vigente($empresaId);

        if ($suscripcion === null) {
            return ! $this->tieneSuscripciones($empresaId);
        }

        return DB::table('modulos_plan')->where('plan_id', $suscripcion->plan_id)->where('modulo', $modulo)->exists();
    }

    /**
     * Máximo permitido de un recurso (null = sin límite). La configuración de empresa
     * `saas.limite.<recurso>` prevalece sobre el límite del plan.
     */
    public function limite(int $empresaId, string $recurso): ?int
    {
        $configurado = $this->configuracion->obtener($empresaId, "saas.limite.{$recurso}");

        if (is_int($configurado)) {
            return $configurado;
        }

        $suscripcion = $this->vigente($empresaId);

        if ($suscripcion === null) {
            return null;
        }

        $maximo = DB::table('limites_plan')->where('plan_id', $suscripcion->plan_id)->where('recurso', $recurso)->value('maximo');

        return $maximo === null ? null : (int) $maximo;
    }

    /**
     * @throws HttpException 422 si crear uno más excede el límite.
     */
    public function verificarLimite(int $empresaId, string $recurso, int $usoActual): void
    {
        $limite = $this->limite($empresaId, $recurso);

        if ($limite !== null && $usoActual >= $limite) {
            throw new HttpException(422, "Se alcanzó el límite del plan para {$recurso} ({$limite}).");
        }
    }
}
