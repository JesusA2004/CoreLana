<?php

declare(strict_types=1);

namespace App\Dominios\Creditos\Acciones;

use App\Dominios\Contabilidad\Enums\TipoPoliza;
use App\Dominios\Contabilidad\Modelos\CatalogoContable;
use App\Dominios\Contabilidad\Modelos\CuentaContable;
use App\Dominios\Contabilidad\Modelos\LineaReglaContabilizacion;
use App\Dominios\Contabilidad\Modelos\ReglaContabilizacion;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;

/**
 * Instala (idempotente, por empresa en contexto) las reglas contables de los AJUSTES del crédito que la
 * plantilla base de Contabilidad no trae. Usa los modelos de Contabilidad sin editar ese dominio (mismo
 * patrón que Reestructuras). Solo actúa si hay catálogo vigente con las cuentas de la plantilla; si no,
 * ContabilizadorCreditos deja el outbox creditos.contabilizacion_pendiente.
 *
 *  interes.devengo_ajustado (reverso parcial del devengo ordinario):
 *    interes 4.1.01 / 1.2.02 · iva_interes 2.2.02 / 1.2.04 · interes_cartera_vencida 7.2.01 / 7.1.01
 *  moratorio.ajustado (moratorio recalculado a la baja por un movimiento con fecha valor anterior):
 *    moratorio 4.1.02 / 1.2.03 · moratorio_liberado 1.2.03 / 2.3.03 · iva_moratorio_liberado 2.2.01 / 2.3.03
 *    (lo ya cobrado que resultó no adeudado pasa a saldo a favor del cliente).
 * ⚠ PLANTILLA: validar con el contador.
 */
final class InstalarReglasContablesCreditos
{
    /** @var array<string, array{0: string, 1: array<string, array{0: string, 1: string}>}> */
    public const REGLAS = [
        'interes.devengo_ajustado' => ['Ajuste (reverso) de devengo de intereses ordinarios', [
            'interes' => ['4.1.01', '1.2.02'],
            'iva_interes' => ['2.2.02', '1.2.04'],
            'interes_cartera_vencida' => ['7.2.01', '7.1.01'],
        ]],
        'moratorio.ajustado' => ['Ajuste de intereses moratorios por fecha valor anterior', [
            'moratorio' => ['4.1.02', '1.2.03'],
            'moratorio_liberado' => ['1.2.03', '2.3.03'],
            'iva_moratorio_liberado' => ['2.2.01', '2.3.03'],
        ]],
    ];

    public function __construct(private readonly Auditoria $auditoria) {}

    public function asegurar(string $evento): bool
    {
        if (! isset(self::REGLAS[$evento])) {
            return false;
        }
        if (ReglaContabilizacion::query()->where('evento', $evento)->where('activa', true)->exists()) {
            return true;
        }
        /** @var CatalogoContable|null $catalogo */
        $catalogo = CatalogoContable::query()->where('vigente', true)->first();
        if ($catalogo === null) {
            return false;
        }
        [$descripcion, $lineas] = self::REGLAS[$evento];
        $codigos = array_values(array_unique(array_merge(...array_values($lineas))));
        $cuentas = CuentaContable::query()->where('catalogo_id', $catalogo->id)->whereIn('codigo', $codigos)->pluck('id', 'codigo');
        if (count($cuentas) !== count($codigos)) {
            return false;
        }

        return DB::transaction(function () use ($evento, $descripcion, $lineas, $cuentas): bool {
            $regla = ReglaContabilizacion::query()->create([
                'evento' => $evento,
                'tipo_poliza' => TipoPoliza::Diario,
                'descripcion' => $descripcion,
                'vigente_desde' => '2000-01-01',
                'activa' => true,
                'es_plantilla' => true,
            ]);
            $orden = 0;
            foreach ($lineas as $concepto => [$cargo, $abono]) {
                LineaReglaContabilizacion::query()->create([
                    'regla_id' => $regla->id,
                    'concepto' => $concepto,
                    'cuenta_cargo_id' => $cuentas[$cargo],
                    'cuenta_abono_id' => $cuentas[$abono],
                    'orden' => $orden++,
                ]);
            }
            $this->auditoria->registrar('creditos.regla_contable.instalada', $regla, null, ['evento' => $evento, 'lineas' => count($lineas)]);

            return true;
        });
    }
}
