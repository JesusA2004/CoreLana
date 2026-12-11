<?php

namespace App\Dominios\Contabilidad\Acciones;

use App\Dominios\Contabilidad\Enums\NaturalezaCuenta;
use App\Dominios\Contabilidad\Enums\TipoCuenta;
use App\Dominios\Contabilidad\Enums\TipoPoliza;
use App\Dominios\Contabilidad\Modelos\CatalogoContable;
use App\Dominios\Contabilidad\Modelos\CuentaContable;
use App\Dominios\Contabilidad\Modelos\LineaReglaContabilizacion;
use App\Dominios\Contabilidad\Modelos\ReglaContabilizacion;
use App\Dominios\Contabilidad\Servicios\ServicioCatalogo;
use App\Nucleo\Auditoria\Auditoria;
use Illuminate\Support\Facades\DB;

/**
 * Instala en la empresa en contexto un catálogo de cuentas BASE para una entidad
 * otorgante de crédito en México (estructura inspirada en el criterio contable de
 * cartera: vigente / vencida / estimación preventiva) y las reglas de contabilización
 * por omisión para los eventos financieros del core.
 *
 * ⚠ PLANTILLA: el catálogo, los códigos agrupadores y las reglas DEBEN ser validados por
 * el contador de la empresa antes de operar (ver docs/reglas-contables.md, "Decisiones
 * que requieren validación de un contador"). Se marca es_plantilla = true.
 *
 * Idempotente: si la empresa ya tiene catálogo vigente, lo devuelve sin modificarlo.
 */
final class InstalarCatalogoBase
{
    /**
     * [código, nombre, detalle, requiere_auxiliar, tipo (solo nivel 1), naturaleza explícita].
     *
     * @var list<array{0: string, 1: string, 2: bool, 3?: bool, 4?: TipoCuenta|null, 5?: NaturalezaCuenta|null}>
     */
    private const CUENTAS = [
        ['1', 'ACTIVO', false, false, TipoCuenta::Activo],
        ['1.1', 'Disponibilidades', false],
        ['1.1.01', 'Caja', true, true],
        ['1.1.02', 'Bancos', true, true],
        ['1.1.03', 'Efectivo en tránsito (remesas de gestores)', true, true],
        ['1.2', 'Cartera de crédito vigente', false],
        ['1.2.01', 'Capital vigente', true, true],
        ['1.2.02', 'Intereses ordinarios devengados no cobrados', true, true],
        ['1.2.03', 'Intereses moratorios devengados no cobrados', true, true],
        ['1.2.04', 'IVA de intereses por cobrar', true, true],
        ['1.2.05', 'Comisiones y cargos por cobrar', true, true],
        ['1.3', 'Cartera de crédito vencida', false],
        ['1.3.01', 'Capital vencido', true, true],
        ['1.3.02', 'Intereses ordinarios vencidos', true, true],
        ['1.3.03', 'Intereses moratorios vencidos', true, true],
        ['1.3.04', 'IVA de intereses vencidos por cobrar', true, true],
        ['1.4', 'Estimación preventiva para riesgos crediticios', false, false, null, NaturalezaCuenta::Acreedora],
        ['1.4.01', 'Estimación preventiva de cartera', true, false, null, NaturalezaCuenta::Acreedora],
        ['1.5', 'Otras cuentas por cobrar', false],
        ['1.5.01', 'Deudores diversos - faltantes de caja', true, true],
        ['1.5.02', 'Deudores diversos - otros', true, true],
        ['1.5.03', 'IVA acreditable', true],

        ['2', 'PASIVO', false, false, TipoCuenta::Pasivo],
        ['2.1', 'Préstamos bancarios y de otros organismos', false],
        ['2.1.01', 'Préstamos de fondeo', true, true],
        ['2.2', 'Impuestos por pagar', false],
        ['2.2.01', 'IVA trasladado cobrado', true],
        ['2.2.02', 'IVA trasladado no cobrado (por trasladar)', true],
        ['2.3', 'Acreedores diversos', false],
        ['2.3.01', 'Primas de seguros por enterar a aseguradoras', true],
        ['2.3.02', 'Sobrantes de caja', true],
        ['2.3.03', 'Pagos anticipados y saldos a favor de clientes', true, true],
        ['2.3.04', 'Pagos no identificados', true],
        ['2.3.05', 'Otros acreedores diversos', true],
        ['2.4', 'Créditos diferidos', false],
        ['2.4.01', 'Comisiones por apertura por devengar', true, true],

        ['3', 'CAPITAL CONTABLE', false, false, TipoCuenta::Capital],
        ['3.1', 'Capital contribuido', false],
        ['3.1.01', 'Capital social', true],
        ['3.2', 'Capital ganado', false],
        ['3.2.01', 'Resultados de ejercicios anteriores', true],
        ['3.2.02', 'Resultado del ejercicio', true],

        ['4', 'INGRESOS', false, false, TipoCuenta::Ingreso],
        ['4.1', 'Ingresos por intereses', false],
        ['4.1.01', 'Intereses ordinarios de cartera', true],
        ['4.1.02', 'Intereses moratorios', true],
        ['4.1.03', 'Comisiones por apertura devengadas', true],
        ['4.2', 'Comisiones y tarifas cobradas', false],
        ['4.2.01', 'Comisiones cobradas', true],
        ['4.2.02', 'Otros cargos cobrados', true],
        ['4.3', 'Otros ingresos de la operación', false],
        ['4.3.01', 'Recuperación de cartera castigada', true],
        ['4.3.02', 'Otros ingresos', true],

        ['5', 'GASTOS', false, false, TipoCuenta::Gasto],
        ['5.1', 'Estimación preventiva para riesgos crediticios', false],
        ['5.1.01', 'Constitución de estimación preventiva', true],
        ['5.2', 'Quebrantos y bonificaciones', false],
        ['5.2.01', 'Quebrantos de cartera', true],
        ['5.2.02', 'Condonaciones y bonificaciones', true],
        ['5.2.03', 'Quebrantos por faltantes de caja', true],
        ['5.3', 'Gastos de administración y promoción', false],
        ['5.3.01', 'Gastos de administración', true],
        ['5.4', 'Gastos por intereses', false],
        ['5.4.01', 'Intereses por préstamos de fondeo', true],

        ['7', 'CUENTAS DE ORDEN', false, false, TipoCuenta::Orden],
        ['7.1', 'Cuentas de orden deudoras', false],
        ['7.1.01', 'Intereses devengados de cartera vencida', true, true],
        ['7.1.02', 'Créditos castigados', true, true],
        ['7.2', 'Cuentas de orden acreedoras', false, false, null, NaturalezaCuenta::Acreedora],
        ['7.2.01', 'Intereses devengados de cartera vencida (contracuenta)', true, false, null, NaturalezaCuenta::Acreedora],
        ['7.2.02', 'Créditos castigados (contracuenta)', true, false, null, NaturalezaCuenta::Acreedora],
    ];

    /** Variable de cuenta aportada por el evento (caja o cuenta bancaria del medio de pago). */
    private const MP = '@medio_pago';

    /**
     * evento => [tipo de póliza, descripción, [concepto => [cargo, abono, rol tercero cargo, rol tercero abono]]].
     * Cuenta '@x' = variable x del evento (EventoContable::$cuentas['x']).
     *
     * @var array<string, array{0: TipoPoliza, 1: string, 2: array<string, array{0: string, 1: string, 2?: string|null, 3?: string|null}>}>
     */
    public const REGLAS = [
        'desembolso.ejecutado' => [TipoPoliza::Egreso, 'Desembolso de crédito', [
            'capital' => ['1.2.01', self::MP],
            'comision_apertura' => [self::MP, '2.4.01'],
            'iva_comision' => [self::MP, '2.2.01'],
            'seguro' => [self::MP, '2.3.01'],
        ]],
        'pago.aplicado' => [TipoPoliza::Ingreso, 'Aplicación de pago a crédito', [
            'capital' => [self::MP, '1.2.01'],
            'interes' => [self::MP, '1.2.02'],
            'iva_interes' => [self::MP, '1.2.04'],
            'moratorio' => [self::MP, '1.2.03'],
            'iva_moratorio' => [self::MP, '2.2.01'],
            'comision' => [self::MP, '1.2.05'],
            'cargo' => [self::MP, '1.2.05'],
            'iva_comision' => [self::MP, '2.2.01'],
            'seguro' => [self::MP, '2.3.01'],
            'capital_vencido' => [self::MP, '1.3.01'],
            'interes_vencido' => [self::MP, '1.3.02'],
            'moratorio_vencido' => [self::MP, '1.3.03'],
            'iva_interes_vencido' => [self::MP, '1.3.04'],
            'excedente' => [self::MP, '2.3.03'],
        ]],
        'pago.reversado' => [TipoPoliza::Diario, 'Reverso de pago aplicado', [
            'capital' => ['1.2.01', self::MP],
            'interes' => ['1.2.02', self::MP],
            'iva_interes' => ['1.2.04', self::MP],
            'moratorio' => ['1.2.03', self::MP],
            'iva_moratorio' => ['2.2.01', self::MP],
            'comision' => ['1.2.05', self::MP],
            'cargo' => ['1.2.05', self::MP],
            'iva_comision' => ['2.2.01', self::MP],
            'seguro' => ['2.3.01', self::MP],
            'capital_vencido' => ['1.3.01', self::MP],
            'interes_vencido' => ['1.3.02', self::MP],
            'moratorio_vencido' => ['1.3.03', self::MP],
            'iva_interes_vencido' => ['1.3.04', self::MP],
            'excedente' => ['2.3.03', self::MP],
        ]],
        'interes.devengado' => [TipoPoliza::Diario, 'Devengo de intereses ordinarios', [
            'interes' => ['1.2.02', '4.1.01'],
            'iva_interes' => ['1.2.04', '2.2.02'],
            'interes_cartera_vencida' => ['7.1.01', '7.2.01'],
        ]],
        'moratorio.devengado' => [TipoPoliza::Diario, 'Devengo de intereses moratorios', [
            'moratorio' => ['1.2.03', '4.1.02'],
        ]],
        'iva.trasladado' => [TipoPoliza::Diario, 'Traslado de IVA cobrado', [
            'iva' => ['2.2.02', '2.2.01'],
        ]],
        'reestructura.aplicada' => [TipoPoliza::Diario, 'Reestructura de crédito', [
            'capital' => ['1.2.01', '1.2.01', 'credito_nuevo', 'credito_anterior'],
            'capital_vencido' => ['1.2.01', '1.3.01', 'credito_nuevo', 'credito_anterior'],
            'interes_capitalizado' => ['1.2.01', '1.2.02', 'credito_nuevo', 'credito_anterior'],
            'interes_vencido_capitalizado' => ['1.2.01', '1.3.02', 'credito_nuevo', 'credito_anterior'],
        ]],
        'castigo.aplicado' => [TipoPoliza::Diario, 'Castigo de cartera', [
            'capital' => ['1.4.01', '1.3.01'],
            'interes' => ['1.4.01', '1.3.02'],
            'moratorio' => ['1.4.01', '1.3.03'],
            'iva_interes' => ['2.2.02', '1.3.04'],
            'capital_no_reservado' => ['5.2.01', '1.3.01'],
            'registro_orden' => ['7.1.02', '7.2.02'],
        ]],
        'caja.diferencia' => [TipoPoliza::Diario, 'Diferencia en arqueo/corte de caja', [
            'faltante' => ['1.5.01', '1.1.01', 'colaborador', 'caja'],
            'sobrante' => ['1.1.01', '2.3.02', 'caja', null],
        ]],
        // Tesorería: traslados de efectivo (fondeos tesorería→sucursal/caja y remesas caja→banco).
        // La cuenta 1.1.03 (efectivo en tránsito) se salda por fondeo/remesa como auxiliar.
        'tesoreria.fondeo_enviado' => [TipoPoliza::Egreso, 'Fondeo enviado (efectivo en tránsito)', [
            'importe' => ['1.1.03', '@banco_origen', 'principal', 'banco_origen'],
        ]],
        'tesoreria.fondeo_recibido' => [TipoPoliza::Diario, 'Fondeo recibido en destino', [
            'importe' => ['@destino', '1.1.03', 'destino', 'principal'],
        ]],
        'tesoreria.remesa_enviada' => [TipoPoliza::Diario, 'Remesa enviada (efectivo en tránsito)', [
            'importe' => ['1.1.03', '1.1.01', 'principal', 'origen'],
        ]],
        'tesoreria.remesa_confirmada' => [TipoPoliza::Ingreso, 'Remesa depositada en banco', [
            'importe' => ['@banco_destino', '1.1.03', 'banco_destino', 'principal'],
        ]],
        'condonacion.aplicada' => [TipoPoliza::Diario, 'Condonación / bonificación', [
            'capital' => ['5.2.01', '1.2.01'],
            'interes' => ['5.2.02', '1.2.02'],
            'moratorio' => ['5.2.02', '1.2.03'],
            'iva_interes' => ['2.2.02', '1.2.04'],
            'comision' => ['5.2.02', '1.2.05'],
            'cargo' => ['5.2.02', '1.2.05'],
        ]],
        'comision.cobrada' => [TipoPoliza::Ingreso, 'Cobro de comisión', [
            'comision' => [self::MP, '4.2.01'],
            'iva_comision' => [self::MP, '2.2.01'],
        ]],
        'seguro.cobrado' => [TipoPoliza::Ingreso, 'Cobro de seguro', [
            'seguro' => [self::MP, '2.3.01'],
        ]],
        'cargo.cobrado' => [TipoPoliza::Ingreso, 'Cobro de cargo', [
            'cargo' => [self::MP, '4.2.02'],
            'iva_cargo' => [self::MP, '2.2.01'],
        ]],
        'cargo.devengado' => [TipoPoliza::Diario, 'Cargo/comisión exigible al cliente', [
            'comision' => ['1.2.05', '4.2.01'],
            'cargo' => ['1.2.05', '4.2.02'],
        ]],
        'cartera.traspasada_vencida' => [TipoPoliza::Diario, 'Traspaso a cartera vencida', [
            'capital' => ['1.3.01', '1.2.01'],
            'interes' => ['1.3.02', '1.2.02'],
            'moratorio' => ['1.3.03', '1.2.03'],
            'iva_interes' => ['1.3.04', '1.2.04'],
        ]],
        'cartera.traspasada_vigente' => [TipoPoliza::Diario, 'Traspaso a cartera vigente', [
            'capital' => ['1.2.01', '1.3.01'],
            'interes' => ['1.2.02', '1.3.02'],
            'moratorio' => ['1.2.03', '1.3.03'],
            'iva_interes' => ['1.2.04', '1.3.04'],
        ]],
        'estimacion.constituida' => [TipoPoliza::Diario, 'Constitución de estimación preventiva', [
            'estimacion' => ['5.1.01', '1.4.01'],
        ]],
        'estimacion.cancelada' => [TipoPoliza::Diario, 'Cancelación de excedente de estimación preventiva', [
            'estimacion' => ['1.4.01', '5.1.01'],
        ]],
        'comision_apertura.devengada' => [TipoPoliza::Diario, 'Devengo de comisión por apertura', [
            'comision' => ['2.4.01', '4.1.03'],
        ]],
        'recuperacion.cobrada' => [TipoPoliza::Ingreso, 'Recuperación de cartera castigada', [
            'recuperacion' => [self::MP, '4.3.01'],
        ]],
    ];

    public function __construct(
        private readonly ServicioCatalogo $catalogo,
        private readonly Auditoria $auditoria,
    ) {}

    public function ejecutar(string $vigenteDesde = '2000-01-01'): CatalogoContable
    {
        return DB::transaction(function () use ($vigenteDesde) {
            $existente = CatalogoContable::query()->where('vigente', true)->lockForUpdate()->first();
            if ($existente !== null) {
                return $existente;
            }

            $version = (int) CatalogoContable::query()->max('version') + 1;
            $catalogo = CatalogoContable::query()->create([
                'nombre' => 'Catálogo base para entidad de crédito (PLANTILLA)',
                'version' => $version,
                'vigente' => true,
                'es_plantilla' => true,
                'descripcion' => 'Plantilla instalada por CoreLana. Requiere validación del contador de la empresa antes de operar.',
            ]);

            /** @var array<string, CuentaContable> $cuentas */
            $cuentas = [];
            foreach (self::CUENTAS as $definicion) {
                $codigo = $definicion[0];
                $posicion = strrpos($codigo, '.');
                $padre = $posicion === false ? null : substr($codigo, 0, $posicion);

                $cuentas[$codigo] = $this->catalogo->crearCuenta([
                    'codigo' => $codigo,
                    'nombre' => $definicion[1],
                    'padre' => $padre,
                    'tipo' => $definicion[4] ?? null,
                    'naturaleza' => $definicion[5] ?? null,
                    'acepta_movimientos' => $definicion[2],
                    'requiere_auxiliar' => $definicion[3] ?? false,
                ], $catalogo, auditar: false);
            }

            foreach (self::REGLAS as $evento => [$tipoPoliza, $descripcion, $lineas]) {
                $regla = ReglaContabilizacion::query()->create([
                    'evento' => $evento,
                    'tipo_poliza' => $tipoPoliza,
                    'descripcion' => $descripcion,
                    'vigente_desde' => $vigenteDesde,
                    'activa' => true,
                    'es_plantilla' => true,
                ]);

                $orden = 0;
                foreach ($lineas as $concepto => $linea) {
                    [$cargo, $abono] = $linea;
                    LineaReglaContabilizacion::query()->create([
                        'regla_id' => $regla->id,
                        'concepto' => $concepto,
                        'cuenta_cargo_id' => str_starts_with($cargo, '@') ? null : $cuentas[$cargo]->id,
                        'variable_cargo' => str_starts_with($cargo, '@') ? substr($cargo, 1) : null,
                        'tercero_cargo' => $linea[2] ?? null,
                        'cuenta_abono_id' => str_starts_with($abono, '@') ? null : $cuentas[$abono]->id,
                        'variable_abono' => str_starts_with($abono, '@') ? substr($abono, 1) : null,
                        'tercero_abono' => $linea[3] ?? null,
                        'orden' => $orden++,
                    ]);
                }
            }

            $this->auditoria->registrar('contabilidad.catalogo.instalar', $catalogo, null, [
                'version' => $version,
                'cuentas' => count($cuentas),
                'reglas' => count(self::REGLAS),
                'plantilla' => true,
            ]);

            return $catalogo;
        });
    }
}
