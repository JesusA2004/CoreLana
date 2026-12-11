<?php

namespace App\Dominios\Originacion\Datos;

use App\Dominios\MotorFinanciero\Datos\ParametrosMoratorio;
use App\Dominios\MotorFinanciero\Datos\ParametrosTabla;
use App\Dominios\MotorFinanciero\Datos\ReglaTasa;
use App\Dominios\MotorFinanciero\Datos\ResultadoCat;
use App\Dominios\MotorFinanciero\Datos\TablaAmortizacion;
use App\Dominios\Productos\Modelos\VersionProducto;
use Brick\Math\BigDecimal;

/**
 * Resultado de simular con una versión CONCRETA de producto (la fijada en la solicitud).
 * Todo cálculo proviene del Motor Financiero.
 */
final readonly class ResultadoSimulacionOriginacion
{
    public function __construct(
        public VersionProducto $version,
        public ReglaTasa $regla,
        public string $descripcionRegla,
        public ParametrosTabla $parametros,
        public TablaAmortizacion $tabla,
        public ParametrosMoratorio $moratorio,
        public ?ResultadoCat $cat,
        public string $notaCat,
    ) {}

    /** Mayor total de cuota de la tabla (base conservadora de la capacidad de pago). */
    public function cuotaMaxima(): BigDecimal
    {
        $max = BigDecimal::zero()->toScale(2);
        foreach ($this->tabla->cuotas as $c) {
            if ($c->total->isGreaterThan($max)) {
                $max = $c->total;
            }
        }

        return $max;
    }

    /**
     * @return array<string, mixed>
     */
    public function resumen(): array
    {
        $t = $this->tabla;

        return [
            'version_producto_uuid' => $this->version->uuid,
            'numero_version' => $this->version->numero_version,
            'regla_tasa_id' => (string) $this->regla->id,
            'regla_tasa_descripcion' => $this->descripcionRegla,
            'tasa_anual' => (string) $this->regla->tasaAnual,
            'tasa_moratoria_anual' => (string) $this->moratorio->tasaAnualEfectiva->toScale(12),
            'monto' => (string) $t->montoSolicitado,
            'principal' => (string) $t->principal,
            'desembolso_neto' => (string) $t->desembolsoNeto,
            'cuota_nivelada' => $t->cuotaNivelada === null ? null : (string) $t->cuotaNivelada,
            'cuota_maxima' => (string) $this->cuotaMaxima(),
            'total_interes' => (string) $t->totales->interes,
            'total_iva' => (string) $t->totales->totalIva,
            'total_pagos' => (string) $t->totales->totalPagos,
            'cat' => $this->cat === null ? null : (string) $this->cat->cat,
            'cat_porcentaje' => $this->cat === null ? null : (string) $this->cat->catPorcentaje,
            'nota_cat' => $this->notaCat,
            'cuotas' => array_map(fn ($c) => [
                'numero' => $c->numero,
                'fecha_vencimiento' => $c->fechaVencimiento->format('Y-m-d'),
                'capital' => (string) $c->capital,
                'interes' => (string) $c->interes,
                'iva_interes' => (string) $c->ivaInteres,
                'conceptos' => (string) $c->montoConceptos(),
                'iva_conceptos' => (string) $c->ivaConceptos(),
                'total' => (string) $c->total,
                'saldo_final' => (string) $c->saldoFinal,
            ], $t->cuotas),
        ];
    }
}
