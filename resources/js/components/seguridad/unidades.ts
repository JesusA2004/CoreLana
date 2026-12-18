import { reactive } from 'vue';
import { organizacionApi } from '@/lib/api/seguridad';
import type {
    Asignacion,
    NivelAmbito,
    UnidadOrganizacional,
} from '@/lib/api/seguridad';

type NivelUnidad = Exclude<NivelAmbito, 'empresa'>;

/**
 * Catálogo de unidades organizacionales por nivel (regiones, zonas, sucursales, nodos, cajas),
 * cargado una vez por nivel y compartido. Sirve para elegir la unidad de un ámbito y para mostrar
 * su nombre en lugar del identificador.
 */
const estado = reactive<{
    listas: Partial<Record<NivelUnidad, UnidadOrganizacional[]>>;
    cargando: Partial<Record<NivelUnidad, boolean>>;
}>({
    listas: {},
    cargando: {},
});
const pendientes = new Map<NivelUnidad, Promise<void>>();

export function cargarUnidades(nivel: NivelUnidad): Promise<void> {
    if (!pendientes.has(nivel)) {
        estado.cargando[nivel] = true;
        pendientes.set(
            nivel,
            organizacionApi
                .unidades(nivel)
                .then((r) => {
                    estado.listas[nivel] = r.data;
                })
                .catch(() => {
                    estado.listas[nivel] = [];
                    pendientes.delete(nivel);
                })
                .finally(() => {
                    estado.cargando[nivel] = false;
                }),
        );
    }

    return pendientes.get(nivel)!;
}

export function unidadesDe(nivel: NivelUnidad): UnidadOrganizacional[] {
    return estado.listas[nivel] ?? [];
}

export function cargandoUnidades(nivel: NivelUnidad): boolean {
    return estado.cargando[nivel] === true;
}

export function uuidUnidad(a: Asignacion): string | null {
    return (
        a.region_uuid ??
        a.zona_uuid ??
        a.sucursal_uuid ??
        a.nodo_uuid ??
        a.caja_uuid ??
        null
    );
}

/** Nombre de la unidad de la asignación (dispara la carga de su nivel si hace falta). */
export function nombreUnidad(a: Asignacion): string {
    if (a.nivel === 'empresa') {
        return 'Toda la empresa';
    }

    const uuid = uuidUnidad(a);
    const lista = estado.listas[a.nivel];

    if (!lista) {
        void cargarUnidades(a.nivel);

        return '…';
    }

    const u = lista.find((x) => x.uuid === uuid);

    return u ? u.nombre : 'Unidad sin acceso';
}
