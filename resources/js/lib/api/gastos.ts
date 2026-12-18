/**
 * API v1 de Gastos (/api/v1/gastos). pagar y reversar exigen Idempotency-Key (operación financiera).
 * Los montos viajan como cadena decimal; el backend calcula total, IVA y prorrateo definitivo.
 */
import { api } from './cliente';
import type { ValorConsulta } from './cliente';
import type { Decimal, Sobre, Uuid } from './tipos';

type Consulta = Record<string, ValorConsulta>;

export type EstadoGasto = 'borrador' | 'solicitado' | 'autorizado' | 'pagado' | 'comprobado' | 'rechazado' | 'cancelado' | 'reversado';
export type MedioPagoGasto = 'efectivo_caja' | 'transferencia' | 'cheque' | 'tarjeta_empresa';
export type AlcanceGasto = 'individual' | 'ruta' | 'sucursal' | 'zona' | 'region' | 'empresa';
export type TipoComprobante = 'cfdi_xml' | 'cfdi_pdf' | 'ticket' | 'foto' | 'otro';

type Ref = { uuid: Uuid; nombre: string };

export type Gasto = {
    uuid: Uuid;
    folio: string;
    estado: EstadoGasto;
    sucursal: (Ref & { uuid: Uuid }) | null;
    categoria: { uuid: Uuid; clave: string; nombre: string } | null;
    clasificacion: { uuid: Uuid; clave: string; tipo_kpi: string } | null;
    proveedor: { uuid: Uuid; nombre: string; rfc: string | null } | null;
    solicitante: Ref | null;
    autorizado_por: Ref | null;
    concepto: string;
    observacion: string | null;
    justificacion: string | null;
    subtotal: Decimal;
    iva: Decimal;
    total: Decimal;
    monto_empleado: Decimal;
    monto_empresa: Decimal;
    moneda: string;
    fecha_gasto: string;
    registrado_en: string;
    medio_pago: MedioPagoGasto;
    cuenta_bancaria: { uuid: Uuid; alias: string } | null;
    referencia_pago: string | null;
    aprobaciones_requeridas: number | null;
    solicitado_en: string | null;
    autorizado_en: string | null;
    pagado_en: string | null;
    fecha_pago: string | null;
    comprobado_en: string | null;
    cerrado_en: string | null;
    motivo_cierre: string | null;
    alcance_atribucion: AlcanceGasto;
    atribuido_a: { colaborador: Ref | null; ruta: { uuid: Uuid; clave: string; nombre: string } | null };
    prorrateado: boolean;
    prorrateo: { destino_tipo: 'usuario' | 'ruta' | 'sucursal'; destino: Ref | null; porcentaje: Decimal; monto: Decimal }[] | null;
};

export type CategoriaGasto = {
    uuid: Uuid;
    clave: string;
    nombre: string;
    clasificacion: { uuid: Uuid; clave: string; tipo_kpi: string } | null;
    requiere_comprobante: boolean;
    requiere_autorizacion_desde: Decimal | null;
    iva_aplicable: boolean;
    tasa_iva: Decimal;
    alcance_por_omision: AlcanceGasto | null;
    activa: boolean;
};

export type ProveedorGasto = { uuid: Uuid; nombre: string; rfc?: string | null; activo?: boolean };

export type Comprobante = {
    uuid: Uuid;
    tipo: TipoComprobante;
    nombre_original: string | null;
    mime: string | null;
    tamano_bytes: number | null;
    cfdi: { uuid_fiscal: string; nombre_emisor: string | null; total: Decimal | null } | null;
    subido_en: string;
};

export type HistorialGasto = {
    historial: { estado_anterior: string | null; estado_nuevo: string; usuario: Uuid | null; motivo: string | null; registrado_en: string }[];
    autorizaciones: { usuario: { uuid: Uuid | null; nombre: string | null }; decision: string; nivel: number; monto: Decimal; comentario: string | null; registrado_en: string }[];
};

export type CuerpoGasto = {
    sucursal: Uuid;
    categoria: Uuid;
    concepto: string;
    subtotal: Decimal;
    iva?: Decimal;
    monto_empleado?: Decimal;
    fecha_gasto: string;
    medio_pago: MedioPagoGasto;
    proveedor?: Uuid;
    cuenta_bancaria?: Uuid;
    observacion?: string;
    justificacion?: string;
    alcance_atribucion?: AlcanceGasto;
    atribuido_usuario?: Uuid;
    atribuido_ruta?: Uuid;
    prorrateo?: { destino_tipo: string; destino: Uuid; porcentaje?: string; monto?: string }[];
};

export type GrupoResumen = Record<string, string | number | boolean | null> & {
    gastos: number;
    subtotal: Decimal;
    iva: Decimal;
    total: Decimal;
    monto_empresa: Decimal;
    monto_empleado: Decimal;
};

export type ResumenGastos = {
    desde: string;
    hasta: string;
    kpi: { opex: Decimal; ebitda: Decimal; excluido_opex: Decimal; total: Decimal; por_tipo_kpi: Record<string, Decimal> };
    grupos: GrupoResumen[];
};

export type ExportacionLendus = {
    hoja: string;
    titulo: string[] | string;
    encabezados: string[];
    filas: (Record<string, unknown> | unknown[])[];
    truncado: boolean;
};

export type RutaResumen = { uuid: Uuid; clave: string; nombre: string; sucursal_uuid: Uuid | null };
export type CuentaBancaria = { uuid: Uuid; alias: string; tipo: string };

export const gastosApi = {
    listar: (consulta: Consulta, senal?: AbortSignal) => api.get<{ data: Gasto[]; meta?: Record<string, unknown> }>('gastos', consulta, senal),
    mostrar: (uuid: string, senal?: AbortSignal) => api.get<Sobre<Gasto>>(`gastos/${uuid}`, undefined, senal),
    crear: (cuerpo: CuerpoGasto) => api.post<Sobre<Gasto>>('gastos', cuerpo),
    solicitar: (uuid: string) => api.post<Sobre<Gasto>>(`gastos/${uuid}/solicitar`),
    autorizar: (uuid: string, comentario?: string) => api.post<Sobre<Gasto>>(`gastos/${uuid}/autorizar`, { comentario: comentario || undefined }),
    rechazar: (uuid: string, motivo: string) => api.post<Sobre<Gasto>>(`gastos/${uuid}/rechazar`, { motivo }),
    cancelar: (uuid: string, motivo: string) => api.post<Sobre<Gasto>>(`gastos/${uuid}/cancelar`, { motivo }),
    comprobar: (uuid: string) => api.post<Sobre<Gasto>>(`gastos/${uuid}/comprobar`),
    pagar: (uuid: string, cuerpo: { cuenta_bancaria?: Uuid; referencia?: string; fecha_pago?: string }, clave: string) =>
        api.financiero<Sobre<Gasto>>(`gastos/${uuid}/pagar`, cuerpo, clave),
    reversar: (uuid: string, motivo: string, clave: string) => api.financiero<Sobre<Gasto>>(`gastos/${uuid}/reversar`, { motivo }, clave),
    historial: (uuid: string, senal?: AbortSignal) => api.get<Sobre<HistorialGasto>>(`gastos/${uuid}/historial`, undefined, senal),
    comprobantes: (uuid: string, senal?: AbortSignal) => api.get<Sobre<Comprobante[]>>(`gastos/${uuid}/comprobantes`, undefined, senal),
    subirComprobante: (uuid: string, tipo: TipoComprobante, archivo: File) => {
        const datos = new FormData();
        datos.append('tipo', tipo);
        datos.append('archivo', archivo);

        return api.post<Sobre<Comprobante>>(`gastos/${uuid}/comprobantes`, datos);
    },
    urlComprobante: (gasto: string, comprobante: string) => `/api/v1/gastos/${gasto}/comprobantes/${comprobante}`,

    categorias: (senal?: AbortSignal) => api.get<Sobre<CategoriaGasto[]>>('gastos/categorias', { solo_activas: true }, senal),
    proveedores: (senal?: AbortSignal) => api.get<{ data: ProveedorGasto[] }>('gastos/proveedores', { por_pagina: 100 }, senal),
    resumen: (consulta: Consulta, senal?: AbortSignal) => api.get<Sobre<ResumenGastos>>('gastos/reportes/resumen', consulta, senal),
    exportacionLendus: (consulta: Consulta, senal?: AbortSignal) =>
        api.get<Sobre<ExportacionLendus>>('gastos/reportes/exportacion-lendus', consulta, senal),

    rutas: (senal?: AbortSignal) => api.get<{ data: RutaResumen[] }>('rutas', { por_pagina: 100, estado: 'activa' }, senal),
    cuentasBancarias: (senal?: AbortSignal) => api.get<{ data: CuentaBancaria[] }>('tesoreria/cuentas-bancarias', { por_pagina: 100 }, senal),
};
