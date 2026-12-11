<?php

namespace App\Dominios\Productos\Acciones;

use App\Dominios\MotorFinanciero\Enums\TipoConcepto;
use App\Dominios\Productos\Enums\FormaCobro;
use App\Dominios\Productos\Enums\MomentoConcepto;
use App\Dominios\Productos\Enums\TipoCalculoConcepto;
use App\Dominios\Productos\Excepciones\ErrorConfiguracionProducto;
use App\Dominios\Productos\Modelos\CargoProducto;
use App\Dominios\Productos\Modelos\ConceptoConfigurable;
use App\Dominios\Productos\Modelos\SeguroProducto;
use App\Dominios\Productos\Modelos\VersionProducto;
use App\Dominios\Productos\Servicios\GuardiaBorrador;
use App\Dominios\Productos\Soporte\ErroresBd;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

/**
 * Crea o modifica un cargo o un seguro de un borrador.
 *
 * Combinaciones válidas (también CHECK en BD):
 *   al_inicio  -> descontado_desembolso | financiado | en_cuotas ; monto_fijo | porcentaje_monto
 *   periodico  -> en_cuotas ; cualquier tipo de cálculo ; periodicidad opcional (NULL = cada cuota)
 *   eventual   -> al_evento ; monto_fijo | porcentaje_monto | porcentaje_saldo (solo cargos)
 *   cargo_inicial solo al_inicio; cargo_adicional solo periodico/eventual; comision cualquiera.
 */
final class GuardarConceptoProducto
{
    public function __construct(private readonly GuardiaBorrador $guardia, private readonly Auditoria $auditoria) {}

    /**
     * @template T of ConceptoConfigurable
     *
     * @param  T  $concepto  instancia nueva (sin guardar) o existente
     * @param  array<string, mixed>  $datos
     * @return T
     */
    public function ejecutar(VersionProducto $version, ConceptoConfigurable $concepto, array $datos): ConceptoConfigurable
    {
        return DB::transaction(fn () => ErroresBd::traducir(function () use ($version, $concepto, $datos) {
            $v = $this->guardia->bloquear($version);

            if ($concepto->exists && $concepto->version_producto_id !== $v->id) {
                throw ErrorConfiguracionProducto::validacion(['concepto' => ['El concepto no pertenece a la versión.']]);
            }
            if (! $concepto->exists) {
                $concepto->forceFill(['version_producto_id' => $v->id]);
            }

            $antes = $concepto->exists ? $concepto->only($concepto::campos()) : null;
            $concepto->fill(Arr::only($datos, $concepto::campos()));

            // El tipo de cálculo determina qué columna de valor se usa.
            if (in_array($concepto->tipo_calculo, [TipoCalculoConcepto::MontoFijo, TipoCalculoConcepto::PorCuota], true)) {
                $concepto->tasa = null;
            } else {
                $concepto->monto = null;
            }

            $e = self::errores($concepto);
            $duplicada = $concepto::query()->where('version_producto_id', $v->id)->where('clave', $concepto->clave)
                ->when($concepto->exists, fn ($q) => $q->whereKeyNot($concepto->id))->exists();
            if ($duplicada) {
                $e['clave'][] = 'Ya existe un concepto con esa clave en la versión.';
            }
            if ($e !== []) {
                throw ErrorConfiguracionProducto::validacion($e);
            }

            $concepto->save();
            $tipo = $concepto instanceof SeguroProducto ? 'seguro' : 'cargo';
            $this->auditoria->registrar(
                "productos.{$tipo}.".($antes === null ? 'creado' : 'modificado'),
                $concepto,
                $antes,
                $concepto->only($concepto::campos()),
                ['version_uuid' => $v->uuid],
            );

            return $concepto;
        }));
    }

    /**
     * @return array<string, list<string>>
     */
    public static function errores(ConceptoConfigurable $c): array
    {
        $e = [];
        $calculo = $c->tipo_calculo;
        $momento = $c->momento;
        $forma = $c->forma_cobro;

        if (in_array($calculo, [TipoCalculoConcepto::MontoFijo, TipoCalculoConcepto::PorCuota], true) && $c->monto === null) {
            $e['monto'][] = 'El tipo de cálculo requiere un monto.';
        }
        if (in_array($calculo, [TipoCalculoConcepto::PorcentajeMonto, TipoCalculoConcepto::PorcentajeSaldo], true) && $c->tasa === null) {
            $e['tasa'][] = 'El tipo de cálculo requiere una tasa (fracción).';
        }

        $formaValida = match ($momento) {
            MomentoConcepto::AlInicio => in_array($forma, [FormaCobro::DescontadoDesembolso, FormaCobro::Financiado, FormaCobro::EnCuotas], true),
            MomentoConcepto::Periodico => $forma === FormaCobro::EnCuotas,
            MomentoConcepto::Eventual => $forma === FormaCobro::AlEvento,
        };
        if (! $formaValida) {
            $e['forma_cobro'][] = "La forma de cobro {$forma->value} no es válida para el momento {$momento->value}.";
        }
        if ($momento === MomentoConcepto::AlInicio && ! in_array($calculo, [TipoCalculoConcepto::MontoFijo, TipoCalculoConcepto::PorcentajeMonto], true)) {
            $e['tipo_calculo'][] = 'Un concepto al inicio solo puede ser monto fijo o porcentaje del monto.';
        }
        if ($momento === MomentoConcepto::Eventual && $calculo === TipoCalculoConcepto::PorCuota) {
            $e['tipo_calculo'][] = 'Un concepto eventual no puede calcularse por cuota.';
        }
        if ($c->periodicidad !== null && $momento !== MomentoConcepto::Periodico) {
            $e['periodicidad'][] = 'La periodicidad solo aplica a conceptos periódicos.';
        }

        if ($c instanceof CargoProducto) {
            $tipo = $c->tipo_concepto;
            if (! in_array($tipo, CargoProducto::TIPOS_CONCEPTO, true)) {
                $e['tipo_concepto'][] = 'Un cargo solo puede ser comision, cargo_inicial o cargo_adicional.';
            } elseif ($tipo === TipoConcepto::CargoInicial && $momento !== MomentoConcepto::AlInicio) {
                $e['tipo_concepto'][] = 'Un cargo_inicial solo puede generarse al inicio.';
            } elseif ($tipo === TipoConcepto::CargoAdicional && $momento === MomentoConcepto::AlInicio) {
                $e['tipo_concepto'][] = 'Un cargo_adicional es periódico o eventual; use cargo_inicial o comision al inicio.';
            }
        }
        if ($c instanceof SeguroProducto && $momento === MomentoConcepto::Eventual) {
            $e['momento'][] = 'Un seguro solo puede cobrarse al inicio o periódicamente.';
        }

        return $e;
    }
}
