<?php

namespace App\Dominios\Productos\Servicios;

use App\Dominios\MotorFinanciero\Contratos\CalendarioHabil;
use App\Dominios\MotorFinanciero\Datos\ConceptoConfigurado;
use App\Dominios\MotorFinanciero\Datos\ConfiguracionCalendario;
use App\Dominios\MotorFinanciero\Datos\ConfiguracionPrelacion;
use App\Dominios\MotorFinanciero\Datos\ConfiguracionRedondeo;
use App\Dominios\MotorFinanciero\Datos\ParametrosMoratorio;
use App\Dominios\MotorFinanciero\Datos\ParametrosTabla;
use App\Dominios\MotorFinanciero\Datos\PeriodoGracia;
use App\Dominios\MotorFinanciero\Datos\Redondeo;
use App\Dominios\MotorFinanciero\Datos\ReglaTasa as ReglaTasaMotor;
use App\Dominios\MotorFinanciero\Enums\BaseCalculoConcepto;
use App\Dominios\MotorFinanciero\Enums\ConvencionDias;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\MotorFinanciero\Enums\PeriodicidadConcepto;
use App\Dominios\MotorFinanciero\Enums\TipoConcepto;
use App\Dominios\MotorFinanciero\Enums\TipoGracia;
use App\Dominios\MotorFinanciero\Enums\TipoRecalculoPrepago;
use App\Dominios\MotorFinanciero\Enums\TratamientoCargoInicial;
use App\Dominios\Productos\Enums\AplicacionPagoAnticipado;
use App\Dominios\Productos\Enums\FormaCobro;
use App\Dominios\Productos\Enums\MomentoConcepto;
use App\Dominios\Productos\Enums\TipoCalculoConcepto;
use App\Dominios\Productos\Enums\TipoMoratorio;
use App\Dominios\Productos\Excepciones\ErrorConfiguracionProducto;
use App\Dominios\Productos\Modelos\CargoProducto;
use App\Dominios\Productos\Modelos\ConceptoConfigurable;
use App\Dominios\Productos\Modelos\ReglaTasa;
use App\Dominios\Productos\Modelos\SeguroProducto;
use App\Dominios\Productos\Modelos\VersionProducto;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use DateTimeImmutable;

/**
 * Mapea la configuración persistida de una versión de producto a los DTO de entrada del
 * Motor Financiero (app/Dominios/MotorFinanciero/Datos). NO calcula: solo traduce.
 *
 * Correspondencias:
 *  - reglas_tasa            -> list<Datos\ReglaTasa> (id = uuid de la regla); la tasa base de la
 *                              versión se agrega como regla 'base' de prioridad mínima y sin condiciones.
 *  - cargos/seguros         -> list<Datos\ConceptoConfigurado> (código = clave). Los eventuales no
 *                              forman parte de la tabla (se causan por evento en Créditos/Cobranza).
 *  - redondeo               -> Datos\ConfiguracionRedondeo (modo + escala de la versión).
 *  - prelación              -> Datos\ConfiguracionPrelacion.
 *  - moratorio              -> Datos\ParametrosMoratorio (la tasa moratoria de la regla aplicada, si
 *                              existe, prevalece sobre la de la versión).
 *  - aArreglo()             -> estructura plana documentada para otros dominios y exportación.
 */
final class TraductorConfiguracionMotor
{
    public const ID_REGLA_BASE = 'base';

    public const PRIORIDAD_REGLA_BASE = 2147483647;

    public function __construct(private readonly ConsultaDiasInhabiles $diasInhabiles) {}

    /**
     * @return list<ReglaTasaMotor>
     */
    public function reglasTasa(VersionProducto $v): array
    {
        $v->loadMissing('reglasTasa');
        $reglas = [];
        foreach ($v->reglasTasa as $r) {
            $reglas[] = new ReglaTasaMotor(
                id: $r->uuid,
                prioridad: $r->prioridad,
                tasaAnual: $r->tasa_anual,
                tasaMoratoriaAnual: $r->tasa_moratoria_anual,
                montoMinimo: $r->monto_minimo,
                montoMaximo: $r->monto_maximo,
                plazoMinimo: $r->plazo_minimo,
                plazoMaximo: $r->plazo_maximo,
                frecuencias: $r->frecuencias === null ? null : array_map(fn (string $f) => Frecuencia::from($f), $r->frecuencias),
                cicloMinimo: $r->ciclo_minimo,
                cicloMaximo: $r->ciclo_maximo,
                segmentos: $r->segmentos,
                sucursales: $r->sucursales,
                vigenteDesde: $r->vigente_desde?->format('Y-m-d'),
                vigenteHasta: $r->vigente_hasta?->format('Y-m-d'),
            );
        }

        if ($v->tasa_base_anual !== null) {
            $reglas[] = new ReglaTasaMotor(self::ID_REGLA_BASE, self::PRIORIDAD_REGLA_BASE, $v->tasa_base_anual);
        }

        return $reglas;
    }

    public function redondeo(VersionProducto $v): Redondeo
    {
        return new Redondeo($v->escala_redondeo, $v->modo_redondeo->aBrick());
    }

    public function configuracionRedondeo(VersionProducto $v): ConfiguracionRedondeo
    {
        $r = $this->redondeo($v);
        // Capital, interés e IVA se redondean siempre a centavos con el modo configurado;
        // la escala configurada (p. ej. 0 = pesos enteros) aplica a la cuota.
        $centavos = new Redondeo(Decimal::ESCALA_MONTO, $v->modo_redondeo->aBrick());

        return new ConfiguracionRedondeo(cuota: $r, capital: $centavos, interes: $centavos, iva: $centavos);
    }

    public function prelacion(VersionProducto $v): ConfiguracionPrelacion
    {
        return new ConfiguracionPrelacion(
            $v->estrategia_prelacion,
            array_map(fn (string $c) => TipoConcepto::from($c), $v->orden_prelacion),
        );
    }

    /**
     * Conceptos que intervienen en la tabla de amortización para la frecuencia elegida.
     *
     * @return list<ConceptoConfigurado>
     *
     * @throws ErrorConfiguracionProducto si un concepto usa una opción que el motor aún no soporta
     */
    public function conceptos(VersionProducto $v, Frecuencia $frecuencia): array
    {
        $v->loadMissing(['cargos', 'seguros']);
        $conceptos = [];
        foreach ([...$v->cargos->all(), ...$v->seguros->all()] as $c) {
            /** @var ConceptoConfigurable $c */
            if ($c->momento === MomentoConcepto::Eventual) {
                continue;
            }
            $motivo = $this->motivoNoSoportado($c, $frecuencia);
            if ($motivo !== null) {
                throw ErrorConfiguracionProducto::validacion(['configuracion' => [$motivo]], 'La configuración del producto usa opciones que el motor financiero aún no soporta.');
            }

            $conceptos[] = new ConceptoConfigurado(
                codigo: $c->clave,
                tipo: $c instanceof CargoProducto ? $c->tipo_concepto : TipoConcepto::Seguro,
                base: match ($c->tipo_calculo) {
                    TipoCalculoConcepto::MontoFijo, TipoCalculoConcepto::PorCuota => BaseCalculoConcepto::MontoFijo,
                    TipoCalculoConcepto::PorcentajeMonto => BaseCalculoConcepto::PorcentajeMonto,
                    TipoCalculoConcepto::PorcentajeSaldo => BaseCalculoConcepto::PorcentajeSaldoInsoluto,
                },
                valor: $c->monto ?? $c->tasa ?? BigDecimal::zero(),
                periodicidad: $c->momento === MomentoConcepto::AlInicio ? PeriodicidadConcepto::AlDesembolso : PeriodicidadConcepto::PorCuota,
                causaIva: $c->aplica_iva,
                tratamientoInicial: $c->forma_cobro === FormaCobro::Financiado ? TratamientoCargoInicial::Financiado : TratamientoCargoInicial::DescontadoDelDesembolso,
                redondeo: new Redondeo(Decimal::ESCALA_MONTO, $v->modo_redondeo->aBrick()),
            );
        }

        return $conceptos;
    }

    /**
     * Opciones configurables en Productos que el motor todavía no calcula (null = soportado).
     */
    public function motivoNoSoportado(ConceptoConfigurable $c, ?Frecuencia $frecuencia = null): ?string
    {
        if ($c->momento === MomentoConcepto::AlInicio && $c->forma_cobro === FormaCobro::EnCuotas) {
            return "El concepto {$c->clave}: cargo inicial prorrateado en cuotas aún no soportado por el motor.";
        }
        if ($c->momento === MomentoConcepto::Periodico && $c->periodicidad !== null && $c->periodicidad !== $frecuencia) {
            return "El concepto {$c->clave}: periodicidad distinta a la frecuencia de pago aún no soportada por el motor.";
        }

        return null;
    }

    /**
     * Tipo de recálculo tras un abono anticipado. Si la política es 'elegible', el cliente elige
     * ($elegido); si no elige, se usa reducción de plazo.
     *
     * @throws ErrorConfiguracionProducto si el producto no permite pago anticipado
     */
    public function recalculoPrepago(VersionProducto $v, ?TipoRecalculoPrepago $elegido = null): TipoRecalculoPrepago
    {
        $v->loadMissing('politica');
        $p = $v->politica;
        if ($p === null || ! $p->pago_anticipado_permitido) {
            throw ErrorConfiguracionProducto::conflicto('El producto no permite pagos anticipados.');
        }

        return match ($p->pago_anticipado_aplicacion) {
            AplicacionPagoAnticipado::ReduccionPlazo => TipoRecalculoPrepago::ReduccionPlazo,
            AplicacionPagoAnticipado::ReduccionCuota => TipoRecalculoPrepago::ReduccionCuota,
            AplicacionPagoAnticipado::Elegible => $elegido ?? TipoRecalculoPrepago::ReduccionPlazo,
        };
    }

    public function gracia(VersionProducto $v, int $periodos): ?PeriodoGracia
    {
        if ($periodos <= 0) {
            return null;
        }

        return new PeriodoGracia($periodos, $v->tipo_gracia ?? TipoGracia::Capital, $v->tratamiento_interes_gracia);
    }

    public function parametrosMoratorio(VersionProducto $v, BigDecimal $tasaOrdinaria, ?BigDecimal $tasaMoratoriaRegla = null): ParametrosMoratorio
    {
        $redondeo = new Redondeo(Decimal::ESCALA_MONTO, $v->modo_redondeo->aBrick());
        $usarTasa = $tasaMoratoriaRegla ?? ($v->tipo_moratorio === TipoMoratorio::TasaAnual ? $v->tasa_moratoria_anual : null);

        return new ParametrosMoratorio(
            tasaAnual: $usarTasa,
            factorSobreOrdinaria: $usarTasa === null ? $v->factor_moratorio : null,
            tasaOrdinariaAnual: $usarTasa === null ? $tasaOrdinaria : null,
            convencion: $v->convencion_dias ?? ConvencionDias::Real360,
            base: $v->base_moratorio,
            tasaIva: $v->iva_tasa,
            causaIva: $v->iva_sobre_moratorios,
            redondeo: $redondeo,
            redondeoIva: $redondeo,
        );
    }

    public function parametrosTabla(
        VersionProducto $v,
        BigDecimal $monto,
        BigDecimal $tasaAnual,
        Frecuencia $frecuencia,
        int $plazo,
        DateTimeImmutable $fechaDesembolso,
        ?DateTimeImmutable $fechaPrimerPago = null,
        int $periodosGracia = 0,
    ): ParametrosTabla {
        if ($v->metodo_amortizacion === null) {
            throw ErrorConfiguracionProducto::validacion(['metodo_amortizacion' => ['La versión no define método de amortización.']]);
        }

        return new ParametrosTabla(
            monto: $monto,
            tasaAnual: $tasaAnual,
            metodo: $v->metodo_amortizacion,
            calendario: new ConfiguracionCalendario(
                frecuencia: $frecuencia,
                plazo: $plazo,
                fechaDesembolso: $fechaDesembolso,
                fechaPrimerPago: $fechaPrimerPago,
                ajusteInhabil: $v->ajuste_dia_inhabil,
            ),
            convencion: $v->convencion_dias ?? ConvencionDias::Periodica,
            tasaIva: $v->iva_tasa,
            ivaSobreInteres: $v->iva_sobre_interes,
            conceptos: $this->conceptos($v, $frecuencia),
            gracia: $this->gracia($v, $periodosGracia),
            redondeo: $this->configuracionRedondeo($v),
            cuotaIncluyeIva: $v->cuota_incluye_iva,
        );
    }

    public function calendarioHabil(VersionProducto $v): ?CalendarioHabil
    {
        return $this->diasInhabiles->deVersion($v);
    }

    /**
     * Configuración completa como arreglo plano (decimales como cadena, enums como valor).
     * Estructura estable y documentada en docs/productos-crediticios.md §"Configuración completa".
     *
     * @return array<string, mixed>
     */
    public function aArreglo(VersionProducto $v): array
    {
        $v->loadMissing([...ValidadorVersionProducto::RELACIONES, 'producto']);
        $d = self::texto(...);
        $fecha = fn ($x) => $x?->toIso8601String();
        $p = $v->politica;

        return [
            'producto' => [
                'uuid' => $v->producto->uuid,
                'clave' => $v->producto->clave,
                'nombre' => $v->producto->nombre,
                'tipo' => $v->producto->tipo->value,
                'con_garantia' => $v->producto->con_garantia,
            ],
            'version' => [
                'uuid' => $v->uuid,
                'numero_version' => $v->numero_version,
                'estado' => $v->estado->value,
                'vigente_desde' => $fecha($v->vigente_desde),
                'vigente_hasta' => $fecha($v->vigente_hasta),
            ],
            'montos' => ['moneda' => $v->moneda, 'minimo' => $d($v->monto_minimo, 2), 'maximo' => $d($v->monto_maximo, 2)],
            'plazos' => ['minimo' => $v->plazo_minimo, 'maximo' => $v->plazo_maximo, 'frecuencias' => $v->frecuencias],
            'amortizacion' => [
                'metodo' => $v->metodo_amortizacion?->value,
                'convencion_dias' => $v->convencion_dias?->value,
                'cuota_incluye_iva' => $v->cuota_incluye_iva,
            ],
            'tasas' => [
                'tasa_base_anual' => $d($v->tasa_base_anual, 12),
                'tipo_moratorio' => $v->tipo_moratorio?->value,
                'tasa_moratoria_anual' => $d($v->tasa_moratoria_anual, 12),
                'factor_moratorio' => $d($v->factor_moratorio, 12),
                'base_moratorio' => $v->base_moratorio->value,
                'reglas' => $v->reglasTasa->map(fn (ReglaTasa $r) => [
                    'uuid' => $r->uuid,
                    'nombre' => $r->nombre,
                    'prioridad' => $r->prioridad,
                    'monto_minimo' => $d($r->monto_minimo, 2),
                    'monto_maximo' => $d($r->monto_maximo, 2),
                    'plazo_minimo' => $r->plazo_minimo,
                    'plazo_maximo' => $r->plazo_maximo,
                    'frecuencias' => $r->frecuencias,
                    'ciclo_minimo' => $r->ciclo_minimo,
                    'ciclo_maximo' => $r->ciclo_maximo,
                    'segmentos' => $r->segmentos,
                    'sucursales' => $r->sucursales,
                    'vigente_desde' => $r->vigente_desde?->format('Y-m-d'),
                    'vigente_hasta' => $r->vigente_hasta?->format('Y-m-d'),
                    'tasa_anual' => $d($r->tasa_anual, 12),
                    'tasa_moratoria_anual' => $d($r->tasa_moratoria_anual, 12),
                ])->values()->all(),
            ],
            'iva' => [
                'tasa' => $d($v->iva_tasa, 12),
                'sobre_interes' => $v->iva_sobre_interes,
                'sobre_comisiones' => $v->iva_sobre_comisiones,
                'sobre_moratorios' => $v->iva_sobre_moratorios,
            ],
            'redondeo' => [
                'modo' => $v->modo_redondeo->value,
                'escala' => $v->escala_redondeo,
                'punto' => $v->punto_redondeo->value,
                'ajuste_diferencia' => $v->ajuste_diferencia_redondeo->value,
            ],
            'prelacion' => ['estrategia' => $v->estrategia_prelacion->value, 'orden' => $v->orden_prelacion],
            'gracia' => [
                'tolerancia_dias_moratorio' => $v->tolerancia_dias_moratorio,
                'dias_gracia_primer_pago_max' => $v->dias_gracia_primer_pago_max,
                'periodos_gracia_max' => $v->periodos_gracia_max,
                'tipo_gracia' => $v->tipo_gracia?->value,
                'tratamiento_interes_gracia' => $v->tratamiento_interes_gracia->value,
            ],
            'calendario' => [
                'calendario_operativo_uuid' => $v->calendario?->uuid,
                'ajuste_dia_inhabil' => $v->ajuste_dia_inhabil->value,
            ],
            'cargos' => $v->cargos->map(fn (CargoProducto $c) => $this->conceptoArreglo($c) + ['tipo_concepto' => $c->tipo_concepto->value])->values()->all(),
            'seguros' => $v->seguros->map(fn (SeguroProducto $s) => $this->conceptoArreglo($s) + ['aseguradora' => $s->aseguradora, 'obligatorio' => $s->obligatorio])->values()->all(),
            'politicas' => $p === null ? null : [
                'pago_anticipado' => [
                    'permitido' => $p->pago_anticipado_permitido,
                    'aplicacion' => $p->pago_anticipado_aplicacion->value,
                    'penalizacion' => $d($p->penalizacion_pago_anticipado, 12),
                ],
                'liquidacion' => [
                    'permitida' => $p->liquidacion_anticipada_permitida,
                    'intereses' => $p->liquidacion_intereses->value,
                    'penalizacion' => $d($p->penalizacion_liquidacion, 12),
                ],
                'limites_cliente' => ['max_creditos_activos' => $p->max_creditos_activos, 'max_exposicion' => $d($p->max_exposicion, 2)],
                'elegibilidad' => [
                    'edad_minima' => $p->edad_minima,
                    'edad_maxima' => $p->edad_maxima,
                    'ciclo_minimo' => $p->ciclo_minimo,
                    'antiguedad_minima_meses' => $p->antiguedad_minima_meses,
                    'ingreso_minimo_mensual' => $d($p->ingreso_minimo_mensual, 2),
                    'segmentos_permitidos' => $p->segmentos_permitidos,
                ],
                'autorizacion' => [
                    'monto_requiere_comite' => $d($p->monto_requiere_comite, 2),
                    'niveles' => $v->nivelesAutorizacion->map(fn ($n) => [
                        'nivel' => $n->nivel,
                        'monto_desde' => $d($n->monto_desde, 2),
                        'monto_hasta' => $d($n->monto_hasta, 2),
                        'instancia' => $n->instancia,
                        'aprobaciones_requeridas' => $n->aprobaciones_requeridas,
                    ])->values()->all(),
                ],
                'renovacion' => [
                    'permitida' => $p->renovacion_permitida,
                    'porcentaje_pagado_minimo' => $d($p->renovacion_porcentaje_pagado_minimo, 12),
                    'cuotas_pagadas_minimas' => $p->renovacion_cuotas_pagadas_minimas,
                    'liquidar_con_nuevo' => $p->renovacion_liquidar_con_nuevo,
                ],
                'reestructura' => [
                    'permitida' => $p->reestructura_permitida,
                    'maximo' => $p->reestructura_maximo,
                    'requiere_comite' => $p->reestructura_requiere_comite,
                ],
            ],
        ];
    }

    /**
     * @param  int<0, max>  $escala
     */
    private static function texto(?BigDecimal $valor, int $escala): ?string
    {
        return $valor === null ? null : (string) $valor->toScale($escala);
    }

    /**
     * @return array<string, mixed>
     */
    private function conceptoArreglo(ConceptoConfigurable $c): array
    {
        return [
            'uuid' => $c->uuid,
            'clave' => $c->clave,
            'nombre' => $c->nombre,
            'momento' => $c->momento->value,
            'forma_cobro' => $c->forma_cobro->value,
            'tipo_calculo' => $c->tipo_calculo->value,
            'monto' => $c->monto === null ? null : (string) $c->monto->toScale(2),
            'tasa' => $c->tasa === null ? null : (string) $c->tasa->toScale(12),
            'periodicidad' => $c->periodicidad?->value,
            'aplica_iva' => $c->aplica_iva,
            'cuenta_contable_concepto' => $c->cuenta_contable_concepto,
        ];
    }
}
