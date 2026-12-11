<?php

namespace App\Dominios\Originacion\Http\Recursos;

use App\Dominios\Originacion\Modelos\AvalSolicitud;
use App\Dominios\Originacion\Modelos\Contrapropuesta;
use App\Dominios\Originacion\Modelos\Dictamen;
use App\Dominios\Originacion\Modelos\EstudioSocioeconomico;
use App\Dominios\Originacion\Modelos\EvaluacionCrediticia;
use App\Dominios\Originacion\Modelos\Garantia;
use App\Dominios\Originacion\Modelos\HistorialEstadoSolicitud;
use App\Dominios\Originacion\Modelos\ResultadoReglaEvaluacion;
use App\Dominios\Originacion\Modelos\VerificacionSolicitud;
use App\Dominios\Originacion\Modelos\VisitaInvestigacion;
use App\Models\User;
use App\Nucleo\Rendimiento\PrecargaUuids;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * Representación pública de los sub-recursos de la solicitud: uuid (nunca id interno), decimales
 * como cadena, fechas ISO-8601.
 */
final class Presentador
{
    public static function dec(?BigDecimal $v): ?string
    {
        return $v === null ? null : (string) $v;
    }

    public static function uuidUsuario(?int $id): ?string
    {
        if ($id === null) {
            return null;
        }

        return PrecargaUuids::uuid('users', $id, fn () => User::query()->whereKey($id)->value('uuid'));
    }

    /**
     * @return array<string, mixed>
     */
    public static function evaluacion(EvaluacionCrediticia $e): array
    {
        return [
            'uuid' => $e->uuid,
            'numero' => $e->numero,
            'evaluado_por' => self::uuidUsuario($e->evaluado_por),
            'ingreso_total_mensual' => self::dec($e->ingreso_total_mensual),
            'egreso_total_mensual' => self::dec($e->egreso_total_mensual),
            'ingreso_disponible_mensual' => self::dec($e->ingreso_disponible_mensual),
            'frecuencia' => $e->frecuencia->value,
            'cuota_periodica' => self::dec($e->cuota_periodica),
            'cuota_mensual_equivalente' => self::dec($e->cuota_mensual_equivalente),
            'ratio_maximo_cuota_ingreso' => self::dec($e->ratio_maximo_cuota_ingreso),
            'incluir_deudas_en_egresos' => $e->incluir_deudas_en_egresos,
            'capacidad_pago_mensual' => self::dec($e->capacidad_pago_mensual),
            'ratio_cuota_ingreso' => self::dec($e->ratio_cuota_ingreso),
            'cumple_capacidad' => $e->cumple_capacidad,
            'puntaje_total' => $e->puntaje_total,
            'puntaje_minimo_sugerir_aprobar' => $e->puntaje_minimo_sugerir_aprobar,
            'decision_reglas' => $e->decision_reglas->value,
            'decision_sugerida' => $e->decision_sugerida->value,
            'riesgo' => self::riesgo($e),
            'consulta_buro' => self::uuidDe('consultas_buro', $e->consulta_buro_id),
            'evaluado_en' => $e->evaluado_en->toIso8601String(),
            'reglas' => $e->relationLoaded('resultadosReglas') ? $e->resultadosReglas->map(fn (ResultadoReglaEvaluacion $r) => [
                'clave' => $r->clave,
                'version' => $r->version,
                'valor_observado' => self::dec($r->valor_observado),
                'cumplida' => $r->cumplida,
                'puntaje_aplicado' => $r->puntaje_aplicado,
                'decision_sugerida' => $r->decision_sugerida,
            ])->values()->all() : null,
        ];
    }

    /**
     * Resumen para dictamen y comité: sugerencia combinada, pre-scoring y resultado de Riesgos.
     *
     * @return array<string, mixed>
     */
    public static function resumenEvaluacion(EvaluacionCrediticia $e): array
    {
        return [
            'uuid' => $e->uuid,
            'numero' => $e->numero,
            'cumple_capacidad' => $e->cumple_capacidad,
            'decision_reglas' => $e->decision_reglas->value,
            'decision_sugerida' => $e->decision_sugerida->value,
            'riesgo' => self::riesgo($e),
            'evaluado_en' => $e->evaluado_en->toIso8601String(),
        ];
    }

    /**
     * Resultado del motor de políticas de Riesgos guardado en la evaluación (lo ven dictamen y comité).
     *
     * @return array<string, mixed>
     */
    public static function riesgo(EvaluacionCrediticia $e): array
    {
        return [
            'evaluacion_riesgo' => self::uuidDe('evaluaciones_riesgo', $e->evaluacion_riesgo_id),
            'politica' => [
                'uuid' => self::uuidDe('politicas_riesgo', $e->politica_riesgo_id),
                'clave' => $e->politica_riesgo_clave,
                'version' => $e->politica_riesgo_version,
            ],
            'resultado' => $e->resultado_riesgo->value,
            'motivos' => $e->motivos_riesgo,
            'score_buro' => $e->score_buro,
            'consulta_buro' => self::uuidDe('consultas_buro', $e->consulta_buro_id),
        ];
    }

    /** uuid público de una fila de otra tabla de la empresa (FK compuesta garantiza la empresa). */
    public static function uuidDe(string $tabla, ?int $id): ?string
    {
        if ($id === null) {
            return null;
        }

        return PrecargaUuids::uuid($tabla, $id, fn () => DB::table($tabla)->where('id', $id)->value('uuid'));
    }

    /**
     * @return array<string, mixed>
     */
    public static function visita(VisitaInvestigacion $v): array
    {
        $coordenadas = $v->coordenadas();

        return [
            'uuid' => $v->uuid,
            'tipo' => $v->tipo,
            'estado' => $v->estado,
            'programada_para' => $v->programada_para->toIso8601String(),
            'investigador' => self::uuidUsuario($v->investigador_usuario_id),
            'realizada_en' => $v->realizada_en?->toIso8601String(),
            'resultado' => $v->resultado,
            'observaciones' => $v->observaciones,
            'ubicacion' => $coordenadas,
            'precision_metros' => self::dec($v->precision_metros),
            'origen_ubicacion' => $v->origen_ubicacion,
            'distancia_domicilio_metros' => self::dec($v->distancia_domicilio_metros),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function estudio(EstudioSocioeconomico $e): array
    {
        $datos = ['uuid' => $e->uuid];
        foreach (EstudioSocioeconomico::CAMPOS as $campo) {
            $valor = $e->getAttribute($campo);
            $datos[$campo] = $valor instanceof BigDecimal ? (string) $valor : $valor;
        }

        return $datos;
    }

    /**
     * @return array<string, mixed>
     */
    public static function dictamen(Dictamen $d): array
    {
        return [
            'uuid' => $d->uuid,
            'analista' => self::uuidUsuario($d->analista_usuario_id),
            'recomendacion' => $d->recomendacion,
            'monto_propuesto' => self::dec($d->monto_propuesto),
            'plazo_propuesto' => $d->plazo_propuesto,
            'frecuencia_propuesta' => $d->frecuencia_propuesta?->value,
            'condiciones_propuestas' => $d->condiciones_propuestas,
            'justificacion' => $d->justificacion,
            'dictaminado_en' => $d->dictaminado_en->toIso8601String(),
            // Evaluación sobre la que se dictaminó (con el resultado de Riesgos).
            'evaluacion' => ($ev = EvaluacionCrediticia::query()->find($d->evaluacion_crediticia_id)) === null ? null : self::resumenEvaluacion($ev),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function contrapropuesta(Contrapropuesta $c): array
    {
        return [
            'uuid' => $c->uuid,
            'propuesta_por' => self::uuidUsuario($c->propuesta_por),
            'monto' => self::dec($c->monto),
            'plazo' => $c->plazo,
            'frecuencia' => $c->frecuencia->value,
            'periodos_gracia' => $c->periodos_gracia,
            'fecha_desembolso_estimada' => $c->fecha_desembolso_estimada->format('Y-m-d'),
            'fecha_primer_pago_estimada' => $c->fecha_primer_pago_estimada?->format('Y-m-d'),
            'tasa_anual' => self::dec($c->tasa_anual),
            'cuota_periodica' => self::dec($c->cuota_periodica),
            'total_pagos' => self::dec($c->total_pagos),
            'cat_porcentaje' => self::dec($c->cat_porcentaje),
            'motivo' => $c->motivo,
            'estado' => $c->estado,
            'respondida_en' => $c->respondida_en?->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function aval(AvalSolicitud $a): array
    {
        return ['uuid' => $a->uuid, 'persona' => $a->persona->uuid, 'nombre' => $a->persona->nombre_completo, 'tipo' => $a->tipo, 'vigente' => $a->vigente];
    }

    /**
     * @return array<string, mixed>
     */
    public static function garantia(Garantia $g): array
    {
        return [
            'uuid' => $g->uuid, 'tipo' => $g->tipo, 'descripcion' => $g->descripcion,
            'valor_estimado' => self::dec($g->valor_estimado), 'valor_avaluo' => self::dec($g->valor_avaluo),
            'moneda' => $g->moneda, 'vigente' => $g->vigente,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function historial(HistorialEstadoSolicitud $h): array
    {
        return [
            'estado_anterior' => $h->estado_anterior?->value,
            'estado_nuevo' => $h->estado_nuevo->value,
            'usuario' => self::uuidUsuario($h->usuario_id),
            'motivo' => $h->motivo,
            'metadatos' => $h->metadatos,
            'ocurrido_en' => $h->ocurrido_en->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function verificacion(VerificacionSolicitud $v): array
    {
        return [
            'tipo' => $v->tipo->value,
            'momento' => $v->momento->value,
            'resultado' => $v->resultado->value,
            'detalle' => $v->detalle,
            'verificado_en' => $v->verificado_en->toIso8601String(),
        ];
    }
}
