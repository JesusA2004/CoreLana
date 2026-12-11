<?php

declare(strict_types=1);

namespace App\Dominios\Reportes\Lendus;

use App\Dominios\Gastos\Servicios\ConsultasGastos;
use App\Dominios\Reportes\Datos\Columna;
use App\Dominios\Reportes\Enums\TipoColumna as T;

/**
 * Layouts de la «Exportación compatible Lendus» (docs/analisis-lendus-reportes.md B.1–B.5 y C.2).
 * Encabezados con texto IDÉNTICO al de Lendus (erratas, mayúsculas, acentos y duplicados incluidos) y
 * en el mismo orden. Las columnas extra de CoreLana van solo a la derecha.
 *
 * Saldos: la clave de cada columna es el nombre de columna de snapshots_cartera (la migración
 * 2026_01_17_000200 crea esas columnas a partir de este layout). Colocación, Ingresos, Gastos y
 * Employees usan el encabezado como clave (los proveedores entregan filas con llaves = encabezados).
 */
final class LayoutsLendus
{
    public const HOJA_COLOCACION = 'Colocación';

    public const HOJA_INGRESOS = 'Ingresos Cobranza';

    public const HOJA_SALDOS = 'Saldos';

    public const HOJA_GASTOS = 'Gastos';

    public const HOJA_EMPLEADOS = 'Employees';

    /** @var array<string, list<Columna>> */
    private static array $cache = [];

    /**
     * Colocación (73 columnas, B.1).
     *
     * @return list<Columna>
     */
    public static function colocacion(): array
    {
        return self::$cache['colocacion'] ??= self::porEncabezado([
            ['Cliente', T::Codigo], ['Nombre del cliente', T::Texto], ['Acreditado', T::Codigo], ['Nombre acreditado', T::Texto],
            ['Fecha de nacimiento', T::Texto], ['Teléfono', T::Texto], ['Actitividad económica', T::Texto],
            ['Actitividad económica personalizada', T::Texto], ['Ocupación', T::Texto], ['Vigencia INE', T::Texto],
            ['Ciclo acreditado', T::Texto], ['Municipio', T::Texto], ['Estado', T::Texto], ['Avales', T::Texto],
            ['H', T::Entero], ['M', T::Entero], ['Oficina', T::Texto], ['Zona', T::Texto], ['Coordinador', T::Codigo],
            ['Nombre coordinador', T::Texto], ['Promotor', T::Codigo], ['Nombre promotor', T::Texto], ['Distribuidor', T::Codigo],
            ['Tipo cliente', T::Texto], ['Tipo crédito', T::Texto], ['Producto de crédito', T::Codigo], ['Financiamiento', T::Texto],
            ['Linea de crédito', T::Texto], ['Código empleador', T::Codigo], ['Empleador', T::Texto], ['RECA', T::Texto],
            ['Origen crédito', T::Codigo], ['Concepto banco', T::Texto], ['Cuenta banco', T::Texto], ['Contrato', T::Codigo],
            ['Estatus', T::Codigo], ['Substatus', T::Codigo], ['Ciclo', T::Entero], ['Hora reunión', T::Texto], ['Día reunión', T::Texto],
            ['Tasa anual', T::Decimal], ['Fecha creación', T::FechaHoraTexto], ['Fecha desembolso', T::Fecha],
            ['Fecha primer pago', T::Fecha], ['Fecha vencimiento', T::Fecha], ['No. Pagos', T::Entero], ['Periodicidad', T::Codigo],
            ['Renovados', T::Entero], ['Nuevos', T::Entero], ['Cuota', T::Monto], ['Cuota cargos calendario', T::Monto],
            ['Cuota total', T::Monto], ['Pago por cada mil', T::Decimal], ['Monto desembolsado', T::Monto], ['$ Desembolsado', T::Monto],
            ['Interés', T::Monto], ['Impuesto', T::Monto], ['Adeudo Total', T::Monto], ['Garantia', T::Monto], ['Seguro', T::Monto],
            ['Apertura', T::Monto], ['Descuentos por refinanciamiento', T::Monto], ['Descuentos por subproductos', T::Monto],
            ['Descuentos personalizados', T::Monto], ['Autorizado por', T::Texto], ['Comentario', T::Texto],
            ['Etiquetas de contrato', T::Texto], ['Código medio de divulgación', T::Codigo], ['Medio de divulgación', T::Texto],
            ['Adquisición de bienes', T::SiNo], ['Método de desembolso', T::Texto], ['Dispersado', T::SiNo], ['Fecha dispersión', T::Fecha],
            // Extras CoreLana (a la derecha).
            ['UUID crédito', T::Codigo], ['Fecha valor', T::Fecha], ['Registrado en', T::Texto], ['Corte', T::Codigo], ['Extemporáneo', T::SiNo],
        ]);
    }

    /** Número de columnas Lendus (sin extras) de cada layout. */
    public const COLUMNAS_LENDUS = ['colocacion' => 73, 'ingresos' => 35, 'saldos' => 156, 'gastos' => 13, 'empleados' => 9];

    /**
     * Ingresos Cobranza (35 columnas, B.2) + extras (ID movimiento, ID cuota…).
     *
     * @return list<Columna>
     */
    public static function ingresos(): array
    {
        return self::$cache['ingresos'] ??= self::porEncabezado([
            ['Oficina', T::Texto], ['Zona', T::Texto], ['Promotor', T::Texto], ['Cliente', T::Codigo], ['Nombre del cliente', T::Texto],
            ['Acreditado', T::Codigo], ['Nombre Acreditado', T::Texto], ['Contrato', T::Codigo], ['Producto de crédito', T::Codigo],
            ['Número de pagos', T::Entero], ['Periodicidad', T::Codigo], ['Fecha desembolso', T::Fecha], ['Fecha vencimiento', T::Fecha],
            ['Monto desembolsado', T::Monto], ['Cuenta / Caja', T::Codigo], ['Operación', T::Texto], ['Concepto', T::Texto],
            ['Transacción', T::Codigo], ['Fecha transacción', T::Fecha], ['Fecha cuota', T::Fecha], ['Número cuota', T::Entero],
            ['Capital', T::Monto], ['Interés', T::Monto], ['Impuesto', T::Monto], ['Cargos de inicio', T::Monto],
            ['Cargos calendario', T::Monto], ['Cargos vencimiento', T::Monto], ['Cargos por evento', T::Monto],
            ['Pago adelantado', T::Monto], ['Excedente', T::Monto], ['Total', T::Monto], ['Días de atraso', T::Entero],
            ['Usuario', T::Texto], ['Dias vencidos pago', T::Entero], ['Estatus pago', T::Codigo],
            ['ID movimiento', T::Codigo], ['ID cuota', T::Codigo], ['UUID crédito', T::Codigo], ['Fecha valor', T::Fecha],
            ['Registrado en', T::Texto], ['Corte', T::Codigo], ['Extemporáneo', T::SiNo],
        ]);
    }

    /**
     * Gastos (13 columnas, B.4) + extras de ConsultasGastos.
     *
     * @return list<Columna>
     */
    public static function gastos(): array
    {
        if (isset(self::$cache['gastos'])) {
            return self::$cache['gastos'];
        }
        $tipos = [
            'Fecha Creación' => T::Fecha, 'Fecha de autorización' => T::Fecha, 'Fecha pago' => T::Fecha,
            'Monto Gasto' => T::Monto, 'Monto pagado empleado' => T::Monto, 'Monto pagado empresa' => T::Monto,
            'Monto aplicado en caja' => T::Monto, 'Subtotal' => T::Monto, 'IVA' => T::Monto,
            'Estatus' => T::Codigo, 'Folio' => T::Codigo, 'UUID gasto' => T::Codigo,
        ];
        $definicion = [];
        foreach (array_merge(ConsultasGastos::ENCABEZADOS_LENDUS, ConsultasGastos::ENCABEZADOS_EXTRA) as $encabezado) {
            $definicion[] = [$encabezado, $tipos[$encabezado] ?? T::Texto];
        }

        return self::$cache['gastos'] = self::porEncabezado($definicion);
    }

    /**
     * Employees (9 columnas, B.5).
     *
     * @return list<Columna>
     */
    public static function empleados(): array
    {
        return self::$cache['empleados'] ??= self::porEncabezado([
            ['CODIGO', T::Codigo], ['NOMBRE', T::Texto], ['TELÉFONO', T::Texto], ['PUESTO', T::Texto], ['ÁREA', T::Texto],
            ['PROMOTOR', T::SiNo], ['DISTRIBUIDOR', T::SiNo], ['ESTATUS', T::Codigo], ['FECHA INICIO', T::Fecha],
        ]);
    }

    /**
     * Analítico de saldos (156 columnas, B.3). Clave = columna de snapshots_cartera; la columna 156
     * («Fecha dispersión» duplicada, valores SI/NO) se deriva de `dispersado` al exportar.
     *
     * @return list<Columna>
     */
    public static function saldos(): array
    {
        if (isset(self::$cache['saldos'])) {
            return self::$cache['saldos'];
        }

        $c = [
            ['cliente', 'Cliente', T::Codigo], ['nombre_cliente', 'Nombre del cliente', T::Texto], ['acreditado', 'Acreditado', T::Texto],
            ['apellido_paterno', 'Apellido paterno', T::Texto], ['apellido_materno', 'Apellido materno', T::Texto],
            ['nombres', 'Nombre(s)', T::Texto], ['nombre_completo', 'Nombre completo', T::Texto], ['ciclo_acreditado', 'Ciclo acreditado', T::Texto],
            ['actividad', 'Actividad', T::Texto], ['concepto_actividad', 'Concepto actividad', T::Texto], ['direccion', 'Dirección', T::Texto],
            ['municipio', 'Municipio', T::Texto], ['estado_domicilio', 'Estado', T::Texto], ['latitud', 'Latitud', T::Texto],
            ['longitud', 'Longitud', T::Texto], ['direccion_negocio', 'Direccion del negocio', T::Texto], ['telefono', 'Teléfono', T::Texto],
            ['nombre_aval', 'Nombre aval', T::Texto], ['direccion_aval', 'Dirección aval', T::Texto], ['telefono_aval', 'Teléfono aval', T::Texto],
            ['integrantes_h', 'H', T::Entero], ['integrantes_m', 'M', T::Entero], ['oficina', 'Oficina', T::Texto], ['zona', 'Zona', T::Texto],
            ['coordinador', 'Coordinador', T::Codigo], ['nombre_coordinador', 'Nombre coordinador', T::Texto], ['promotor', 'Promotor', T::Codigo],
            ['nombre_promotor', 'Nombre promotor', T::Texto], ['rfc_promotor', 'RFC Promotor', T::Texto],
            ['gestor_cobranza', 'Gestor de cobranza', T::Codigo], ['nombre_gestor_cobranza', 'Nombre gestor de cobranza', T::Texto],
            ['comisionista', 'Comisionista', T::Codigo], ['tipo_cliente', 'Tipo cliente', T::Texto], ['tipo_credito', 'Tipo de crédito', T::Texto],
            ['producto_credito', 'Producto de crédito', T::Texto], ['financiamiento', 'Financiamiento', T::Texto],
            ['destino_credito', 'Destino de crédito', T::Texto], ['codigo_empleador', 'Código Empleador', T::Codigo], ['empleador', 'Empleador', T::Texto],
            ['numero_empleado', 'Número de empleado', T::Texto], ['reca', 'RECA', T::Texto], ['origen_credito', 'Origen crédito', T::Codigo],
            ['ciclo', 'Ciclo', T::Entero], ['contrato', 'Contrato', T::Codigo], ['estatus', 'Estatus', T::Codigo], ['substatus', 'Substatus', T::Codigo],
            ['tasa_anual', 'Tasa anual', T::Decimal], ['tasa_mensual', 'Tasa mensual', T::Decimal], ['fecha_desembolso', 'Fecha desembolso', T::Fecha],
            ['fecha_primer_pago', 'Fecha primer pago', T::Fecha], ['fecha_vencimiento', 'Fecha vencimiento', T::Fecha], ['cuota', 'Cuota', T::Monto],
            ['cuota_cargos_calendario', 'Cuota cargos calendario', T::Monto], ['cuota_total', 'Cuota total', T::Monto],
        ];

        // 55-67: totales del plan por concepto.
        $conceptos = [
            'capital' => 'Capital', 'interes' => 'Interés', 'impuesto' => 'Impuesto', 'cargos_primer_pago' => 'Cargos primer pago',
            'impuesto_cargos_primer_pago' => 'Impuesto cargos primer pago', 'cargos_calendario' => 'Cargos calendario',
            'impuesto_cargos_calendario' => 'Impuesto cargos calendario', 'interes_moratorio' => 'Interés moratorio',
            'impuesto_interes_moratorio' => 'Impuesto interés moratorio',
        ];
        $conceptosSinAjuste = [
            'otros_cargos_vencimiento' => 'Otros cargos vencimiento', 'impuesto_otros_cargos_vencimiento' => 'Impuesto otros cargos vencimiento',
            'cargos_evento' => 'Cargos evento', 'impuesto_cargos_evento' => 'Impuesto cargos evento',
        ];
        foreach ($conceptos + $conceptosSinAjuste as $clave => $nombre) {
            $c[] = [$clave, $nombre, T::Monto];
        }

        array_push($c,
            ['total_a_pagar', 'Total a pagar', T::Monto], ['total_pagado', 'Total pagado', T::Monto], ['total_condonado', 'Total condonado', T::Monto],
            ['total_ajustado', 'Total ajustado', T::Monto], ['saldo_actual', 'Saldo actual', T::Monto], ['tasa_moratoria', 'Tasa Moratoria', T::Decimal],
            ['plazo_meses', 'Plazo meses', T::Decimal], ['periodicidad', 'Periodicidad', T::Codigo], ['pagos', 'Pagos', T::Entero],
            ['pagos_realizados', 'Pagos realizados', T::Entero],
        );

        // 78-113: pagado / condonado / ajustado / saldo por concepto; 114-125 sin «ajustado» (como Lendus).
        foreach ($conceptos as $clave => $nombre) {
            $c[] = [$clave.'_pagado', $nombre.' pagado', T::Monto];
            $c[] = [$clave.'_condonado', $nombre.' condonado', T::Monto];
            $c[] = [$clave.'_ajustado', $nombre.' ajustado', T::Monto];
            $c[] = ['saldo_'.$clave, 'Saldo '.mb_strtolower(mb_substr($nombre, 0, 1)).mb_substr($nombre, 1), T::Monto];
        }
        foreach ($conceptosSinAjuste as $clave => $nombre) {
            $c[] = [$clave.'_pagado', $nombre.' pagado', T::Monto];
            $c[] = [$clave.'_condonado', $nombre.' condonado', T::Monto];
            $c[] = ['saldo_'.$clave, 'Saldo '.mb_strtolower(mb_substr($nombre, 0, 1)).mb_substr($nombre, 1), T::Monto];
        }

        array_push($c,
            ['excedente_pagado', 'Excedente pagado', T::Monto], ['pagos_pendientes', 'Pagos pendientes', T::Entero],
            ['capital_pendiente', 'Capital pendiente', T::Monto], ['interes_pendiente', 'Interés pendiente', T::Monto],
            ['impuesto_pendiente', 'Impuesto pendiente', T::Monto], ['cargos_calendario_pendiente', 'Cargos calendario pendiente', T::Monto],
            ['impuesto_cargos_calendario_pendiente', 'Impuesto cargos calendario pendiente', T::Monto], ['total_pendiente', 'Total pendiente', T::Monto],
            ['pagos_atrasados', 'Pagos atrasados', T::Entero], ['capital_atrasado', 'Capital atrasado', T::Monto],
            ['interes_atrasado', 'Interés atrasado', T::Monto], ['impuesto_atrasado', 'Impuesto atrasado', T::Monto],
            ['cargos_calendario_atrasado', 'Cargos calendario atrasado', T::Monto],
            ['impuesto_cargos_calendario_atrasado', 'Impuesto cargos calendario atrasado', T::Monto], ['total_atrasado', 'Total atrasado', T::Monto],
            ['fecha_primer_pago_realizado', 'Fecha primer pago realizado', T::Fecha], ['fecha_ultima_transaccion', 'Fecha última transacción', T::Fecha],
            ['fecha_ultimo_pago_realizado', 'Fecha último pago realizado', T::Fecha], ['numero_siguiente_pago', 'Número siguiente pago', T::Entero],
            ['fecha_siguiente_pago', 'Fecha siguiente pago', T::Fecha], ['dias_mora', 'Días mora', T::Entero], ['dias_atraso', 'Días Atraso', T::Entero],
            ['dias_vencido', 'Días Vencido', T::Entero], ['garantia_liquida', 'Garantía Líquida', T::Monto], ['comentario', 'Comentario', T::Texto],
            ['etiquetas_solicitud', 'Etiquetas de solicitud', T::Texto], ['etiquetas_contrato', 'Etiquetas de contrato', T::Texto],
            ['adquisicion_bienes', 'Adquisición de bienes', T::SiNo], ['dispersado', 'Dispersado', T::SiNo],
            ['fecha_dispersion', 'Fecha dispersión', T::Fecha], ['fecha_dispersion_si_no', 'Fecha dispersión', T::SiNo],
        );

        return self::$cache['saldos'] = array_map(fn (array $d) => new Columna($d[0], $d[1], $d[2]), $c);
    }

    /**
     * Columnas de snapshots_cartera derivadas del layout de Saldos (todas menos la duplicada 156).
     *
     * @return array<string, T>
     */
    public static function columnasSnapshotCartera(): array
    {
        $columnas = [];
        foreach (self::saldos() as $columna) {
            if ($columna->clave !== 'fecha_dispersion_si_no') {
                $columnas[$columna->clave] = $columna->tipo;
            }
        }

        return $columnas;
    }

    /**
     * @param  list<array{0: string, 1: T}>  $definicion
     * @return list<Columna>
     */
    private static function porEncabezado(array $definicion): array
    {
        return array_map(fn (array $d) => new Columna($d[0], $d[0], $d[1]), $definicion);
    }
}
