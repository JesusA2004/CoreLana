<?php

declare(strict_types=1);

namespace App\Dominios\Desembolsos\Acciones;

use App\Dominios\Contabilidad\Modelos\LineaReglaContabilizacion;
use App\Dominios\Contabilidad\Modelos\ReglaContabilizacion;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;

/**
 * Agrega (idempotente) a la regla GENÉRICA vigente de `desembolso.ejecutado` de la empresa en contexto las
 * líneas de los descuentos que la plantilla base de Contabilidad no trae. Nunca modifica líneas existentes.
 * Todas usan cuentas VARIABLES que aporta el evento (ConfiguracionDesembolsos), así el contador las
 * redirige por configuración sin tocar la regla:
 *
 *   cargo_inicial:        @medio_pago / @cuenta_cargo_inicial            (4.2.02)
 *   iva_cargo, iva_seguro: @medio_pago / @cuenta_iva_trasladado          (2.2.01)
 *   liquidacion_credito:  @medio_pago / @cuenta_puente_refinanciamiento  (2.3.05; el pago DESCUENTO del crédito
 *                         anterior se contabiliza con esa misma cuenta como medio y la deja en cero)
 *   garantia_liquida:     @medio_pago / @cuenta_garantia_liquida         (2.3.05)
 *   otros_descuentos:     @medio_pago / @cuenta_otros_descuentos         (2.3.05)
 *
 * ⚠ PLANTILLA: el contador debe validar cuentas y tratamiento.
 */
final class InstalarReglasContablesDesembolsos
{
    /** concepto => variable de la cuenta de abono */
    public const LINEAS = [
        'cargo_inicial' => 'cuenta_cargo_inicial',
        'iva_cargo' => 'cuenta_iva_trasladado',
        'iva_seguro' => 'cuenta_iva_trasladado',
        'liquidacion_credito' => 'cuenta_puente_refinanciamiento',
        'garantia_liquida' => 'cuenta_garantia_liquida',
        'otros_descuentos' => 'cuenta_otros_descuentos',
    ];

    public function __construct(private readonly Auditoria $auditoria) {}

    /**
     * @return list<string> conceptos agregados en esta llamada
     */
    public function ejecutar(): array
    {
        return DB::transaction(function (): array {
            /** @var ReglaContabilizacion|null $regla */
            $regla = ReglaContabilizacion::query()->where('evento', 'desembolso.ejecutado')
                ->whereNull('producto_id')->whereNull('version_producto_id')->where('activa', true)
                ->orderByDesc('vigente_desde')->lockForUpdate()->first();
            if ($regla === null) {
                return [];
            }
            $existentes = LineaReglaContabilizacion::query()->where('regla_id', $regla->id)->pluck('concepto')->all();
            $orden = (int) LineaReglaContabilizacion::query()->where('regla_id', $regla->id)->max('orden');
            $agregados = [];
            foreach (self::LINEAS as $concepto => $variable) {
                if (in_array($concepto, $existentes, true)) {
                    continue;
                }
                LineaReglaContabilizacion::query()->create([
                    'regla_id' => $regla->id,
                    'concepto' => $concepto,
                    'cuenta_cargo_id' => null,
                    'variable_cargo' => 'medio_pago',
                    'tercero_cargo' => null,
                    'cuenta_abono_id' => null,
                    'variable_abono' => $variable,
                    'tercero_abono' => 'principal',
                    'descripcion' => 'Descuento al desembolso (plantilla Desembolsos)',
                    'orden' => ++$orden,
                ]);
                $agregados[] = $concepto;
            }
            if ($agregados !== []) {
                $this->auditoria->registrar('desembolsos.reglas_contables.instalar', $regla, null, ['conceptos' => $agregados, 'plantilla' => true]);
            }

            return $agregados;
        });
    }
}
