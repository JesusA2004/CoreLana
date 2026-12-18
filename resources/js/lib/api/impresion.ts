/**
 * API v1 del dominio Impresión (estudio de tickets). Ver docs/impresion.md §API.
 */
import type { DatosTicket, DisenoTicket } from '@/lib/ticket';
import { api, solicitar } from './cliente';
import type { Sobre } from './tipos';

export type TipoComprobante =
    | 'pago'
    | 'desembolso'
    | 'entrega_efectivo'
    | 'promesa_pago'
    | 'convenio'
    | 'visita'
    | 'reimpresion';
export type EstadoPlantilla = 'borrador' | 'publicada' | 'archivada';

export const TIPOS_COMPROBANTE: { valor: TipoComprobante; etiqueta: string }[] =
    [
        { valor: 'pago', etiqueta: 'Pago' },
        { valor: 'desembolso', etiqueta: 'Desembolso' },
        { valor: 'entrega_efectivo', etiqueta: 'Entrega de efectivo' },
        { valor: 'promesa_pago', etiqueta: 'Promesa de pago' },
        { valor: 'convenio', etiqueta: 'Convenio' },
        { valor: 'visita', etiqueta: 'Visita' },
        { valor: 'reimpresion', etiqueta: 'Reimpresión' },
    ];

export function etiquetaComprobante(tipo: string): string {
    return TIPOS_COMPROBANTE.find((t) => t.valor === tipo)?.etiqueta ?? tipo;
}

export type PlantillaTicket = {
    uuid: string;
    tipo_comprobante: TipoComprobante;
    sucursal: { uuid: string; nombre: string } | null;
    nombre: string;
    ancho_papel: 58 | 80;
    estado: EstadoPlantilla;
    version: number | null;
    vigente_desde: string | null;
    hash_diseno: string | null;
    cambios_sin_publicar?: boolean;
    diseno?: DisenoTicket;
    publicada_en: string | null;
    archivada_en: string | null;
    creada_en: string | null;
    actualizada_en: string | null;
};

export type VersionPlantilla = {
    uuid: string;
    version: number;
    ancho_papel: 58 | 80;
    hash_diseno: string;
    recursos: string[] | null;
    vigente_desde: string;
    restaurada_de: number | null;
    publicada_en: string;
    diseno?: DisenoTicket;
};

export type VariableCatalogo = {
    nombre: string;
    tipo: string;
    descripcion: string;
    ejemplo: unknown;
};

export type CatalogoEstudio = {
    version: number;
    variables: VariableCatalogo[];
    colecciones: Record<string, unknown>;
    escenarios: Record<string, string>;
    bloques: string[];
    condiciones: string[];
    tipos_comprobante: string[];
    anchos_px: Record<string, number>;
    limites: {
        bloques: number;
        bytes_diseno: number;
        bytes_qr: number;
        profundidad_condicion: number;
    };
};

export type RecursoTicket = {
    uuid: string;
    nombre: string;
    tipo: 'logo' | 'fondo';
    ancho_papel: 58 | 80;
    mime: string;
    tamano_bytes: number;
    original: { ancho: number; alto: number; sha256: string };
    raster: { ancho: number; alto: number; sha256: string; intensidad: number };
    eliminado: boolean;
    creado_en: string | null;
    pbm_base64?: string;
};

export type RasterRecurso = {
    ancho: number;
    alto: number;
    sha256: string;
    pbm_base64: string;
};

export type VistaPrevia = {
    diseno: DisenoTicket;
    datos: DatosTicket;
    escenario: string | null;
    ancho_px: number;
    recursos: Record<string, RasterRecurso>;
    escenarios: Record<string, string>;
};

export type EntradaBitacora = {
    accion: string;
    usuario: string | null;
    antes: unknown;
    despues: unknown;
    metadatos: Record<string, unknown> | null;
    registrado_en: string;
};

type Lista<T> = { data: T[]; meta?: Record<string, unknown>; links?: unknown };

export const impresionApi = {
    variables: (senal?: AbortSignal) =>
        api.get<Sobre<CatalogoEstudio>>(
            'impresion/variables',
            undefined,
            senal,
        ),
    plantillas: (
        consulta: Record<string, string | undefined>,
        senal?: AbortSignal,
    ) =>
        api.get<Lista<PlantillaTicket>>(
            'impresion/plantillas',
            consulta,
            senal,
        ),
    plantilla: (uuid: string, senal?: AbortSignal) =>
        api.get<Sobre<PlantillaTicket>>(
            `impresion/plantillas/${uuid}`,
            undefined,
            senal,
        ),
    crear: (cuerpo: {
        tipo_comprobante: TipoComprobante;
        sucursal?: string | null;
        nombre: string;
        ancho_papel: 58 | 80;
        diseno: DisenoTicket;
    }) => api.post<Sobre<PlantillaTicket>>('impresion/plantillas', cuerpo),
    guardar: (
        uuid: string,
        cuerpo: { nombre?: string; diseno?: DisenoTicket },
    ) =>
        api.put<Sobre<PlantillaTicket>>(`impresion/plantillas/${uuid}`, cuerpo),
    publicar: (uuid: string, vigenteDesde: string | null) =>
        api.post<Sobre<VersionPlantilla>>(
            `impresion/plantillas/${uuid}/publicar`,
            vigenteDesde ? { vigente_desde: vigenteDesde } : {},
        ),
    restaurar: (uuid: string, version: number) =>
        api.post<Sobre<VersionPlantilla>>(
            `impresion/plantillas/${uuid}/restaurar`,
            { version },
        ),
    archivar: (uuid: string) =>
        api.post<Sobre<PlantillaTicket>>(
            `impresion/plantillas/${uuid}/archivar`,
        ),
    versiones: (uuid: string, conDiseno = false, senal?: AbortSignal) =>
        api.get<Lista<VersionPlantilla>>(
            `impresion/plantillas/${uuid}/versiones`,
            { con_diseno: conDiseno || undefined },
            senal,
        ),
    bitacora: (uuid: string, senal?: AbortSignal) =>
        api.get<Sobre<EntradaBitacora[]>>(
            `impresion/plantillas/${uuid}/bitacora`,
            undefined,
            senal,
        ),
    vistaPrevia: (
        uuid: string,
        cuerpo: { escenario?: string; reimpresion?: boolean; version?: number },
        senal?: AbortSignal,
    ) =>
        solicitar<Sobre<VistaPrevia>>(
            'POST',
            `impresion/plantillas/${uuid}/vista-previa`,
            { cuerpo, senal },
        ),
    vistaPreviaLibre: (
        cuerpo: {
            diseno: DisenoTicket;
            escenario?: string;
            reimpresion?: boolean;
            sucursal?: string;
        },
        senal?: AbortSignal,
    ) =>
        solicitar<Sobre<VistaPrevia>>('POST', 'impresion/vista-previa', {
            cuerpo,
            senal,
        }),
    recursos: (
        consulta: { tipo?: 'logo' | 'fondo' } = {},
        senal?: AbortSignal,
    ) => api.get<Lista<RecursoTicket>>('impresion/recursos', consulta, senal),
    recurso: (uuid: string, senal?: AbortSignal) =>
        api.get<Sobre<RecursoTicket>>(
            `impresion/recursos/${uuid}`,
            undefined,
            senal,
        ),
    subirRecurso: (datos: {
        archivo: File;
        nombre: string;
        tipo: 'logo' | 'fondo';
        ancho_papel: 58 | 80;
        ancho_px?: number;
        intensidad?: number;
    }) => {
        const formulario = new FormData();
        formulario.append('archivo', datos.archivo);
        formulario.append('nombre', datos.nombre);
        formulario.append('tipo', datos.tipo);
        formulario.append('ancho_papel', String(datos.ancho_papel));

        if (datos.ancho_px) {
            formulario.append('ancho_px', String(datos.ancho_px));
        }

        if (datos.intensidad) {
            formulario.append('intensidad', String(datos.intensidad));
        }

        return api.post<Sobre<RecursoTicket>>('impresion/recursos', formulario);
    },
    eliminarRecurso: (uuid: string) =>
        api.delete<Sobre<RecursoTicket>>(`impresion/recursos/${uuid}`),
};
