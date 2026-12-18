/**
 * Formas de los recursos de la API v1 que consume la UI.
 * NOTA: docs/frontend-modulos.md pide tipos GENERADOS desde los presentadores del backend
 * (types/generados/). Mientras no exista el generador, estas formas se mantienen aquí, en un
 * solo lugar, copiadas de los presentadores (PresentadorCaja, PresentadorPago, PresentadorCredito…).
 * Montos: siempre `string` decimal.
 */

export type Decimal = string;
export type Uuid = string;

export type Sobre<T> = { data: T };

export type EmpresaResumen = {
    uuid: Uuid;
    clave: string;
    nombre: string;
    moneda_base: string;
    zona_horaria: string;
};

// ── Caja ────────────────────────────────────────────────────────────────────

export type TipoDenominacion = 'billete' | 'moneda';

export type RenglonConteo = { tipo: TipoDenominacion; valor: Decimal; cantidad: number };
export type RenglonDesglose = RenglonConteo & { importe: Decimal };

export type Denominacion = {
    moneda: string;
    tipo: TipoDenominacion;
    valor: Decimal;
    activa: boolean;
    orden: number;
};

export type Caja = {
    uuid: Uuid;
    codigo: string;
    nombre: string;
    tipo: string;
    estado: 'activa' | 'suspendida' | 'inactiva';
    sucursal_uuid: Uuid | null;
    nodo_uuid: Uuid | null;
    responsable_uuid: Uuid | null;
    moneda: string;
    limite_efectivo: Decimal | null;
    fondo_fijo: Decimal | null;
    tolerancia_diferencia: Decimal | null;
    permite_pagos: boolean;
    permite_desembolsos: boolean;
    modalidad: 'fija' | 'movil' | null;
    ultimo_evento_ciclo: string | null;
    ultimo_numero_ciclo: number | null;
    sesion_vigente_uuid: Uuid | null;
    encargado_uuid: Uuid | null;
    saldo_efectivo?: Decimal;
    excede_limite?: boolean;
};

export type EstadoSesion = 'abierta' | 'en_corte' | 'pendiente_entrega' | 'cerrada' | 'cancelada';

export type SaldosSesion = {
    efectivo_esperado: Decimal;
    por_medio: Record<string, { entradas: Decimal; salidas: Decimal; neto: Decimal }>;
    por_tipo: Record<string, { entrada: Decimal; salida: Decimal }>;
    movimientos: number;
};

export type Arqueo = {
    uuid: Uuid;
    tipo: string;
    efectivo_esperado: Decimal;
    efectivo_contado: Decimal;
    diferencia: Decimal;
    registrado_en: string;
    conteo: RenglonDesglose[];
};

export type Corte = {
    uuid: Uuid;
    tipo: 'parcial' | 'final';
    numero: number;
    efectivo_esperado: Decimal;
    efectivo_contado: Decimal;
    diferencia: Decimal;
    movimientos_incluidos: number;
    registrado_en: string;
};

export type Sesion = {
    uuid: Uuid;
    folio: string;
    caja_uuid: Uuid;
    caja_codigo: string;
    usuario_uuid: Uuid;
    estado: EstadoSesion;
    fecha_operativa: string;
    moneda: string;
    fondo_esperado: Decimal | null;
    fondo_contado: Decimal | null;
    abierta_en: string | null;
    en_corte_desde: string | null;
    cerrada_en: string | null;
    efectivo_esperado_cierre: Decimal | null;
    efectivo_contado_cierre: Decimal | null;
    diferencia_cierre: Decimal | null;
    /** `null` en sesiones de continuidad (ADR 0006): el backend aún no expone `es_continuidad`. */
    numero_ciclo: number | null;
    efectivo_retenido: Decimal | null;
    efectivo_entregado: Decimal | null;
    efectivo_final_cierre: Decimal | null;
    pendiente_entrega_desde: string | null;
    saldos?: SaldosSesion;
    cortes?: Corte[];
    arqueos?: Arqueo[];
    historial?: { de: string | null; a: string; motivo: string | null; ocurrido_en: string }[];
    corte?: Corte;
    entrega?: Entrega | null;
};

export type MovimientoCaja = {
    uuid: Uuid;
    tipo: string;
    naturaleza: 'entrada' | 'salida';
    medio: string;
    monto: Decimal;
    moneda: string;
    origen_tipo: string | null;
    origen_uuid: Uuid | null;
    fecha_valor: string;
    registrado_en: string;
    revierte_uuid: Uuid | null;
    concepto: string | null;
    alerta_limite_efectivo: boolean | null;
};

export type Entrega = {
    uuid: Uuid;
    folio: string;
    estado: 'pendiente_recepcion' | 'recibida' | 'rechazada';
    caja_uuid: Uuid;
    sesion_uuid: Uuid;
    entregado_por_uuid: Uuid | null;
    recibido_por_uuid: Uuid | null;
    monto: Decimal;
    monto_recibido: Decimal | null;
    diferencia_recepcion: Decimal | null;
    diferencia_uuid: Uuid | null;
    moneda: string;
    caja_resguardo_uuid: Uuid | null;
    destino: 'resguardo' | 'deposito_bancario' | 'transferencia' | null;
    registrada_en: string;
    recibida_en: string | null;
    rechazada_en: string | null;
    motivo_rechazo: string | null;
    desglose_entrega: RenglonDesglose[];
    desglose_recepcion: RenglonDesglose[];
};

export type Diferencia = {
    uuid: Uuid;
    sesion_uuid: Uuid;
    origen: 'apertura' | 'arqueo' | 'cierre' | 'entrega';
    tipo: 'sobrante' | 'faltante';
    monto: Decimal;
    estado: 'registrada' | 'justificada' | 'autorizada' | 'contabilizada';
    responsable_uuid: Uuid | null;
    justificacion: string | null;
    registrada_en: string;
};

// ── Pagos ───────────────────────────────────────────────────────────────────

export type EstadoPago = 'registrado' | 'aplicado' | 'aplicado_con_observacion' | 'en_revision' | 'reversado';

export type Pago = {
    uuid: Uuid;
    folio: string;
    estado: EstadoPago;
    credito: { uuid: Uuid; numero_contrato: string } | null;
    monto: Decimal;
    monto_aplicado: Decimal | null;
    excedente: Decimal | null;
    saldo_a_favor: Decimal | null;
    saldo_anterior: Decimal | null;
    saldo_posterior: Decimal | null;
    moneda: string;
    canal: string;
    medio: string;
    fecha_valor: string;
    registrado_en: string;
    aplicado_en: string | null;
    extemporaneo: boolean;
    referencia: string | null;
    observaciones: unknown;
};

export type PagoRegistrado = Pago & { repetido: boolean; recibo: { uuid: Uuid; folio: string } | null };

export type MedioPago = {
    uuid: Uuid;
    codigo: string;
    nombre: string;
    tipo: string;
    requiere_caja: boolean;
    requiere_referencia: boolean;
    activo: boolean;
};

export type EstrategiaExcedente =
    | 'pago_adelantado'
    | 'abono_capital_reduce_plazo'
    | 'abono_capital_reduce_cuota'
    | 'saldo_a_favor';

export type SimulacionPago = {
    cliente: { nombre_corto: string } | null;
    credito: { numero_contrato: string; uuid: Uuid };
    pago: { monto: Decimal; excedente: Decimal | null; estado: string };
    saldo: { antes: Decimal; despues: Decimal; provisional: boolean };
    proximo_pago: { fecha: string | null; monto: Decimal | null } | null;
    aplicaciones: {
        numero_cuota: number | null;
        fecha_cuota: string | null;
        categoria: string;
        codigo: string;
        monto: Decimal;
        es_pago_adelantado: boolean;
    }[];
};

// ── Créditos ────────────────────────────────────────────────────────────────

export type EstadoCredito =
    | 'pendiente_desembolso'
    | 'vigente'
    | 'vencido'
    | 'liquidado'
    | 'castigado'
    | 'reestructurado'
    | 'cancelado';

export type SaldoCredito = {
    saldo_total: Decimal;
    saldo_capital: Decimal;
    saldo_interes: Decimal;
    saldo_iva_interes: Decimal;
    saldo_moratorio: Decimal;
    saldo_iva_moratorio: Decimal;
    saldo_cargos: Decimal;
    saldo_seguros: Decimal;
    saldo_atrasado: Decimal;
    saldo_a_favor: Decimal;
    saldo_liquidar: Decimal;
    total_exigible: Decimal;
    total_pagado: Decimal;
    calculado_al: string | null;
    cuotas_totales: number;
    cuotas_pagadas: number;
    cuotas_vencidas: number;
    numero_siguiente_pago: number | null;
    fecha_siguiente_pago: string | null;
    fecha_ultimo_pago: string | null;
    monto_ultimo_pago: Decimal | null;
    dias_atraso: number;
    tramo_mora: string | null;
    [clave: string]: unknown;
};

export type Credito = {
    uuid: Uuid;
    numero_contrato: string;
    estado: EstadoCredito;
    subestatus: string | null;
    cliente: { uuid: Uuid; numero_cliente: string | null; nombre: string } | null;
    sucursal: { uuid: Uuid; nombre: string } | null;
    producto: { uuid: Uuid; nombre: string } | null;
    ruta_uuid: Uuid | null;
    gestor_uuid: Uuid | null;
    monto: Decimal;
    tasa_anual: Decimal;
    frecuencia: string;
    plazo: number;
    ciclo: number | null;
    fecha_desembolso: string | null;
    fecha_vencimiento: string | null;
    fecha_liquidacion: string | null;
    saldo: SaldoCredito | null;
    pago_sostenido?: Record<string, unknown> | null;
};

export type ConceptoSaldo = {
    categoria: string;
    total: Decimal;
    pagado: Decimal;
    condonado: Decimal;
    ajustado: Decimal;
    saldo: Decimal;
    pendiente: Decimal;
    atrasado: Decimal;
};

export type CreditoDetalle = Credito & {
    principal: Decimal;
    desembolso_neto: Decimal | null;
    tasa_moratoria_anual: Decimal | null;
    periodos_gracia: number | null;
    metodo_amortizacion: string | null;
    convencion_dias: string | null;
    dias_tolerancia: number | null;
    fecha_primer_pago: string | null;
    fecha_traspaso_vencida: string | null;
    etiquetas: string[] | null;
    saldos_por_concepto: ConceptoSaldo[];
};

export type Cuota = {
    uuid: Uuid;
    numero: number;
    fecha_vencimiento: string;
    fecha_limite: string | null;
    saldo_capital_inicial: Decimal;
    saldo_capital_final: Decimal;
    monto_programado: Decimal;
    saldo: Decimal;
    estado: 'pendiente' | 'parcial' | 'pagada' | 'vencida' | 'condonada' | 'reemplazada';
    vigente: boolean;
    pagada_en: string | null;
    conceptos: { categoria: string; codigo: string; programado: Decimal; pagado: Decimal; saldo: Decimal }[];
};

export type VersionCondiciones = {
    uuid: Uuid;
    numero: number;
    motivo: string | null;
    fecha_inicio: string;
    saldo_capital_inicial: Decimal;
    tasa_anual: Decimal;
    regla_tasa: { descripcion: string | null } | null;
    numero_cuotas: number;
    cuota_total: Decimal;
};

export type CalendarioCredito = {
    version_vigente: VersionCondiciones | null;
    versiones: VersionCondiciones[] | null;
    calendarios: { uuid: Uuid; numero_version: number; desde_cuota: number; motivo: string | null }[] | null;
    cuotas: Cuota[];
};

export type MovimientoCredito = {
    uuid: Uuid;
    tipo: string;
    clase_transaccion: string | null;
    operacion: string | null;
    monto: Decimal;
    monto_aplicado: Decimal | null;
    excedente: Decimal | null;
    fecha_valor: string;
    registrado_en: string;
    origen: { tipo: string | null; uuid: Uuid | null } | null;
    reversado: boolean;
    motivo: string | null;
    detalles: { categoria: string; efecto: string; monto: Decimal; es_pago_adelantado: boolean }[];
};

// ── Comunicaciones ──────────────────────────────────────────────────────────

export type Notificacion = {
    uuid: Uuid;
    categoria: string;
    prioridad: string;
    titulo: string;
    cuerpo: string;
    datos: Record<string, unknown> | null;
    leida: boolean;
    leida_en: string | null;
    creada_en: string;
};

// ── Seguridad ───────────────────────────────────────────────────────────────

export type SesionUsuario = {
    uuid: Uuid;
    tipo: 'web' | 'app';
    estado: 'activa' | 'cerrada' | 'revocada' | 'expirada';
    es_actual: boolean;
    dispositivo: string | null;
    navegador: string | null;
    sistema_operativo: string | null;
    ip: string | null;
    empresa: string | null;
    iniciada_en: string | null;
    ultima_actividad_en: string | null;
    expira_en: string | null;
    cerrada_en: string | null;
    motivo: string | null;
};

// ── Cobranza / Reportes ─────────────────────────────────────────────────────

export type PeriodoCobranza = {
    uuid: Uuid;
    clave: string;
    nombre: string;
    desde: string;
    hasta: string;
    estado: string;
};

export type FilaEfectividad = {
    alcance_uuid: Uuid | null;
    alcance_nombre: string | null;
    alcance_tipo: string;
    monto_meta: Decimal;
    cobrado_sano: Decimal;
    cobrado_atraso: Decimal;
    cobrado_vencido: Decimal;
    cobrado_total: Decimal;
    porcentaje_efectividad: Decimal | null;
    porcentaje_sano: Decimal | null;
    contratos_meta: number;
    contratos_cobrados: number;
};

export type CorteReporte = {
    uuid: Uuid;
    tipo: string;
    secuencia: number;
    fecha_corte: string;
    estado: string;
    cerrado_en: string | null;
};

export type GrupoAgregado = {
    grupo: string;
    contratos: number;
    saldo_capital: Decimal;
    saldo_actual: Decimal;
    cartera_vencida: Decimal;
    total_atrasado: Decimal;
};

export type ProgresoTrabajo = {
    uuid?: Uuid;
    estado: string;
    procesados?: number | null;
    total?: number | null;
    porcentaje?: number | string | null;
    posicion_en_cola?: number | null;
    error?: string | null;
};
