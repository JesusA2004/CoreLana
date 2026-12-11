<?php

declare(strict_types=1);

namespace App\Dominios\Gastos\Acciones;

use App\Dominios\Contabilidad\Modelos\CatalogoContable;
use App\Dominios\Contabilidad\Modelos\CuentaContable;
use App\Dominios\Gastos\Enums\AlcanceAtribucionGasto;
use App\Dominios\Gastos\Enums\TipoKpiGasto;
use App\Dominios\Gastos\Modelos\CategoriaGasto;
use App\Dominios\Gastos\Modelos\ClasificacionGasto;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;

/**
 * Instala (idempotente, por clave) el catálogo base de gastos de la empresa en contexto:
 * clasificaciones KPI/OPEX (D.5 del análisis Lendus) y las categorías de Lendus con sus
 * subcategorías, más las reglas contables de Gastos. Todo es configurable después.
 *
 * ⚠ PLANTILLA: las categorías raíz apuntan a 5.3.01 (Gastos de administración) si existe en el
 * catálogo vigente; el contador debe asignar las cuentas reales (p. ej. préstamos intersucursales
 * y envío de utilidad a corporativo suelen ir a cuentas intercompañía, no a gasto).
 */
final class InstalarCatalogoGastosBase
{
    /**
     * clave => [nombre, tipo KPI, cuenta_para_opex, cuenta_para_ebitda].
     *
     * @var array<string, array{0: string, 1: TipoKpiGasto, 2: bool, 3: bool}>
     */
    public const CLASIFICACIONES = [
        'renta' => ['Renta', TipoKpiGasto::Opex, true, true],
        'servicios' => ['Servicios (luz, agua, teléfono, internet)', TipoKpiGasto::Opex, true, true],
        'combustible' => ['Combustible', TipoKpiGasto::Opex, true, true],
        'viaticos' => ['Viáticos', TipoKpiGasto::Opex, true, true],
        'papeleria' => ['Papelería', TipoKpiGasto::Opex, true, true],
        'mantenimiento' => ['Mantenimiento', TipoKpiGasto::Opex, true, true],
        'comisiones' => ['Comisiones', TipoKpiGasto::Opex, true, true],
        'impuestos' => ['Impuestos y derechos', TipoKpiGasto::Opex, true, false],
        'otros' => ['Otros gastos operativos', TipoKpiGasto::Opex, true, true],
        'nomina' => ['Nómina (cubierta por NOI)', TipoKpiGasto::NominaCubiertaNoi, false, false],
        'nomina_empleado' => ['Gastos de empleado (finiquitos, médicos, motos)', TipoKpiGasto::NominaEmpleado, false, true],
        'deducciones' => ['Deducciones y anticipos de nómina', TipoKpiGasto::OtroExcluido, false, false],
        'polizas' => ['Pólizas (seguros puente)', TipoKpiGasto::Polizas, false, false],
        'fondeo_intersucursal' => ['Préstamos intersucursales', TipoKpiGasto::FondeoIntersucursal, false, false],
        'excedente_corporativo' => ['Envío de utilidad a corporativo', TipoKpiGasto::ExcedenteCorporativo, false, false],
    ];

    /**
     * clave => [nombre (= texto Lendus), clasificación, requiere comprobante, padre].
     *
     * @var array<string, array{0: string, 1: string|null, 2: bool, 3: string|null}>
     */
    public const CATEGORIAS = [
        'pagos_servicios' => ['Pagos y Servicios', 'servicios', true, null],
        'renta_local' => ['Renta de local', 'renta', true, 'pagos_servicios'],
        'servicios_basicos' => ['Luz, agua, teléfono e internet', null, true, 'pagos_servicios'],
        'protocolares' => ['Protocolares', 'otros', true, null],
        'emergentes' => ['Emergentes', 'otros', true, null],
        'deducciones' => ['Deducciones', 'deducciones', false, null],
        'gastos_operativos' => ['Gastos Operativos', 'otros', true, null],
        'combustible' => ['Combustible', 'combustible', true, 'gastos_operativos'],
        'viaticos' => ['Viáticos', 'viaticos', true, 'gastos_operativos'],
        'papeleria' => ['Papelería', 'papeleria', true, 'gastos_operativos'],
        'mantenimiento' => ['Mantenimiento', 'mantenimiento', true, 'gastos_operativos'],
        'polizas' => ['Pólizas', 'polizas', false, null],
        'nomina_capital_humano' => ['Nómina y Capital Humano', 'nomina', false, null],
        'pago_finiquito' => ['Pago finiquito', 'nomina_empleado', true, 'nomina_capital_humano'],
        'gastos_medicos' => ['Gastos médicos', 'nomina_empleado', true, 'nomina_capital_humano'],
        'prestamos_intersucursales' => ['Préstamos Intersucursales', 'fondeo_intersucursal', false, null],
        'envio_utilidad_corporativo' => ['Envío de utilidad a corporativo', 'excedente_corporativo', false, null],
    ];

    /**
     * Atribución sugerida por categoría (las subcategorías sin valor heredan la del padre).
     *
     * @var array<string, AlcanceAtribucionGasto>
     */
    public const ALCANCES_POR_OMISION = [
        'pagos_servicios' => AlcanceAtribucionGasto::Sucursal,
        'protocolares' => AlcanceAtribucionGasto::Sucursal,
        'emergentes' => AlcanceAtribucionGasto::Sucursal,
        'deducciones' => AlcanceAtribucionGasto::Individual,
        'gastos_operativos' => AlcanceAtribucionGasto::Sucursal,
        'combustible' => AlcanceAtribucionGasto::Individual,
        'viaticos' => AlcanceAtribucionGasto::Individual,
        'polizas' => AlcanceAtribucionGasto::Sucursal,
        'nomina_capital_humano' => AlcanceAtribucionGasto::Individual,
        'prestamos_intersucursales' => AlcanceAtribucionGasto::Sucursal,
        'envio_utilidad_corporativo' => AlcanceAtribucionGasto::Empresa,
    ];

    public function __construct(
        private readonly InstalarReglasContablesGastos $reglas,
        private readonly Auditoria $auditoria,
    ) {}

    /**
     * @return array{clasificaciones: int, categorias: int, reglas: list<string>}
     */
    public function ejecutar(): array
    {
        return DB::transaction(function () {
            $clasificaciones = [];
            $nuevasClasificaciones = 0;
            $orden = 0;
            foreach (self::CLASIFICACIONES as $clave => [$nombre, $tipo, $opex, $ebitda]) {
                $existente = ClasificacionGasto::query()->where('clave', $clave)->lockForUpdate()->first();
                if ($existente === null) {
                    $existente = ClasificacionGasto::query()->create([
                        'clave' => $clave, 'nombre' => $nombre, 'tipo_kpi' => $tipo,
                        'cuenta_para_opex' => $opex, 'cuenta_para_ebitda' => $ebitda, 'orden' => $orden,
                    ]);
                    $nuevasClasificaciones++;
                }
                $clasificaciones[$clave] = $existente->id;
                $orden++;
            }

            $cuentaGasto = null;
            $catalogo = CatalogoContable::vigente();
            if ($catalogo !== null) {
                $cuentaGasto = CuentaContable::query()->where('catalogo_id', $catalogo->id)->where('codigo', '5.3.01')->value('id');
            }

            $categorias = [];
            $nuevasCategorias = 0;
            $orden = 0;
            foreach (self::CATEGORIAS as $clave => [$nombre, $clasificacion, $comprobante, $padre]) {
                $existente = CategoriaGasto::query()->where('clave', $clave)->lockForUpdate()->first();
                if ($existente === null) {
                    $existente = CategoriaGasto::query()->create([
                        'clave' => $clave,
                        'nombre' => $nombre,
                        'nombre_lendus' => $nombre,
                        'padre_id' => $padre !== null ? ($categorias[$padre] ?? null) : null,
                        'clasificacion_id' => $clasificacion !== null ? ($clasificaciones[$clasificacion] ?? null) : null,
                        'cuenta_contable_id' => $padre === null ? $cuentaGasto : null,
                        'requiere_comprobante' => $comprobante,
                        'alcance_por_omision' => self::ALCANCES_POR_OMISION[$clave] ?? null,
                        'iva_aplicable' => $comprobante,
                        'orden' => $orden,
                    ]);
                    $nuevasCategorias++;
                }
                $categorias[$clave] = $existente->id;
                $orden++;
            }

            $reglas = $catalogo !== null ? $this->reglas->ejecutar() : [];

            if ($nuevasClasificaciones + $nuevasCategorias > 0 || $reglas !== []) {
                $this->auditoria->registrar('gastos.catalogo.instalar', null, null, [
                    'clasificaciones' => $nuevasClasificaciones, 'categorias' => $nuevasCategorias, 'reglas' => $reglas, 'plantilla' => true,
                ]);
            }

            return ['clasificaciones' => $nuevasClasificaciones, 'categorias' => $nuevasCategorias, 'reglas' => $reglas];
        });
    }
}
