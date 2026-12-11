<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Servicios;

/**
 * Definiciones base de KPI (versión 1), tomadas de las reglas oficiales validadas en el sistema
 * Reportes (docs/analisis-lendus-reportes.md sección D) y convertidas en configuración declarativa.
 */
final class DefinicionesKpiBase
{
    /**
     * @return list<array{clave: string, nombre: string, descripcion: string, formula: string, parametros: array<string, mixed>}>
     */
    public static function definiciones(): array
    {
        return [
            [
                'clave' => 'recuperacion', 'nombre' => 'Recuperación',
                'descripcion' => 'Lo cobrado en el periodo (D.2). CONDONACION nunca cuenta.',
                'formula' => 'Σ Total de aplicaciones con clase ∈ clases_recuperacion y no seguro + Σ round(Total × porcentaje_ingreso_tercero, 2) de seguros de terceros con participación; los demás seguros se excluyen.',
                'parametros' => [
                    'clases_recuperacion' => ['PAGO', 'DESCUENTO'],
                    'seguros_terceros' => ['porcentaje_ingreso_por_producto' => ['CRECE' => '0.30'], 'excluir_sin_participacion' => true],
                    'componentes' => ['capital', 'interes', 'impuesto', 'cargos_vencimiento', 'cargos_calendario', 'excedente', 'comision_apertura', 'cargos_inicio'],
                ],
            ],
            [
                'clave' => 'ingreso_base', 'nombre' => 'Ingreso base EBITDA',
                'descripcion' => 'Ingreso real sin capital (R3).',
                'formula' => 'interés + IVA + moratorios (cargos vencimiento) + comisión por apertura + cargos adicionales (cargos calendario) + excedente + porcentaje reconocido de seguros de terceros. Nunca incluye capital.',
                'parametros' => ['incluye_capital' => false, 'componentes' => ['interes', 'impuesto', 'cargos_vencimiento', 'comision_apertura', 'cargos_calendario', 'excedente', 'seguro_tercero_reconocido']],
            ],
            [
                'clave' => 'colocacion', 'nombre' => 'Colocación',
                'descripcion' => 'Lo prestado en el periodo (R1/D.6).',
                'formula' => 'Σ Monto desembolsado con origen ∈ origenes. El seguro no se resta (informativo). Para REFINANCIAMIENTO el efectivo neto ($ Desembolsado) se conserva para auditoría.',
                'parametros' => ['origenes' => ['DESEMBOLSO', 'REFINANCIAMIENTO'], 'columna_monto' => 'monto_desembolsado'],
            ],
            [
                'clave' => 'cartera', 'nombre' => 'Valor de cartera',
                'descripcion' => 'Cartera = saldo de capital insoluto; Saldo total = saldo actual (B.3).',
                'formula' => 'Σ saldo_capital del snapshot del corte (cartera) y Σ saldo_actual (saldo total), excluyendo productos de seguro y filas con saldo ≤ 0 sin mora ni capital activo.',
                'parametros' => ['columna_cartera' => 'saldo_capital', 'columna_saldo_total' => 'saldo_actual'],
            ],
            [
                'clave' => 'cartera_vencida', 'nombre' => 'Cartera vencida',
                'descripcion' => 'Definición única (resuelve la inconsistencia de Reportes sobre cargos calendario).',
                'formula' => 'Contratos con dias_vencido > 0; monto = capital atrasado + interés atrasado + IVA atrasado + saldo moratorio + IVA moratorio (+ cargos calendario atrasados e IVA si incluir_cargos_calendario).',
                'parametros' => ['columna_dias' => 'dias_vencido', 'incluir_cargos_calendario' => false],
            ],
            [
                'clave' => 'mora', 'nombre' => 'Mora %',
                'descripcion' => 'Cartera vencida ÷ cartera total.',
                'formula' => 'Σ cartera_vencida ÷ Σ saldo_capital de las filas con incluir_en_mora (bandera de sucursal); nulo si la cartera es 0.',
                'parametros' => ['respetar_bandera_sucursal' => true],
            ],
            [
                'clave' => 'buckets', 'nombre' => 'Buckets de antigüedad',
                'descripcion' => 'Rangos de días vencido.',
                'formula' => 'vigente (0), 1-30, 31-60, 61-90, 91-120, >120 según dias_vencido.',
                'parametros' => ['limites' => [30, 60, 90, 120]],
            ],
            [
                'clave' => 'efectividad', 'nombre' => 'Efectividad de cobranza',
                'descripcion' => 'Cobrado ÷ exigible sano (D.4, V12 sin inferencias).',
                'formula' => 'Sano por cobrar = Σ saldo exigible de cuotas con vencimiento en el periodo al inicio del periodo; cobranza reconocida = capital + interés + IVA de PAGO (y DESCUENTO de refinanciamiento sobre cuota del día o atrasada); bucket S/A/V por max(fecha transacción, fecha cuota). % = cobrado ÷ sano, sin tope; mensual suma importes.',
                'parametros' => ['clases' => ['PAGO'], 'descuento_refinanciamiento' => true, 'umbral_sin_base' => '0.005'],
            ],
        ];
    }
}
