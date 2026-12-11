<?php

declare(strict_types=1);

namespace App\Dominios\Riesgos\Enums;

/**
 * Variables que pueden usar las reglas de políticas de riesgo.
 *
 * - Buró: se toman de la última consulta válida de la persona (exitosa o sin hit).
 * - Listas: coincidencias confirmadas/pendientes y bloqueos PLD vigentes.
 * - Solicitud: las aporta quien evalúa (Originación): endeudamiento, edad, antigüedad, etc.
 *   Los nombres coinciden con App\Dominios\Originacion\Enums\VariableEvaluacion cuando existen allá.
 */
enum VariableRiesgo: string
{
    // Buró
    case Score = 'score';
    case PeorAtrasoDias = 'peor_atraso_dias';
    case MopMaximo = 'mop_maximo';
    case Consultas6m = 'consultas_6m';
    case CuentasAbiertas = 'num_cuentas_abiertas';
    case SaldoTotalBuro = 'saldo_total_buro';
    case SinHitBuro = 'sin_hit_buro';
    case HitPld = 'hit_pld';
    // Listas de control
    case EnListaControl = 'en_lista_control';
    case CoincidenciasPendientes = 'coincidencias_pendientes';
    // Aportadas por la solicitud
    case Endeudamiento = 'endeudamiento';
    case RatioCuotaIngreso = 'ratio_cuota_ingreso';
    case Edad = 'edad';
    case AntiguedadNegocioMeses = 'antiguedad_negocio_meses';
    case AniosResidencia = 'anios_residencia';
    case MontoSolicitado = 'monto_solicitado';
    case CicloCliente = 'ciclo_cliente';

    /** Variables que el dominio Riesgos obtiene por sí mismo (no se aceptan del llamador). */
    public function esPropia(): bool
    {
        return in_array($this, [
            self::Score, self::PeorAtrasoDias, self::MopMaximo, self::Consultas6m, self::CuentasAbiertas,
            self::SaldoTotalBuro, self::SinHitBuro, self::HitPld, self::EnListaControl, self::CoincidenciasPendientes,
        ], true);
    }

    /**
     * @return list<string>
     */
    public static function valores(): array
    {
        return array_map(fn (self $c) => $c->value, self::cases());
    }
}
