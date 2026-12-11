<?php

declare(strict_types=1);

namespace App\Dominios\Comunicaciones\Contratos;

use App\Dominios\Comunicaciones\Datos\CuotaParaRecordatorio;
use App\Dominios\Comunicaciones\Datos\FiltroAudienciaRecordatorio;
use App\Dominios\Comunicaciones\Servicios\ConsultaCuotasParaRecordatorioNula;
use Carbon\CarbonImmutable;
use Illuminate\Container\Attributes\Bind;

/**
 * Fuente de cuotas por vencer / vencidas para los recordatorios programables.
 *
 * Implementación por defecto: ConsultaCuotasParaRecordatorioNula (no devuelve nada) hasta
 * que Créditos registre la suya: $app->bind(ConsultaCuotasParaRecordatorio::class, SuImpl::class).
 *
 * Contrato:
 *  - Se invoca con la empresa en contexto (ContextoEmpresa); solo cuotas de esa empresa.
 *  - Debe aplicar el filtro (Comunicaciones vuelve a verificarlo como defensa).
 *  - Debe ser perezoso (LazyCollection / generator con cursor o chunks): audiencias grandes.
 *  - Solo cuotas con saldo exigible > 0 de créditos no liquidados/castigados (salvo que
 *    estadosCredito lo pida explícitamente).
 */
#[Bind(ConsultaCuotasParaRecordatorioNula::class)]
interface ConsultaCuotasParaRecordatorio
{
    /**
     * @param  CarbonImmutable  $fechaReferencia  día local de la empresa de la corrida
     * @return iterable<CuotaParaRecordatorio>
     */
    public function cuotas(FiltroAudienciaRecordatorio $filtro, CarbonImmutable $fechaReferencia): iterable;
}
