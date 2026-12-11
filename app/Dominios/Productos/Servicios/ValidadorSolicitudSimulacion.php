<?php

namespace App\Dominios\Productos\Servicios;

use App\Dominios\Productos\Datos\SolicitudSimulacion;
use App\Dominios\Productos\Modelos\VersionProducto;

/**
 * Valida una solicitud (simulación u originación) contra los rangos y la elegibilidad de
 * una versión. Rangos INCLUSIVOS: monto_minimo <= monto <= monto_maximo; igual plazo y edad.
 * Solo valida; no calcula.
 */
final class ValidadorSolicitudSimulacion
{
    /**
     * @return array<string, list<string>>
     */
    public function errores(VersionProducto $v, SolicitudSimulacion $s): array
    {
        $v->loadMissing('politica');
        $e = [];

        if ($v->monto_minimo !== null && $s->monto->isLessThan($v->monto_minimo)) {
            $e['monto'][] = "El monto es menor al mínimo del producto ({$v->monto_minimo->toScale(2)}).";
        }
        if ($v->monto_maximo !== null && $s->monto->isGreaterThan($v->monto_maximo)) {
            $e['monto'][] = "El monto es mayor al máximo del producto ({$v->monto_maximo->toScale(2)}).";
        }
        if ($v->plazo_minimo !== null && $s->plazo < $v->plazo_minimo) {
            $e['plazo'][] = "El plazo es menor al mínimo del producto ({$v->plazo_minimo} periodos).";
        }
        if ($v->plazo_maximo !== null && $s->plazo > $v->plazo_maximo) {
            $e['plazo'][] = "El plazo es mayor al máximo del producto ({$v->plazo_maximo} periodos).";
        }
        if (! in_array($s->frecuencia->value, $v->frecuencias, true)) {
            $e['frecuencia'][] = 'La frecuencia no está permitida por el producto.';
        }
        if ($s->periodosGracia > $v->periodos_gracia_max) {
            $e['periodos_gracia'][] = "El producto permite a lo más {$v->periodos_gracia_max} periodos de gracia.";
        } elseif ($s->periodosGracia > 0 && $s->periodosGracia >= $s->plazo) {
            $e['periodos_gracia'][] = 'Los periodos de gracia deben ser menores que el plazo.';
        }
        if ($s->fechaPrimerPago !== null) {
            $diasPeriodo = (int) ceil(365 / $s->frecuencia->periodosPorAnio());
            $maximo = $s->fechaDesembolso->modify('+'.($diasPeriodo + $v->dias_gracia_primer_pago_max).' days');
            if ($s->fechaPrimerPago <= $s->fechaDesembolso) {
                $e['fecha_primer_pago'][] = 'La fecha del primer pago debe ser posterior al desembolso.';
            } elseif ($s->fechaPrimerPago > $maximo) {
                $e['fecha_primer_pago'][] = "La fecha del primer pago excede el periodo más {$v->dias_gracia_primer_pago_max} días de gracia permitidos.";
            }
        }

        $p = $v->politica;
        if ($p !== null) {
            if ($p->max_exposicion !== null && $s->monto->isGreaterThan($p->max_exposicion)) {
                $e['monto'][] = 'El monto excede la exposición máxima por cliente del producto.';
            }
            if ($s->edad !== null && $p->edad_minima !== null && $s->edad < $p->edad_minima) {
                $e['cliente.edad'][] = "La edad mínima del producto es {$p->edad_minima} años.";
            }
            if ($s->edad !== null && $p->edad_maxima !== null && $s->edad > $p->edad_maxima) {
                $e['cliente.edad'][] = "La edad máxima del producto es {$p->edad_maxima} años.";
            }
            if ($s->ciclo !== null && $p->ciclo_minimo !== null && $s->ciclo < $p->ciclo_minimo) {
                $e['cliente.ciclo'][] = "El producto requiere ciclo mínimo {$p->ciclo_minimo}.";
            }
            if ($s->antiguedadMeses !== null && $p->antiguedad_minima_meses !== null && $s->antiguedadMeses < $p->antiguedad_minima_meses) {
                $e['cliente.antiguedad_meses'][] = "El producto requiere antigüedad mínima de {$p->antiguedad_minima_meses} meses.";
            }
            if ($s->ingresoMensual !== null && $p->ingreso_minimo_mensual !== null && $s->ingresoMensual->isLessThan($p->ingreso_minimo_mensual)) {
                $e['cliente.ingreso_mensual'][] = "El producto requiere ingreso mensual mínimo de {$p->ingreso_minimo_mensual->toScale(2)}.";
            }
            if ($s->segmento !== null && $p->segmentos_permitidos !== null && ! in_array($s->segmento, $p->segmentos_permitidos, true)) {
                $e['cliente.segmento'][] = 'El segmento del cliente no es elegible para el producto.';
            }
        }

        return $e;
    }
}
