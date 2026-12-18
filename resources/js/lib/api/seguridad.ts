/**
 * API v1 de administración de Seguridad: roles y permisos, asignaciones por ámbito, límites por
 * monto, delegaciones, bajas de usuario y sesiones de otros usuarios (docs/seguridad.md).
 * Montos como cadena decimal. Roles por NOMBRE (único por empresa).
 */
import { api } from './cliente';
import type { ValorConsulta } from './cliente';
import type { SesionUsuario, Sobre, Uuid } from './tipos';

type Consulta = Record<string, ValorConsulta>;

export type PermisoCatalogo = {
    nombre: string;
    dominio: string;
    descripcion: string | null;
    sensible: boolean;
    por_monto: boolean;
    dual: boolean;
};

export type RolResumen = {
    nombre: string;
    descripcion: string | null;
    es_base: boolean;
    total_permisos: number;
};
export type RolDetalle = {
    nombre: string;
    descripcion: string | null;
    es_base: boolean;
    permisos: string[];
};

export type NivelAmbito =
    | 'empresa'
    | 'region'
    | 'zona'
    | 'sucursal'
    | 'nodo'
    | 'caja';

export type Asignacion = {
    uuid: Uuid;
    nivel: NivelAmbito;
    activa: boolean;
    usuario: { uuid: Uuid; nombre: string };
    rol: string | null;
    region_uuid: Uuid | null;
    zona_uuid: Uuid | null;
    sucursal_uuid: Uuid | null;
    nodo_uuid: Uuid | null;
    caja_uuid: Uuid | null;
    vigente_desde: string | null;
    vigente_hasta: string | null;
    revocada_en: string | null;
};

export type Limite = {
    uuid: Uuid;
    permiso: string;
    rol: string | null;
    usuario_uuid: Uuid | null;
    monto_maximo: string;
    moneda: string;
};

export type Delegacion = {
    uuid: Uuid;
    delegante_uuid: Uuid;
    delegado_uuid: Uuid;
    motivo: string;
    permisos: string[];
    vigente_desde: string;
    vigente_hasta: string;
    revocada_en: string | null;
};

export type UnidadOrganizacional = {
    uuid: Uuid;
    nombre: string;
    clave?: string | null;
    codigo?: string | null;
};

export const seguridadApi = {
    permisos: (senal?: AbortSignal) =>
        api.get<Sobre<PermisoCatalogo[]>>(
            'seguridad/permisos',
            undefined,
            senal,
        ),
    roles: (senal?: AbortSignal) =>
        api.get<Sobre<RolResumen[]>>('seguridad/roles', undefined, senal),
    rol: (nombre: string, senal?: AbortSignal) =>
        api.get<Sobre<RolDetalle>>(
            `seguridad/roles/${nombre}`,
            undefined,
            senal,
        ),
    crearRol: (cuerpo: {
        nombre: string;
        descripcion?: string | null;
        permisos: string[];
    }) => api.post<Sobre<RolDetalle>>('seguridad/roles', cuerpo),
    editarRol: (
        nombre: string,
        cuerpo: { descripcion?: string | null; permisos?: string[] },
    ) => api.put<Sobre<RolDetalle>>(`seguridad/roles/${nombre}`, cuerpo),
    eliminarRol: (nombre: string) =>
        api.delete<null>(`seguridad/roles/${nombre}`),

    rolesUsuario: (usuario: string, senal?: AbortSignal) =>
        api.get<Sobre<string[]>>(
            `seguridad/usuarios/${usuario}/roles`,
            undefined,
            senal,
        ),
    asignarRol: (usuario: string, rol: string) =>
        api.post<unknown>(`seguridad/usuarios/${usuario}/roles`, { rol }),
    retirarRol: (usuario: string, rol: string) =>
        api.delete<null>(`seguridad/usuarios/${usuario}/roles/${rol}`),
    bajaUsuario: (
        usuario: string,
        cuerpo: { motivo: string; dejar_cartera_pendiente?: boolean },
    ) =>
        api.post<Sobre<Record<string, unknown>>>(
            `seguridad/usuarios/${usuario}/baja`,
            cuerpo,
        ),
    reactivarUsuario: (usuario: string, motivo: string) =>
        api.post<Sobre<{ usuario_uuid: Uuid; estaba_dado_de_baja: boolean }>>(
            `seguridad/usuarios/${usuario}/reactivar`,
            { motivo },
        ),

    asignaciones: (consulta: Consulta, senal?: AbortSignal) =>
        api.get<{
            data: Asignacion[];
            meta: { por_pagina: number; siguiente_cursor: string | null };
        }>('seguridad/asignaciones', consulta, senal),
    crearAsignacion: (cuerpo: {
        usuario: string;
        nivel: NivelAmbito;
        unidad?: string | null;
        rol?: string | null;
        vigente_desde?: string | null;
        vigente_hasta?: string | null;
    }) => api.post<unknown>('seguridad/asignaciones', cuerpo),
    editarAsignacion: (uuid: string, vigenteHasta: string | null) =>
        api.patch<unknown>(`seguridad/asignaciones/${uuid}`, {
            vigente_hasta: vigenteHasta,
        }),
    revocarAsignacion: (uuid: string) =>
        api.delete<null>(`seguridad/asignaciones/${uuid}`),

    limites: (senal?: AbortSignal) =>
        api.get<Sobre<Limite[]>>('seguridad/limites', undefined, senal),
    crearLimite: (cuerpo: {
        permiso: string;
        monto_maximo: string;
        rol?: string | null;
        usuario?: string | null;
    }) => api.post<Sobre<Limite>>('seguridad/limites', cuerpo),
    editarLimite: (uuid: string, montoMaximo: string) =>
        api.put<Sobre<Limite>>(`seguridad/limites/${uuid}`, {
            monto_maximo: montoMaximo,
        }),
    eliminarLimite: (uuid: string) =>
        api.delete<null>(`seguridad/limites/${uuid}`),

    delegaciones: (soloVigentes: boolean, senal?: AbortSignal) =>
        api.get<Sobre<Delegacion[]>>(
            'seguridad/delegaciones',
            { solo_vigentes: soloVigentes },
            senal,
        ),
    crearDelegacion: (cuerpo: {
        delegado: string;
        permisos: string[];
        vigente_desde?: string | null;
        vigente_hasta: string;
        motivo: string;
    }) => api.post<unknown>('seguridad/delegaciones', cuerpo),
    revocarDelegacion: (uuid: string) =>
        api.delete<null>(`seguridad/delegaciones/${uuid}`),

    sesionesUsuario: (
        usuario: string,
        consulta: Consulta,
        senal?: AbortSignal,
    ) =>
        api.get<{ data: SesionUsuario[]; meta: Record<string, unknown> }>(
            `seguridad/usuarios/${usuario}/sesiones`,
            consulta,
            senal,
        ),
    cerrarSesionUsuario: (usuario: string, sesion: string) =>
        api.post<unknown>(
            `seguridad/usuarios/${usuario}/sesiones/${sesion}/cerrar`,
        ),
    cerrarTodasUsuario: (usuario: string) =>
        api.post<unknown>(
            `seguridad/usuarios/${usuario}/sesiones/cerrar-todas`,
        ),
    eliminarSesionUsuario: (usuario: string, sesion: string) =>
        api.delete<unknown>(`seguridad/usuarios/${usuario}/sesiones/${sesion}`),
    eliminarCerradasUsuario: (usuario: string) =>
        api.delete<unknown>(`seguridad/usuarios/${usuario}/sesiones`),
};

/** Catálogos organizacionales para elegir la unidad de un ámbito. */
export const organizacionApi = {
    unidades: (nivel: Exclude<NivelAmbito, 'empresa'>, senal?: AbortSignal) => {
        const ruta = {
            region: 'organizacion/regiones',
            zona: 'organizacion/zonas',
            sucursal: 'organizacion/sucursales',
            nodo: 'organizacion/nodos',
            caja: 'caja/cajas',
        }[nivel];

        return api.get<{ data: UnidadOrganizacional[] }>(
            ruta,
            { por_pagina: 100 },
            senal,
        );
    },
};

export const NIVELES: Record<NivelAmbito, string> = {
    empresa: 'Toda la empresa',
    region: 'Región',
    zona: 'Zona',
    sucursal: 'Sucursal',
    nodo: 'Punto operativo',
    caja: 'Caja',
};

/** Etiqueta legible de un rol a partir de su nombre técnico (`gerente_sucursal` → "Gerente sucursal"). */
export function etiquetaRol(nombre: string): string {
    const t = nombre.replace(/_/g, ' ').trim();

    return t.charAt(0).toUpperCase() + t.slice(1);
}

export type GrupoPermisos = { dominio: string; permisos: PermisoCatalogo[] };

/** Agrupa por dominio y filtra por texto (nombre o descripción, sin acentos ni mayúsculas). */
export function agruparPermisos(
    permisos: readonly PermisoCatalogo[],
    busqueda = '',
): GrupoPermisos[] {
    const q = normalizar(busqueda);
    const grupos = new Map<string, PermisoCatalogo[]>();

    for (const p of permisos) {
        if (
            q &&
            !normalizar(
                `${p.nombre} ${p.descripcion ?? ''} ${p.dominio}`,
            ).includes(q)
        ) {
            continue;
        }

        const d = p.dominio || p.nombre.split('.')[0] || 'otros';
        grupos.set(d, [...(grupos.get(d) ?? []), p]);
    }

    return [...grupos.entries()]
        .sort(([a], [b]) => a.localeCompare(b, 'es'))
        .map(([dominio, lista]) => ({
            dominio,
            permisos: lista.sort((a, b) => a.nombre.localeCompare(b.nombre)),
        }));
}

export function normalizar(t: string): string {
    return t
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .trim();
}

/** Usuarios distintos que aparecen en una lista de asignaciones (no hay listado de usuarios en la API). */
export function usuariosDeAsignaciones(
    asignaciones: readonly Asignacion[],
): { uuid: Uuid; nombre: string; asignaciones: number }[] {
    const mapa = new Map<
        string,
        { uuid: Uuid; nombre: string; asignaciones: number }
    >();

    for (const a of asignaciones) {
        const u = mapa.get(a.usuario.uuid);
        mapa.set(a.usuario.uuid, {
            uuid: a.usuario.uuid,
            nombre: a.usuario.nombre,
            asignaciones: (u?.asignaciones ?? 0) + 1,
        });
    }

    return [...mapa.values()].sort((a, b) =>
        a.nombre.localeCompare(b.nombre, 'es'),
    );
}

/** Nombre técnico de un rol a partir de lo que escribe la persona ("Jefa de cobranza" → `jefa_de_cobranza`). */
export function claveRol(texto: string): string {
    return normalizar(texto)
        .replace(/[^a-z0-9]+/g, '_')
        .replace(/^_+|_+$/g, '')
        .slice(0, 80);
}

/** Etiqueta legible de un dominio del catálogo de permisos. */
export const DOMINIOS: Record<string, string> = {
    auditoria: 'Auditoría',
    caja: 'Caja',
    cobranza: 'Cobranza',
    comunicaciones: 'Comunicaciones',
    contabilidad: 'Contabilidad',
    creditos: 'Créditos',
    desembolsos: 'Desembolsos',
    fondeo: 'Fondeo',
    gastos: 'Gastos',
    grupos: 'Grupos',
    impresion: 'Impresión',
    migracion: 'Migración',
    organizacion: 'Organización',
    originacion: 'Originación',
    pagos: 'Pagos',
    personas: 'Personas',
    productos: 'Productos',
    reestructuras: 'Reestructuras',
    reportes: 'Reportes',
    revisiones: 'Revisiones',
    riesgos: 'Riesgos',
    rutas: 'Rutas y campo',
    seguridad: 'Seguridad',
    sincronizacion: 'Sincronización',
    tesoreria: 'Tesorería',
};

export function etiquetaDominio(d: string): string {
    return DOMINIOS[d] ?? etiquetaRol(d);
}
