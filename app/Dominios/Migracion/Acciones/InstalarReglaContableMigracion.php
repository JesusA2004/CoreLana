<?php

declare(strict_types=1);

namespace App\Dominios\Migracion\Acciones;

use App\Dominios\Contabilidad\Enums\TipoPoliza;
use App\Dominios\Contabilidad\Modelos\CatalogoContable;
use App\Dominios\Contabilidad\Modelos\CuentaContable;
use App\Dominios\Contabilidad\Modelos\LineaReglaContabilizacion;
use App\Dominios\Contabilidad\Modelos\ReglaContabilizacion;
use App\Dominios\Contabilidad\Servicios\ServicioCatalogo;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;

/**
 * Instala (idempotente, empresa en contexto) la regla del evento `migracion.saldos_iniciales` y la
 * cuenta puente 2.9.01 si el catálogo vigente no la tiene. Usa los modelos/servicios de Contabilidad
 * sin editar ese dominio (mismo patrón que Créditos y Reestructuras).
 *
 *  Cartera vigente:  capital 1.2.01 · interes 1.2.02 · iva_interes 1.2.04 · moratorio 1.2.03 · cargo 1.2.05
 *  Cartera vencida:  capital_vencido 1.3.01 · interes_vencido 1.3.02 · iva_interes_vencido 1.3.04 · moratorio_vencido 1.3.03
 *  Todas contra 2.9.01 «Cuenta puente de migración» (se salda al migrar los saldos contables del
 *  sistema anterior).
 * ⚠ PLANTILLA: validar con el contador.
 */
final class InstalarReglaContableMigracion
{
    public const EVENTO = 'migracion.saldos_iniciales';

    public const CUENTA_PUENTE = '2.9.01';

    /** @var array<string, string> concepto => cuenta de cargo */
    public const LINEAS = [
        'capital' => '1.2.01',
        'interes' => '1.2.02',
        'iva_interes' => '1.2.04',
        'moratorio' => '1.2.03',
        'cargo' => '1.2.05',
        'capital_vencido' => '1.3.01',
        'interes_vencido' => '1.3.02',
        'iva_interes_vencido' => '1.3.04',
        'moratorio_vencido' => '1.3.03',
    ];

    public function __construct(private readonly Auditoria $auditoria, private readonly ServicioCatalogo $catalogos) {}

    public function asegurar(): bool
    {
        if (ReglaContabilizacion::query()->where('evento', self::EVENTO)->where('activa', true)->exists()) {
            return true;
        }
        /** @var CatalogoContable|null $catalogo */
        $catalogo = CatalogoContable::query()->where('vigente', true)->first();
        if ($catalogo === null) {
            return false;
        }

        return DB::transaction(function () use ($catalogo): bool {
            $existe = fn (string $codigo): bool => CuentaContable::query()->where('catalogo_id', $catalogo->id)->where('codigo', $codigo)->exists();
            if (! $existe('2')) {
                return false;
            }
            if (! $existe('2.9')) {
                $this->catalogos->crearCuenta(['codigo' => '2.9', 'nombre' => 'Cuentas puente', 'padre' => '2', 'acepta_movimientos' => false], $catalogo);
            }
            if (! $existe(self::CUENTA_PUENTE)) {
                $this->catalogos->crearCuenta(['codigo' => self::CUENTA_PUENTE, 'nombre' => 'Cuenta puente de migración (sistema anterior)', 'padre' => '2.9', 'acepta_movimientos' => true], $catalogo);
            }
            $codigos = [...array_values(self::LINEAS), self::CUENTA_PUENTE];
            $cuentas = CuentaContable::query()->where('catalogo_id', $catalogo->id)->whereIn('codigo', $codigos)->pluck('id', 'codigo');
            if (count($cuentas) !== count(array_unique($codigos))) {
                return false;
            }
            $regla = ReglaContabilizacion::query()->create([
                'evento' => self::EVENTO,
                'tipo_poliza' => TipoPoliza::Diario,
                'descripcion' => 'Saldos iniciales de cartera migrada del sistema anterior',
                'vigente_desde' => '2000-01-01',
                'activa' => true,
                'es_plantilla' => true,
            ]);
            $orden = 0;
            foreach (self::LINEAS as $concepto => $cargo) {
                LineaReglaContabilizacion::query()->create([
                    'regla_id' => $regla->id,
                    'concepto' => $concepto,
                    'cuenta_cargo_id' => $cuentas[$cargo],
                    'cuenta_abono_id' => $cuentas[self::CUENTA_PUENTE],
                    'orden' => $orden++,
                ]);
            }
            $this->auditoria->registrar('migracion.regla_contable.instalada', $regla, null, ['evento' => self::EVENTO, 'lineas' => count(self::LINEAS)]);

            return true;
        });
    }
}
