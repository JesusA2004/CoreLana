<?php

namespace App\Dominios\Productos\Acciones;

use App\Dominios\MotorFinanciero\Datos\ContextoTasa;
use App\Dominios\MotorFinanciero\Datos\Cuota;
use App\Dominios\MotorFinanciero\Datos\MontoConcepto;
use App\Dominios\MotorFinanciero\Datos\TablaAmortizacion;
use App\Dominios\MotorFinanciero\Excepciones\ExcepcionMotorFinanciero;
use App\Dominios\MotorFinanciero\Servicios\GeneradorCalendario;
use App\Dominios\MotorFinanciero\Servicios\GeneradorTablaAmortizacion;
use App\Dominios\MotorFinanciero\Servicios\ResolutorTasa;
use App\Dominios\Productos\Datos\SolicitudSimulacion;
use App\Dominios\Productos\Excepciones\ErrorConfiguracionProducto;
use App\Dominios\Productos\Modelos\ProductoCrediticio;
use App\Dominios\Productos\Servicios\ConsultaConfiguracionProducto;
use App\Dominios\Productos\Servicios\TraductorConfiguracionMotor;
use App\Dominios\Productos\Servicios\ValidadorSolicitudSimulacion;
use Brick\Math\BigDecimal;

/**
 * Simula un crédito con la versión VIGENTE del producto: valida rangos y elegibilidad,
 * traduce la configuración a DTO del motor y DELEGA todo cálculo al Motor Financiero
 * (ResolutorTasa + GeneradorTablaAmortizacion). No persiste nada.
 */
final class SimularCredito
{
    public function __construct(
        private readonly ConsultaConfiguracionProducto $consulta,
        private readonly ValidadorSolicitudSimulacion $validador,
        private readonly TraductorConfiguracionMotor $traductor,
        private readonly ResolutorTasa $resolutor,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function ejecutar(ProductoCrediticio $producto, SolicitudSimulacion $s): array
    {
        $v = $this->consulta->versionVigente($producto);

        $errores = $this->validador->errores($v, $s);
        if ($errores !== []) {
            throw ErrorConfiguracionProducto::validacion($errores, 'La solicitud no cumple las condiciones del producto.');
        }

        try {
            $regla = $this->resolutor->resolver($this->traductor->reglasTasa($v), new ContextoTasa(
                monto: $s->monto,
                plazo: $s->plazo,
                frecuencia: $s->frecuencia,
                fecha: $s->fechaDesembolso,
                ciclo: $s->ciclo,
                segmento: $s->segmento,
                sucursal: $s->sucursalUuid,
            ));

            $parametros = $this->traductor->parametrosTabla($v, $s->monto, $regla->tasaAnual, $s->frecuencia, $s->plazo, $s->fechaDesembolso, $s->fechaPrimerPago, $s->periodosGracia);
            $generador = new GeneradorTablaAmortizacion(new GeneradorCalendario($this->traductor->calendarioHabil($v)));
            $tabla = $generador->generar($parametros);
            $moratorio = $this->traductor->parametrosMoratorio($v, $regla->tasaAnual, $regla->tasaMoratoriaAnual);
        } catch (ExcepcionMotorFinanciero $e) {
            throw ErrorConfiguracionProducto::validacion(['simulacion' => [$e->getMessage()]], 'El motor financiero rechazó la simulación.');
        }

        return [
            'producto_uuid' => $producto->uuid,
            'version_uuid' => $v->uuid,
            'numero_version' => $v->numero_version,
            'regla_tasa_aplicada' => (string) $regla->id,
            'tasa_anual' => (string) $regla->tasaAnual,
            'tasa_moratoria_anual' => (string) $moratorio->tasaAnualEfectiva->toScale(12),
            'iva_tasa' => (string) $v->iva_tasa,
            'metodo_amortizacion' => $v->metodo_amortizacion?->value,
            'frecuencia' => $s->frecuencia->value,
            'plazo' => $s->plazo,
            'tabla' => self::tabla($tabla),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function tabla(TablaAmortizacion $t): array
    {
        $s = fn (?BigDecimal $x) => $x === null ? null : (string) $x;
        $concepto = fn (MontoConcepto $c) => ['codigo' => $c->codigo, 'tipo' => $c->tipo->value, 'monto' => (string) $c->monto, 'iva' => (string) $c->iva];

        return [
            'monto_solicitado' => $s($t->montoSolicitado),
            'principal' => $s($t->principal),
            'desembolso_neto' => $s($t->desembolsoNeto),
            'cuota_nivelada' => $s($t->cuotaNivelada),
            'capital_por_periodo' => $s($t->capitalPorPeriodo),
            'cargos_iniciales' => array_map(fn ($c) => $concepto($c->concepto) + ['tratamiento' => $c->tratamiento->value], $t->cargosIniciales),
            'cuotas' => array_map(fn (Cuota $c) => [
                'numero' => $c->numero,
                'fecha_inicio' => $c->fechaInicio->format('Y-m-d'),
                'fecha_vencimiento' => $c->fechaVencimiento->format('Y-m-d'),
                'dias' => $c->dias,
                'saldo_inicial' => (string) $c->saldoInicial,
                'capital' => (string) $c->capital,
                'interes' => (string) $c->interes,
                'iva_interes' => (string) $c->ivaInteres,
                'conceptos' => array_map($concepto, $c->conceptos),
                'total' => (string) $c->total,
                'saldo_final' => (string) $c->saldoFinal,
                'interes_capitalizado' => (string) $c->interesCapitalizado,
                'es_gracia' => $c->esGracia,
            ], $t->cuotas),
            'totales' => [
                'capital' => (string) $t->totales->capital,
                'interes' => (string) $t->totales->interes,
                'iva_interes' => (string) $t->totales->ivaInteres,
                'interes_capitalizado' => (string) $t->totales->interesCapitalizado,
                'conceptos' => array_map(fn (BigDecimal $x) => (string) $x, $t->totales->conceptos),
                'iva_conceptos' => (string) $t->totales->ivaConceptos,
                'total_iva' => (string) $t->totales->totalIva,
                'total_pagos' => (string) $t->totales->totalPagos,
                'cargos_iniciales' => (string) $t->totales->cargosIniciales,
                'iva_cargos_iniciales' => (string) $t->totales->ivaCargosIniciales,
            ],
        ];
    }
}
