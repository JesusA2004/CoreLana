<?php

declare(strict_types=1);

namespace App\Dominios\Migracion\Servicios;

use App\Dominios\Migracion\Enums\TipoFuente;
use Illuminate\Support\Str;

/**
 * Plantillas canónicas de cada fuente (docs/migracion.md §3). Los encabezados se comparan
 * NORMALIZADOS (ASCII, minúsculas, todo carácter no alfanumérico → «_»), igual que el sistema
 * Reportes, así que sirven tal cual los encabezados de las exportaciones de Lendus
 * («Saldo interés», «Días Vencido», «$ Desembolsado»...). Cada campo acepta alias.
 *
 * Columna: campo => [encabezados aceptados (normalizados), obligatoria, pii].
 * Los campos PII solo se guardan en la fila cifrada; nunca en `normalizado`.
 */
final class Plantillas
{
    /**
     * Categoría de concepto de CoreLana ⇐ sufijo de columna (Analítico «Saldo …» y calendario).
     *
     * @var array<string, string>
     */
    public const CONCEPTOS = [
        'capital' => 'capital',
        'interes_ordinario' => 'interes',
        'iva_interes_ordinario' => 'impuesto',
        'cargo_inicial' => 'cargos_primer_pago',
        'iva_cargo_inicial' => 'impuesto_cargos_primer_pago',
        'cargo_calendario' => 'cargos_calendario',
        'iva_cargo_calendario' => 'impuesto_cargos_calendario',
        'interes_moratorio' => 'interes_moratorio',
        'iva_interes_moratorio' => 'impuesto_interes_moratorio',
        'cargo_vencimiento' => 'otros_cargos_vencimiento',
        'iva_cargo_vencimiento' => 'impuesto_otros_cargos_vencimiento',
        'cargo_evento' => 'cargos_evento',
        'iva_cargo_evento' => 'impuesto_cargos_evento',
        'seguro' => 'seguro',
        'iva_seguro' => 'impuesto_seguro',
    ];

    /**
     * Archivos de cada fuente: rol => tipo de registro.
     *
     * @return array<string, string>
     */
    public static function archivos(TipoFuente $tipo): array
    {
        return match ($tipo) {
            TipoFuente::Cartera => ['saldos' => 'credito', 'calendario' => 'cuota'],
            TipoFuente::Empleados => ['empleados' => 'empleado'],
            TipoFuente::Colocacion => ['colocacion' => 'colocacion'],
            TipoFuente::Cobranza => ['cobranza' => 'cobranza'],
        };
    }

    /**
     * @return array<string, array{0: list<string>, 1: bool, 2: bool}>
     */
    public static function columnas(string $tipoRegistro): array
    {
        return match ($tipoRegistro) {
            'empleado' => [
                'codigo' => [['codigo', 'clave', 'codigo_empleado'], true, false],
                'nombre' => [['nombre', 'nombre_completo'], false, true],
                'nombres' => [['nombres', 'nombre_s'], false, true],
                'apellido_paterno' => [['apellido_paterno', 'primer_apellido'], false, true],
                'apellido_materno' => [['apellido_materno', 'segundo_apellido'], false, true],
                'curp' => [['curp'], false, true],
                'rfc' => [['rfc'], false, true],
                'telefono' => [['telefono'], false, true],
                'correo' => [['correo', 'email', 'correo_electronico'], false, true],
                'puesto' => [['puesto'], false, false],
                'area' => [['area'], false, false],
                'oficina' => [['oficina', 'sucursal'], false, false],
                'promotor' => [['promotor'], false, false],
                'distribuidor' => [['distribuidor'], false, false],
                'estatus' => [['estatus', 'estado'], true, false],
                'fecha_inicio' => [['fecha_inicio', 'fecha_alta'], true, false],
                'fecha_baja' => [['fecha_baja'], false, false],
            ],
            'credito' => [
                'contrato' => [['contrato', 'numero_contrato'], true, false],
                'cliente' => [['cliente', 'numero_cliente'], true, false],
                'nombres' => [['nombre_s', 'nombres'], true, true],
                'apellido_paterno' => [['apellido_paterno'], true, true],
                'apellido_materno' => [['apellido_materno'], false, true],
                'curp' => [['curp'], false, true],
                'rfc' => [['rfc'], false, true],
                'fecha_nacimiento' => [['fecha_de_nacimiento', 'fecha_nacimiento'], false, true],
                'sexo' => [['sexo'], false, true],
                'oficina' => [['oficina', 'sucursal'], true, false],
                'promotor' => [['promotor'], true, false],
                'gestor' => [['gestor_de_cobranza', 'gestor'], true, false],
                'producto' => [['producto_de_credito', 'producto'], true, false],
                'periodicidad' => [['periodicidad', 'frecuencia'], true, false],
                'estatus' => [['estatus'], true, false],
                'substatus' => [['substatus', 'subestatus'], false, false],
                'tasa_anual' => [['tasa_anual'], true, false],
                'tasa_moratoria' => [['tasa_moratoria'], false, false],
                'fecha_desembolso' => [['fecha_desembolso'], true, false],
                'fecha_primer_pago' => [['fecha_primer_pago'], false, false],
                'fecha_vencimiento' => [['fecha_vencimiento'], false, false],
                'pagos' => [['pagos', 'no_pagos', 'numero_de_pagos'], true, false],
                'capital' => [['capital', 'monto_desembolsado'], true, false],
                'cuota' => [['cuota'], false, false],
                'cuota_cargos_calendario' => [['cuota_cargos_calendario'], false, false],
                'ciclo' => [['ciclo_acreditado', 'ciclo'], false, false],
                'tipo_cliente' => [['tipo_cliente'], false, false],
                'comentario' => [['comentario'], false, false],
                'saldo_actual' => [['saldo_actual'], true, false],
                'dias_atraso' => [['dias_atraso'], false, false],
                'dias_vencido' => [['dias_vencido'], false, false],
                'total_pagado' => [['total_pagado'], false, false],
                'total_condonado' => [['total_condonado'], false, false],
            ] + self::columnasSaldo(),
            'cuota' => [
                'contrato' => [['contrato', 'numero_contrato'], true, false],
                'numero_cuota' => [['numero_cuota', 'cuota', 'numero'], true, false],
                'fecha_inicio' => [['fecha_inicio'], false, false],
                'fecha_vencimiento' => [['fecha_vencimiento', 'fecha_cuota'], true, false],
            ] + self::columnasCalendario(),
            'colocacion' => [
                'contrato' => [['contrato', 'numero_contrato'], true, false],
                'cliente' => [['cliente'], false, false],
                'producto' => [['producto_de_credito', 'producto'], false, false],
                'oficina' => [['oficina'], false, false],
                'promotor' => [['promotor'], false, false],
                'origen_credito' => [['origen_credito'], false, false],
                'fecha_desembolso' => [['fecha_desembolso'], true, false],
                'fecha_primer_pago' => [['fecha_primer_pago'], false, false],
                'fecha_vencimiento' => [['fecha_vencimiento'], false, false],
                'no_pagos' => [['no_pagos', 'pagos'], false, false],
                'periodicidad' => [['periodicidad'], false, false],
                'tasa_anual' => [['tasa_anual'], false, false],
                'monto_desembolsado' => [['monto_desembolsado'], true, false],
                'desembolsado' => [['desembolsado', 'monto_entregado'], false, false],
                'interes' => [['interes'], false, false],
                'impuesto' => [['impuesto'], false, false],
                'adeudo_total' => [['adeudo_total'], false, false],
                'garantia' => [['garantia'], false, false],
                'seguro' => [['seguro'], false, false],
                'apertura' => [['apertura'], false, false],
                'descuento_refinanciamiento' => [['descuentos_por_refinanciamiento'], false, false],
                'descuento_subproductos' => [['descuentos_por_subproductos'], false, false],
                'descuento_personalizado' => [['descuentos_personalizados'], false, false],
                'metodo_desembolso' => [['metodo_de_desembolso'], false, false],
            ],
            'cobranza' => [
                'contrato' => [['contrato', 'numero_contrato'], true, false],
                'oficina' => [['oficina'], false, false],
                'promotor' => [['promotor'], false, false],
                'fecha_transaccion' => [['fecha_transaccion'], true, false],
                'fecha_cuota' => [['fecha_cuota'], false, false],
                'numero_cuota' => [['numero_cuota'], false, false],
                'operacion' => [['operacion'], false, false],
                'concepto' => [['concepto'], false, false],
                'transaccion' => [['transaccion'], true, false],
                'capital' => [['capital'], false, false],
                'interes' => [['interes'], false, false],
                'impuesto' => [['impuesto'], false, false],
                'cargos_inicio' => [['cargos_de_inicio'], false, false],
                'cargos_calendario' => [['cargos_calendario'], false, false],
                'cargos_vencimiento' => [['cargos_vencimiento'], false, false],
                'cargos_evento' => [['cargos_por_evento'], false, false],
                'pago_adelantado' => [['pago_adelantado'], false, false],
                'excedente' => [['excedente'], false, false],
                'total' => [['total'], true, false],
                'dias_atraso' => [['dias_de_atraso'], false, false],
                'dias_vencidos_pago' => [['dias_vencidos_pago'], false, false],
                'estatus_pago' => [['estatus_pago'], false, false],
            ],
            default => [],
        };
    }

    /** Montos por componente de una fila de cobranza (Σ = total). @var list<string> */
    public const COMPONENTES_COBRANZA = ['capital', 'interes', 'impuesto', 'cargos_inicio', 'cargos_calendario', 'cargos_vencimiento', 'cargos_evento', 'pago_adelantado', 'excedente'];

    /** @return array<string, array{0: list<string>, 1: bool, 2: bool}> */
    private static function columnasSaldo(): array
    {
        $r = [];
        foreach (self::CONCEPTOS as $categoria => $sufijo) {
            $r['saldo_'.$categoria] = [['saldo_'.$sufijo], $categoria === 'capital', false];
        }

        return $r;
    }

    /** @return array<string, array{0: list<string>, 1: bool, 2: bool}> */
    private static function columnasCalendario(): array
    {
        $r = [];
        foreach (self::CONCEPTOS as $categoria => $sufijo) {
            $r['c_'.$categoria] = [[$sufijo], $categoria === 'capital', false];
        }

        return $r;
    }

    /** Encabezado normalizado (ASCII, minúsculas, no alfanumérico → «_», sin «_» repetidos ni en extremos). */
    public static function normalizarEncabezado(string $valor): string
    {
        $valor = preg_replace('/^\x{FEFF}/u', '', $valor) ?? $valor;
        $ascii = strtolower(Str::ascii(trim($valor)));
        $ascii = preg_replace('/[^a-z0-9]+/', '_', $ascii) ?? $ascii;

        return trim($ascii, '_');
    }

    /**
     * Encabezados canónicos para descargar la plantilla (primer alias de cada columna).
     *
     * @return list<array{columna: string, campo: string, obligatoria: bool}>
     */
    public static function describir(string $tipoRegistro): array
    {
        $r = [];
        foreach (self::columnas($tipoRegistro) as $campo => [$alias, $obligatoria]) {
            $r[] = ['columna' => $alias[0], 'campo' => $campo, 'obligatoria' => $obligatoria];
        }

        return $r;
    }
}
