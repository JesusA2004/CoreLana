<?php

namespace App\Dominios\Productos\Http\Solicitudes;

use App\Dominios\MotorFinanciero\Enums\AjusteDiaInhabil;
use App\Dominios\MotorFinanciero\Enums\BaseMoratorio;
use App\Dominios\MotorFinanciero\Enums\ConvencionDias;
use App\Dominios\MotorFinanciero\Enums\EstrategiaPrelacion;
use App\Dominios\MotorFinanciero\Enums\Frecuencia;
use App\Dominios\MotorFinanciero\Enums\MetodoAmortizacion;
use App\Dominios\MotorFinanciero\Enums\TipoConcepto;
use App\Dominios\MotorFinanciero\Enums\TipoGracia;
use App\Dominios\MotorFinanciero\Enums\TratamientoInteresGracia;
use App\Dominios\Productos\Enums\AjusteRedondeo;
use App\Dominios\Productos\Enums\AplicacionPagoAnticipado;
use App\Dominios\Productos\Enums\LiquidacionIntereses;
use App\Dominios\Productos\Enums\ModoRedondeo;
use App\Dominios\Productos\Enums\PuntoRedondeo;
use App\Dominios\Productos\Enums\TipoMoratorio;
use App\Dominios\Productos\Permisos;
use Illuminate\Validation\Rule;

/**
 * Edición de un borrador (PATCH parcial). Todos los campos son opcionales.
 */
final class VersionProductoSolicitud extends SolicitudProductos
{
    protected function permiso(): string
    {
        return Permisos::VERSION_EDITAR_BORRADOR;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $entero = fn (int $min, int $max) => ['sometimes', 'integer:strict', "min:{$min}", "max:{$max}"];
        $enteroNulo = fn (int $min, int $max) => ['sometimes', 'nullable', 'integer:strict', "min:{$min}", "max:{$max}"];
        $bool = ['sometimes', 'boolean:strict'];

        return [
            'moneda' => ['sometimes', 'string', 'regex:/^[A-Z]{3}$/'],
            'monto_minimo' => ['sometimes', 'nullable', DecimalCadena::monto()],
            'monto_maximo' => ['sometimes', 'nullable', DecimalCadena::monto()],
            'plazo_minimo' => $enteroNulo(1, 10000),
            'plazo_maximo' => $enteroNulo(1, 10000),
            'frecuencias' => ['sometimes', 'array', 'list'],
            'frecuencias.*' => ['distinct', Rule::enum(Frecuencia::class)],
            'metodo_amortizacion' => ['sometimes', 'nullable', Rule::enum(MetodoAmortizacion::class)],
            'convencion_dias' => ['sometimes', 'nullable', Rule::enum(ConvencionDias::class)],
            'tasa_base_anual' => ['sometimes', 'nullable', DecimalCadena::tasa()],
            'tipo_moratorio' => ['sometimes', 'nullable', Rule::enum(TipoMoratorio::class)],
            'tasa_moratoria_anual' => ['sometimes', 'nullable', DecimalCadena::tasa()],
            'factor_moratorio' => ['sometimes', 'nullable', DecimalCadena::tasa()],
            'base_moratorio' => ['sometimes', Rule::enum(BaseMoratorio::class)],
            'iva_tasa' => ['sometimes', new DecimalCadena(12, '0.999999999999')],
            'iva_sobre_interes' => $bool,
            'iva_sobre_comisiones' => $bool,
            'iva_sobre_moratorios' => $bool,
            'cuota_incluye_iva' => $bool,
            'modo_redondeo' => ['sometimes', Rule::enum(ModoRedondeo::class)],
            'escala_redondeo' => $entero(0, 2),
            'punto_redondeo' => ['sometimes', Rule::enum(PuntoRedondeo::class)],
            'ajuste_diferencia_redondeo' => ['sometimes', Rule::enum(AjusteRedondeo::class)],
            'orden_prelacion' => ['sometimes', 'array', 'list'],
            'orden_prelacion.*' => ['distinct', Rule::enum(TipoConcepto::class)],
            'estrategia_prelacion' => ['sometimes', Rule::enum(EstrategiaPrelacion::class)],
            'tolerancia_dias_moratorio' => $entero(0, 365),
            'dias_gracia_primer_pago_max' => $entero(0, 365),
            'periodos_gracia_max' => $entero(0, 120),
            'tipo_gracia' => ['sometimes', 'nullable', Rule::enum(TipoGracia::class)],
            'tratamiento_interes_gracia' => ['sometimes', Rule::enum(TratamientoInteresGracia::class)],
            'calendario_operativo' => ['sometimes', 'nullable', 'uuid'],
            'ajuste_dia_inhabil' => ['sometimes', Rule::enum(AjusteDiaInhabil::class)],
            'notas' => ['sometimes', 'nullable', 'string', 'max:4000'],

            'politicas' => ['sometimes', 'array'],
            'politicas.pago_anticipado_permitido' => $bool,
            'politicas.pago_anticipado_aplicacion' => ['sometimes', Rule::enum(AplicacionPagoAnticipado::class)],
            'politicas.penalizacion_pago_anticipado' => ['sometimes', new DecimalCadena(12, '0.999999999999')],
            'politicas.liquidacion_anticipada_permitida' => $bool,
            'politicas.liquidacion_intereses' => ['sometimes', Rule::enum(LiquidacionIntereses::class)],
            'politicas.penalizacion_liquidacion' => ['sometimes', new DecimalCadena(12, '0.999999999999')],
            'politicas.max_creditos_activos' => $enteroNulo(1, 1000),
            'politicas.max_exposicion' => ['sometimes', 'nullable', DecimalCadena::monto()],
            'politicas.edad_minima' => $enteroNulo(18, 120),
            'politicas.edad_maxima' => $enteroNulo(18, 120),
            'politicas.ciclo_minimo' => $enteroNulo(1, 1000),
            'politicas.antiguedad_minima_meses' => $enteroNulo(0, 1200),
            'politicas.ingreso_minimo_mensual' => ['sometimes', 'nullable', DecimalCadena::monto()],
            'politicas.segmentos_permitidos' => ['sometimes', 'nullable', 'array', 'list', 'min:1'],
            'politicas.segmentos_permitidos.*' => ['string', 'distinct', 'regex:/^[A-Za-z0-9_\-]{1,60}$/'],
            'politicas.monto_requiere_comite' => ['sometimes', 'nullable', DecimalCadena::monto()],
            'politicas.renovacion_permitida' => $bool,
            'politicas.renovacion_porcentaje_pagado_minimo' => ['sometimes', 'nullable', new DecimalCadena(12, '1')],
            'politicas.renovacion_cuotas_pagadas_minimas' => $enteroNulo(0, 10000),
            'politicas.renovacion_liquidar_con_nuevo' => $bool,
            'politicas.reestructura_permitida' => $bool,
            'politicas.reestructura_maximo' => $enteroNulo(0, 100),
            'politicas.reestructura_requiere_comite' => $bool,

            'niveles_autorizacion' => ['sometimes', 'array', 'list'],
            'niveles_autorizacion.*.nivel' => ['required', 'integer:strict', 'min:1', 'max:100', 'distinct'],
            'niveles_autorizacion.*.monto_desde' => ['required', DecimalCadena::monto()],
            'niveles_autorizacion.*.monto_hasta' => ['nullable', DecimalCadena::monto()],
            'niveles_autorizacion.*.instancia' => ['required', 'string', 'regex:/^[a-z][a-z0-9_]{1,39}$/'],
            'niveles_autorizacion.*.aprobaciones_requeridas' => ['sometimes', 'integer:strict', 'min:1', 'max:20'],
        ];
    }
}
