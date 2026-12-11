<?php

declare(strict_types=1);

namespace App\Dominios\Reestructuras\Acciones;

use App\Dominios\Contabilidad\Enums\TipoPoliza;
use App\Dominios\Contabilidad\Modelos\CatalogoContable;
use App\Dominios\Contabilidad\Modelos\CuentaContable;
use App\Dominios\Contabilidad\Modelos\LineaReglaContabilizacion;
use App\Dominios\Contabilidad\Modelos\ReglaContabilizacion;
use App\Dominios\Creditos\Servicios\ReestructuradorCredito;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;

/**
 * Instala (idempotente) la regla contable del evento `reestructura.capitalizada` que la plantilla base
 * de Contabilidad no trae: la capitalización de intereses/moratorios convierte la cuenta por cobrar en
 * capital. Usa los modelos de Contabilidad sin editar ese dominio. Solo actúa si la empresa ya tiene
 * catálogo vigente con las cuentas de la plantilla (si no, Créditos deja el outbox
 * creditos.contabilizacion_pendiente como con cualquier evento sin regla).
 *
 *   interes:   1.2.01 Capital vigente / 1.2.02     iva_interes:   1.2.01 / 1.2.04
 *   moratorio: 1.2.01 / 1.2.03                     iva_moratorio: 1.2.01 / 2.2.02 (IVA no cobrado)
 *   *_vencido: 1.3.01 Capital vencido / 1.3.02, 1.3.04, 1.3.03, 2.2.02
 * ⚠ PLANTILLA: validar con el contador (docs/reestructuras.md §6).
 */
final class InstalarReglasContablesReestructura
{
    /** @var array<string, array{0: string, 1: string}> */
    public const LINEAS = [
        'interes' => ['1.2.01', '1.2.02'],
        'iva_interes' => ['1.2.01', '1.2.04'],
        'moratorio' => ['1.2.01', '1.2.03'],
        'iva_moratorio' => ['1.2.01', '2.2.02'],
        'interes_vencido' => ['1.3.01', '1.3.02'],
        'iva_interes_vencido' => ['1.3.01', '1.3.04'],
        'moratorio_vencido' => ['1.3.01', '1.3.03'],
        'iva_moratorio_vencido' => ['1.3.01', '2.2.02'],
    ];

    public function __construct(private readonly Auditoria $auditoria) {}

    /** @return bool true si la regla existe (instalada ahora o antes) */
    public function asegurar(): bool
    {
        if (ReglaContabilizacion::query()->where('evento', ReestructuradorCredito::EVENTO_CAPITALIZACION)->where('activa', true)->exists()) {
            return true;
        }
        /** @var CatalogoContable|null $catalogo */
        $catalogo = CatalogoContable::query()->where('vigente', true)->first();
        if ($catalogo === null) {
            return false;
        }
        $codigos = array_unique(array_merge(...array_values(self::LINEAS)));
        $cuentas = CuentaContable::query()->where('catalogo_id', $catalogo->id)->whereIn('codigo', $codigos)->pluck('id', 'codigo');
        if (count($cuentas) !== count($codigos)) {
            return false;
        }

        return DB::transaction(function () use ($cuentas): bool {
            $regla = ReglaContabilizacion::query()->create([
                'evento' => ReestructuradorCredito::EVENTO_CAPITALIZACION,
                'tipo_poliza' => TipoPoliza::Diario,
                'descripcion' => 'Capitalización de intereses por reestructura',
                'vigente_desde' => '2000-01-01',
                'activa' => true,
                'es_plantilla' => true,
            ]);
            $orden = 0;
            foreach (self::LINEAS as $concepto => [$cargo, $abono]) {
                LineaReglaContabilizacion::query()->create([
                    'regla_id' => $regla->id,
                    'concepto' => $concepto,
                    'cuenta_cargo_id' => $cuentas[$cargo],
                    'cuenta_abono_id' => $cuentas[$abono],
                    'orden' => $orden++,
                ]);
            }
            $this->auditoria->registrar('reestructuras.regla_contable.instalada', $regla, null, ['evento' => ReestructuradorCredito::EVENTO_CAPITALIZACION, 'lineas' => count(self::LINEAS)]);

            return true;
        });
    }
}
