<?php

namespace App\Dominios\Originacion\Servicios;

use App\Dominios\MotorFinanciero\Datos\CargoInicialCalculado;
use App\Dominios\Originacion\Datos\ResultadoSimulacionOriginacion;
use App\Dominios\Originacion\Http\Recursos\Presentador;
use App\Dominios\Originacion\Modelos\ConceptoCondicionAprobada;
use App\Dominios\Originacion\Modelos\ConceptoCuotaPreliminar;
use App\Dominios\Originacion\Modelos\CondicionesAprobadas;
use App\Dominios\Originacion\Modelos\Contrapropuesta;
use App\Dominios\Originacion\Modelos\CuotaPreliminar;
use App\Dominios\Originacion\Modelos\SolicitudCredito;
use App\Dominios\Productos\Modelos\CargoProducto;
use App\Dominios\Productos\Modelos\ConceptoConfigurable;
use App\Dominios\Productos\Modelos\SeguroProducto;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Illuminate\Support\Carbon;

/**
 * Persiste el snapshot inmutable de condiciones aprobadas a partir de la simulación del Motor
 * con la versión de producto de la solicitud: tasa y regla aplicada, moratoria, IVA, cargos y
 * seguros resueltos, CAT y tabla preliminar (filas en tabla_preliminar_cuotas/_conceptos).
 */
final class RegistroCondicionesAprobadas
{
    public function registrar(SolicitudCredito $s, ResultadoSimulacionOriginacion $r, string $instancia, ?int $aprobadorId, ?Contrapropuesta $contrapropuesta): CondicionesAprobadas
    {
        $v = $r->version;
        $t = $r->tabla;
        $p = $r->parametros;
        $primera = $t->cuotas[0];

        $condiciones = CondicionesAprobadas::create([
            'solicitud_credito_id' => $s->id,
            'version_producto_id' => $v->id,
            'contrapropuesta_id' => $contrapropuesta?->id,
            'instancia_aprobacion' => $instancia,
            'origen_credito' => $s->origen_credito,
            'promotor_usuario_id' => $s->promotor_usuario_id,
            'coordinador_usuario_id' => $s->coordinador_usuario_id,
            'fuente_fondeo_id' => $s->fuente_fondeo_id,
            'grupo_id' => $s->grupo_id,
            'monto' => $t->montoSolicitado,
            'principal' => $t->principal,
            'desembolso_neto' => $t->desembolsoNeto,
            'plazo' => $p->calendario->plazo,
            'frecuencia' => $p->calendario->frecuencia,
            'periodos_gracia' => $p->gracia === null ? 0 : $p->gracia->periodos,
            'metodo_amortizacion' => $p->metodo->value,
            'convencion_dias' => $p->convencion->value,
            'fecha_desembolso_estimada' => $p->calendario->fechaDesembolso->format('Y-m-d'),
            'fecha_primer_pago_estimada' => $primera->fechaVencimiento->format('Y-m-d'),
            'tasa_anual' => $r->regla->tasaAnual,
            'regla_tasa_id' => (string) $r->regla->id,
            'regla_tasa_descripcion' => $r->descripcionRegla,
            'tasa_moratoria_anual' => Decimal::tasa($r->moratorio->tasaAnualEfectiva),
            'base_moratorio' => $r->moratorio->base->value,
            'iva_tasa' => $v->iva_tasa,
            'iva_sobre_interes' => $v->iva_sobre_interes,
            'iva_sobre_moratorios' => $v->iva_sobre_moratorios,
            'cuota_nivelada' => $t->cuotaNivelada,
            'total_capital' => $t->totales->capital,
            'total_interes' => $t->totales->interes,
            'total_iva' => $t->totales->totalIva,
            'total_conceptos' => Decimal::sumar($t->totales->conceptos)->toScale(2),
            'total_pagos' => $t->totales->totalPagos,
            'cargos_iniciales' => $t->totales->cargosIniciales,
            'iva_cargos_iniciales' => $t->totales->ivaCargosIniciales,
            'cat' => $r->cat === null ? null : Decimal::tasa($r->cat->cat),
            'cat_porcentaje' => $r->cat?->catPorcentaje,
            'nota_cat' => mb_substr($r->notaCat, 0, 500),
            'aprobado_por' => $aprobadorId,
            'aprobado_en' => Carbon::now(),
        ]);

        /** @var array<string, CargoInicialCalculado> $iniciales */
        $iniciales = [];
        foreach ($t->cargosIniciales as $ci) {
            $iniciales[$ci->concepto->codigo] = $ci;
        }

        foreach ([...$v->cargos->all(), ...$v->seguros->all()] as $c) {
            /** @var ConceptoConfigurable $c */
            $inicial = $iniciales[$c->clave] ?? null;
            ConceptoCondicionAprobada::create([
                'condiciones_aprobadas_id' => $condiciones->id,
                'codigo' => $c->clave,
                'nombre' => $c->nombre,
                'clase' => $c instanceof SeguroProducto ? 'seguro' : 'cargo',
                'tipo_concepto' => $c instanceof CargoProducto ? $c->tipo_concepto->value : 'seguro',
                'momento' => $c->momento->value,
                'forma_cobro' => $c->forma_cobro->value,
                'tipo_calculo' => $c->tipo_calculo->value,
                'monto' => $c->monto,
                'tasa' => $c->tasa,
                'aplica_iva' => $c->aplica_iva,
                'monto_inicial' => $inicial?->concepto->monto,
                'iva_inicial' => $inicial?->concepto->iva,
            ]);
        }

        foreach ($t->cuotas as $c) {
            $cuota = CuotaPreliminar::create([
                'condiciones_aprobadas_id' => $condiciones->id,
                'numero' => $c->numero,
                'fecha_inicio' => $c->fechaInicio->format('Y-m-d'),
                'fecha_vencimiento' => $c->fechaVencimiento->format('Y-m-d'),
                'dias' => $c->dias,
                'saldo_inicial' => $c->saldoInicial,
                'capital' => $c->capital,
                'interes' => $c->interes,
                'iva_interes' => $c->ivaInteres,
                'conceptos' => $c->montoConceptos()->toScale(2),
                'iva_conceptos' => $c->ivaConceptos()->toScale(2),
                'total' => $c->total,
                'saldo_final' => $c->saldoFinal,
                'interes_capitalizado' => $c->interesCapitalizado,
                'es_gracia' => $c->esGracia,
            ]);
            foreach ($c->conceptos as $mc) {
                ConceptoCuotaPreliminar::create([
                    'tabla_preliminar_cuota_id' => $cuota->id,
                    'codigo' => $mc->codigo,
                    'tipo_concepto' => $mc->tipo->value,
                    'monto' => $mc->monto,
                    'iva' => $mc->iva,
                ]);
            }
        }

        return $condiciones;
    }

    /**
     * Arreglo público de las condiciones (decimales como cadena).
     *
     * @return array<string, mixed>
     */
    public static function aArreglo(CondicionesAprobadas $c, bool $conTabla = true): array
    {
        $s = fn (?BigDecimal $x) => $x === null ? null : (string) $x;
        $datos = [
            'uuid' => $c->uuid,
            'version_producto_uuid' => Presentador::uuidDe('versiones_producto', $c->version_producto_id),
            'instancia_aprobacion' => $c->instancia_aprobacion,
            'origen_credito' => $c->origen_credito,
            'fuente_fondeo_uuid' => Presentador::uuidDe('fuentes_fondeo', $c->fuente_fondeo_id),
            'grupo_uuid' => Presentador::uuidDe('grupos_solidarios', $c->grupo_id),
            'monto' => $s($c->monto),
            'principal' => $s($c->principal),
            'desembolso_neto' => $s($c->desembolso_neto),
            'plazo' => $c->plazo,
            'frecuencia' => $c->frecuencia->value,
            'periodos_gracia' => $c->periodos_gracia,
            'metodo_amortizacion' => $c->metodo_amortizacion,
            'convencion_dias' => $c->convencion_dias,
            'fecha_desembolso_estimada' => $c->fecha_desembolso_estimada->format('Y-m-d'),
            'fecha_primer_pago_estimada' => $c->fecha_primer_pago_estimada->format('Y-m-d'),
            'tasa_anual' => $s($c->tasa_anual),
            'regla_tasa_id' => $c->regla_tasa_id,
            'regla_tasa_descripcion' => $c->regla_tasa_descripcion,
            'tasa_moratoria_anual' => $s($c->tasa_moratoria_anual),
            'base_moratorio' => $c->base_moratorio,
            'iva_tasa' => $s($c->iva_tasa),
            'iva_sobre_interes' => $c->iva_sobre_interes,
            'iva_sobre_moratorios' => $c->iva_sobre_moratorios,
            'cuota_nivelada' => $s($c->cuota_nivelada),
            'total_capital' => $s($c->total_capital),
            'total_interes' => $s($c->total_interes),
            'total_iva' => $s($c->total_iva),
            'total_conceptos' => $s($c->total_conceptos),
            'total_pagos' => $s($c->total_pagos),
            'cargos_iniciales' => $s($c->cargos_iniciales),
            'iva_cargos_iniciales' => $s($c->iva_cargos_iniciales),
            'cat' => $s($c->cat),
            'cat_porcentaje' => $s($c->cat_porcentaje),
            'nota_cat' => $c->nota_cat,
            'aprobado_en' => $c->aprobado_en->toIso8601String(),
            'conceptos' => $c->conceptos->map(fn (ConceptoCondicionAprobada $k) => [
                'codigo' => $k->codigo, 'nombre' => $k->nombre, 'clase' => $k->clase, 'tipo_concepto' => $k->tipo_concepto,
                'momento' => $k->momento, 'forma_cobro' => $k->forma_cobro, 'tipo_calculo' => $k->tipo_calculo,
                'monto' => $s($k->monto), 'tasa' => $s($k->tasa), 'aplica_iva' => $k->aplica_iva,
                'monto_inicial' => $s($k->monto_inicial), 'iva_inicial' => $s($k->iva_inicial),
            ])->values()->all(),
        ];
        if ($conTabla) {
            $datos['tabla_preliminar'] = $c->cuotas->map(fn (CuotaPreliminar $q) => [
                'numero' => $q->numero,
                'fecha_inicio' => $q->fecha_inicio->format('Y-m-d'),
                'fecha_vencimiento' => $q->fecha_vencimiento->format('Y-m-d'),
                'dias' => $q->dias,
                'saldo_inicial' => (string) $q->saldo_inicial,
                'capital' => (string) $q->capital,
                'interes' => (string) $q->interes,
                'iva_interes' => (string) $q->iva_interes,
                'conceptos' => (string) $q->conceptos,
                'iva_conceptos' => (string) $q->iva_conceptos,
                'total' => (string) $q->total,
                'saldo_final' => (string) $q->saldo_final,
                'es_gracia' => $q->es_gracia,
            ])->values()->all();
        }

        return $datos;
    }
}
