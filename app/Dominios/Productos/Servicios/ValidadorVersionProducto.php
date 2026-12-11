<?php

namespace App\Dominios\Productos\Servicios;

use App\Dominios\MotorFinanciero\Enums\AjusteDiaInhabil;
use App\Dominios\MotorFinanciero\Enums\TipoConcepto;
use App\Dominios\Productos\Enums\FormaCobro;
use App\Dominios\Productos\Enums\MomentoConcepto;
use App\Dominios\Productos\Enums\TipoCalculoConcepto;
use App\Dominios\Productos\Enums\TipoMoratorio;
use App\Dominios\Productos\Modelos\CargoProducto;
use App\Dominios\Productos\Modelos\ConceptoConfigurable;
use App\Dominios\Productos\Modelos\VersionProducto;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;

/**
 * Valida completitud y consistencia de una versión antes de publicarla.
 * Devuelve errores por campo (vacío = publicable). No calcula nada financiero.
 */
final class ValidadorVersionProducto
{
    public const RELACIONES = ['politica', 'reglasTasa', 'cargos', 'seguros', 'nivelesAutorizacion', 'calendario'];

    public function __construct(private readonly ValidadorReglasTasa $validadorReglas) {}

    /**
     * @return array<string, list<string>>
     */
    public function errores(VersionProducto $v): array
    {
        $v->loadMissing(self::RELACIONES);
        $e = [];

        // ---- Rangos de monto y plazo --------------------------------------------------
        if ($v->monto_minimo === null || $v->monto_maximo === null) {
            $e['monto_minimo'][] = 'Defina monto mínimo y máximo.';
        } elseif ($v->monto_minimo->isGreaterThan($v->monto_maximo)) {
            $e['monto_minimo'][] = 'El monto mínimo no puede ser mayor que el máximo.';
        }
        if ($v->plazo_minimo === null || $v->plazo_maximo === null) {
            $e['plazo_minimo'][] = 'Defina plazo mínimo y máximo (en periodos).';
        } elseif ($v->plazo_minimo > $v->plazo_maximo) {
            $e['plazo_minimo'][] = 'El plazo mínimo no puede ser mayor que el máximo.';
        }
        if ($v->frecuencias === []) {
            $e['frecuencias'][] = 'Defina al menos una frecuencia de pago permitida.';
        }
        if ($v->metodo_amortizacion === null) {
            $e['metodo_amortizacion'][] = 'Defina el método de amortización.';
        }
        if ($v->convencion_dias === null) {
            $e['convencion_dias'][] = 'Defina la convención de días.';
        }

        // ---- Tasas -------------------------------------------------------------------------
        if ($v->tasa_base_anual === null && $v->reglasTasa->isEmpty()) {
            $e['tasa_base_anual'][] = 'Defina una tasa base o al menos una regla de tasa.';
        }
        if ($v->tipo_moratorio === null) {
            $e['tipo_moratorio'][] = 'Defina la tasa moratoria (tasa anual o factor sobre la ordinaria).';
        } elseif ($v->tipo_moratorio === TipoMoratorio::TasaAnual && $v->tasa_moratoria_anual === null) {
            $e['tasa_moratoria_anual'][] = 'Indique la tasa moratoria anual.';
        } elseif ($v->tipo_moratorio === TipoMoratorio::FactorOrdinaria && $v->factor_moratorio === null) {
            $e['factor_moratorio'][] = 'Indique el factor moratorio.';
        }

        $this->validarReglas($v, $e);

        // ---- IVA ---------------------------------------------------------------------------
        $algunIva = $v->iva_sobre_interes || $v->iva_sobre_comisiones || $v->iva_sobre_moratorios
            || $v->cargos->contains(fn (CargoProducto $c) => $c->aplica_iva)
            || $v->seguros->contains(fn (ConceptoConfigurable $s) => $s->aplica_iva);
        if ($algunIva && $v->iva_tasa->isZero()) {
            $e['iva_tasa'][] = 'Hay conceptos que causan IVA pero la tasa de IVA es cero.';
        }
        foreach ($v->cargos as $cargo) {
            if ($cargo->tipo_concepto === TipoConcepto::Comision && $cargo->aplica_iva && ! $v->iva_sobre_comisiones) {
                $e['cargos'][] = "La comisión {$cargo->clave} causa IVA pero la versión no tiene IVA sobre comisiones.";
            }
        }

        // ---- Conceptos (cargos y seguros) ----------------------------------------------------
        $this->validarConceptos($v, $e);

        // ---- Prelación -----------------------------------------------------------------------
        $this->validarPrelacion($v, $e);

        // ---- Gracia y calendario ---------------------------------------------------------------
        if ($v->plazo_minimo !== null && $v->periodos_gracia_max >= $v->plazo_minimo) {
            $e['periodos_gracia_max'][] = 'Los periodos de gracia deben ser menores que el plazo mínimo.';
        }
        if ($v->ajuste_dia_inhabil !== AjusteDiaInhabil::Ninguno && $v->calendario_operativo_id === null) {
            $e['calendario_operativo'][] = 'El ajuste por día inhábil requiere un calendario operativo.';
        }
        if ($v->calendario !== null && ! $v->calendario->activo) {
            $e['calendario_operativo'][] = 'El calendario operativo está inactivo.';
        }

        $this->validarPoliticas($v, $e);

        return $e;
    }

    /**
     * Conceptos que aparecerán en las cuotas/saldos según la configuración y que, por tanto,
     * deben estar en la prelación de pagos.
     *
     * @return list<TipoConcepto>
     */
    public function conceptosPresentes(VersionProducto $v): array
    {
        $v->loadMissing(['cargos', 'seguros']);
        $c = [TipoConcepto::Capital, TipoConcepto::InteresOrdinario, TipoConcepto::InteresMoratorio];
        if ($v->iva_sobre_interes) {
            $c[] = TipoConcepto::IvaInteresOrdinario;
        }
        if ($v->iva_sobre_moratorios) {
            $c[] = TipoConcepto::IvaInteresMoratorio;
        }
        foreach ($v->cargos as $cargo) {
            // Los cargos descontados del desembolso o financiados no quedan como saldo
            // exigible por concepto (se liquidan al desembolsar o se vuelven capital).
            if (in_array($cargo->forma_cobro, [FormaCobro::DescontadoDesembolso, FormaCobro::Financiado], true)) {
                continue;
            }
            $c[] = $cargo->tipo_concepto;
            if ($cargo->aplica_iva && ($iva = $cargo->tipo_concepto->tipoIva()) !== null) {
                $c[] = $iva;
            }
        }
        foreach ($v->seguros as $seguro) {
            if (in_array($seguro->forma_cobro, [FormaCobro::DescontadoDesembolso, FormaCobro::Financiado], true)) {
                continue;
            }
            $c[] = TipoConcepto::Seguro;
            if ($seguro->aplica_iva) {
                $c[] = TipoConcepto::IvaSeguro;
            }
        }

        return array_values(array_unique($c, SORT_REGULAR));
    }

    /**
     * @param  array<string, list<string>>  $e
     */
    private function validarReglas(VersionProducto $v, array &$e): void
    {
        $reglas = array_values($v->reglasTasa->all());
        foreach ($this->validadorReglas->erroresConjunto($reglas) as $error) {
            $e['reglas_tasa'][] = $error;
        }

        foreach ($reglas as $r) {
            $nombre = $r->nombre ?? $r->uuid;
            if ($v->monto_minimo !== null && $v->monto_maximo !== null
                && ! ValidadorReglasTasa::rangosDecimales($r->monto_minimo, $r->monto_maximo, $v->monto_minimo, $v->monto_maximo)) {
                $e['reglas_tasa'][] = "La regla {$nombre} no es alcanzable: su rango de monto está fuera del rango del producto.";
            }
            if ($v->plazo_minimo !== null && $v->plazo_maximo !== null
                && ! ValidadorReglasTasa::rangosEnteros($r->plazo_minimo, $r->plazo_maximo, $v->plazo_minimo, $v->plazo_maximo)) {
                $e['reglas_tasa'][] = "La regla {$nombre} no es alcanzable: su rango de plazo está fuera del rango del producto.";
            }
            if ($r->frecuencias !== null && array_diff($r->frecuencias, $v->frecuencias) !== []) {
                $e['reglas_tasa'][] = "La regla {$nombre} usa frecuencias no permitidas por la versión.";
            }
        }
    }

    /**
     * @param  array<string, list<string>>  $e
     */
    private function validarConceptos(VersionProducto $v, array &$e): void
    {
        $descontadoFijo = BigDecimal::zero();
        $descontadoPorcentaje = BigDecimal::zero();

        foreach ([...$v->cargos->all(), ...$v->seguros->all()] as $concepto) {
            /** @var ConceptoConfigurable $concepto */
            if ($concepto->tasa !== null && $concepto->tasa->isGreaterThan(BigDecimal::one())) {
                $e['cargos'][] = "El concepto {$concepto->clave} tiene un porcentaje mayor a 100 %.";
            }
            // Opciones guardables pero aún no calculables por el Motor Financiero.
            if ($concepto->momento === MomentoConcepto::AlInicio && $concepto->forma_cobro === FormaCobro::EnCuotas) {
                $e['cargos'][] = "El concepto {$concepto->clave}: cargo inicial prorrateado en cuotas aún no soportado por el motor financiero.";
            }
            if ($concepto->periodicidad !== null && $v->frecuencias !== [$concepto->periodicidad->value]) {
                $e['cargos'][] = "El concepto {$concepto->clave}: una periodicidad distinta a la frecuencia de pago aún no está soportada por el motor financiero.";
            }
            if ($concepto->forma_cobro === FormaCobro::DescontadoDesembolso) {
                if ($concepto->tipo_calculo === TipoCalculoConcepto::MontoFijo && $concepto->monto !== null) {
                    $descontadoFijo = $descontadoFijo->plus($concepto->monto);
                } elseif ($concepto->tasa !== null) {
                    $descontadoPorcentaje = $descontadoPorcentaje->plus($concepto->tasa);
                }
            }
        }

        // Con el monto mínimo, lo descontado debe dejar un desembolso neto positivo.
        if ($v->monto_minimo !== null) {
            $descontado = $descontadoFijo->plus(Decimal::intermedio($descontadoPorcentaje->multipliedBy($v->monto_minimo)));
            if ($descontado->isGreaterThanOrEqualTo($v->monto_minimo)) {
                $e['cargos'][] = 'Los cargos descontados del desembolso igualan o superan el monto mínimo: el desembolso neto sería cero o negativo.';
            }
        }
    }

    /**
     * @param  array<string, list<string>>  $e
     */
    private function validarPrelacion(VersionProducto $v, array &$e): void
    {
        $orden = $v->orden_prelacion;
        if ($orden === []) {
            $e['orden_prelacion'][] = 'Defina el orden de prelación de pagos.';

            return;
        }
        if (count($orden) !== count(array_unique($orden))) {
            $e['orden_prelacion'][] = 'El orden de prelación tiene conceptos repetidos.';
        }
        foreach ($orden as $codigo) {
            if (TipoConcepto::tryFrom($codigo) === null) {
                $e['orden_prelacion'][] = "Concepto desconocido en la prelación: {$codigo}.";
            }
        }
        foreach ($this->conceptosPresentes($v) as $concepto) {
            if (! in_array($concepto->value, $orden, true)) {
                $e['orden_prelacion'][] = "Falta el concepto {$concepto->value} en el orden de prelación.";
            }
        }
    }

    /**
     * @param  array<string, list<string>>  $e
     */
    private function validarPoliticas(VersionProducto $v, array &$e): void
    {
        $p = $v->politica;
        if ($p === null) {
            $e['politicas'][] = 'La versión no tiene políticas configuradas.';

            return;
        }

        if ($p->max_exposicion !== null && $v->monto_minimo !== null && $p->max_exposicion->isLessThan($v->monto_minimo)) {
            $e['politicas.max_exposicion'][] = 'La exposición máxima por cliente es menor que el monto mínimo del producto.';
        }
        if ($p->renovacion_permitida && $p->renovacion_porcentaje_pagado_minimo === null && $p->renovacion_cuotas_pagadas_minimas === null) {
            $e['politicas.renovacion_porcentaje_pagado_minimo'][] = 'Si se permite renovación defina el porcentaje pagado o las cuotas pagadas mínimas.';
        }
        if ($p->reestructura_permitida && $p->reestructura_maximo === null) {
            $e['politicas.reestructura_maximo'][] = 'Si se permite reestructura defina el máximo de reestructuras.';
        }
        if (! $p->pago_anticipado_permitido && ! $p->penalizacion_pago_anticipado->isZero()) {
            $e['politicas.penalizacion_pago_anticipado'][] = 'Hay penalización por pago anticipado pero el pago anticipado no está permitido.';
        }

        // Niveles de autorización: contiguos y cubriendo el rango del producto.
        $niveles = $v->nivelesAutorizacion->sortBy(fn ($n) => (string) $n->monto_desde->toScale(2))->values();
        if ($niveles->isNotEmpty() && $v->monto_minimo !== null && $v->monto_maximo !== null) {
            if ($niveles->first()->monto_desde->isGreaterThan($v->monto_minimo)) {
                $e['politicas.niveles_autorizacion'][] = 'Los niveles de autorización no cubren el monto mínimo del producto.';
            }
            $centavo = BigDecimal::of('0.01');
            for ($i = 1; $i < $niveles->count(); $i++) {
                $anterior = $niveles[$i - 1]->monto_hasta;
                if ($anterior === null || ! $anterior->plus($centavo)->isEqualTo($niveles[$i]->monto_desde)) {
                    $e['politicas.niveles_autorizacion'][] = 'Los niveles de autorización deben ser contiguos (el siguiente inicia 0.01 después del anterior).';
                    break;
                }
            }
            $ultimo = $niveles->last()->monto_hasta;
            if ($ultimo !== null && $ultimo->isLessThan($v->monto_maximo)) {
                $e['politicas.niveles_autorizacion'][] = 'Los niveles de autorización no cubren el monto máximo del producto.';
            }
        }
    }
}
