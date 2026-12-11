<?php

namespace App\Dominios\Originacion\Enums;

/**
 * Variables disponibles para las reglas de pre-scoring (reglas_evaluacion.variable).
 */
enum VariableEvaluacion: string
{
    case RatioCuotaIngreso = 'ratio_cuota_ingreso';
    case IngresoDisponible = 'ingreso_disponible';
    case IngresoTotal = 'ingreso_total';
    case MontoSolicitado = 'monto_solicitado';
    case Plazo = 'plazo';
    case CicloCliente = 'ciclo_cliente';
    case Edad = 'edad';
    case AntiguedadNegocioMeses = 'antiguedad_negocio_meses';
    case AniosResidencia = 'anios_residencia';
    case DependientesEconomicos = 'dependientes_economicos';
    case DistanciaVisitaMetros = 'distancia_visita_metros';
    case VisitasNegativas = 'visitas_negativas';
}
