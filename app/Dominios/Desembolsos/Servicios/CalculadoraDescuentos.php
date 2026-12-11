<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Servicios;

use App\Dominios\Contabilidad\Modelos\LineaReglaContabilizacion;
use App\Dominios\Contabilidad\Modelos\ReglaContabilizacion;
use App\Dominios\Desembolsos\Enums\TipoDescuento;
use App\Dominios\Originacion\Modelos\ConceptoCondicionAprobada;
use App\Nucleo\Dinero\Decimal;
use Brick\Math\BigDecimal;
use Illuminate\Support\Facades\DB;

/**
 * Descuentos de producto a partir del snapshot inmutable de condiciones aprobadas (Originación):
 * todo concepto con forma de cobro `descontado_desembolso` y monto inicial resuelto por el Motor
 * (comisión por apertura, seguro, cargo inicial), con su IVA y la cuenta contable de abono.
 */
final class CalculadoraDescuentos
{
    public function __construct(private readonly ConfiguracionDesembolsos $configuracion) {}

    public static function tipoDeConcepto(string $tipoConcepto): TipoDescuento
    {
        return match ($tipoConcepto) {
            'comision' => TipoDescuento::Comision,
            'seguro' => TipoDescuento::Seguro,
            default => TipoDescuento::CargoInicial,
        };
    }

    /**
     * @return list<array{tipo: TipoDescuento, codigo: string, descripcion: string, monto: BigDecimal, iva: BigDecimal, cuenta: string}>
     */
    public function deProducto(int $condicionesAprobadasId): array
    {
        $conceptos = ConceptoCondicionAprobada::query()->where('condiciones_aprobadas_id', $condicionesAprobadasId)
            ->where('forma_cobro', 'descontado_desembolso')->whereNotNull('monto_inicial')->orderBy('id')->get();
        $descuentos = [];
        foreach ($conceptos as $c) {
            $monto = $c->monto_inicial ?? Decimal::cero();
            if (! $monto->isPositive()) {
                continue;
            }
            $tipo = self::tipoDeConcepto($c->tipo_concepto);
            $descuentos[] = [
                'tipo' => $tipo,
                'codigo' => $c->codigo,
                'descripcion' => $c->nombre,
                'monto' => $monto,
                'iva' => $c->iva_inicial ?? Decimal::cero(),
                'cuenta' => $this->cuentaDeConcepto($tipo->conceptoContable()),
            ];
        }

        return $descuentos;
    }

    /**
     * Código de la cuenta de abono que usará la regla genérica `desembolso.ejecutado` para el concepto
     * (cuenta fija de la línea o la variable configurada). Informativo para pantallas y reportes.
     */
    public function cuentaDeConcepto(string $concepto): string
    {
        /** @var ReglaContabilizacion|null $regla */
        $regla = ReglaContabilizacion::query()->where('evento', 'desembolso.ejecutado')->whereNull('producto_id')
            ->whereNull('version_producto_id')->where('activa', true)->orderByDesc('vigente_desde')->first();
        if ($regla !== null) {
            /** @var LineaReglaContabilizacion|null $linea */
            $linea = LineaReglaContabilizacion::query()->where('regla_id', $regla->id)->where('concepto', $concepto)->first();
            if ($linea !== null && $linea->cuenta_abono_id !== null) {
                return (string) DB::table('cuentas_contables')->where('id', $linea->cuenta_abono_id)->value('codigo');
            }
            if ($linea !== null && is_string($linea->variable_abono) && array_key_exists($linea->variable_abono, ConfiguracionDesembolsos::CUENTAS_DEFECTO)) {
                return $this->configuracion->cuenta($linea->variable_abono);
            }
        }

        return match ($concepto) {
            'comision_apertura' => '2.4.01',
            'seguro' => '2.3.01',
            'cargo_inicial' => $this->configuracion->cuenta('cuenta_cargo_inicial'),
            'liquidacion_credito' => $this->configuracion->cuenta('cuenta_puente_refinanciamiento'),
            'garantia_liquida' => $this->configuracion->cuenta('cuenta_garantia_liquida'),
            default => $this->configuracion->cuenta('cuenta_otros_descuentos'),
        };
    }
}
