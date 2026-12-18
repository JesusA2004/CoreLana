import { usePage } from '@inertiajs/vue3';
import { computed, shallowRef } from 'vue';
import type { ComputedRef, ShallowRef } from 'vue';
import { tienePermiso } from '@/composables/usePuede';
import { cobranzaApi } from '@/lib/api/cobranza';
import { rutasApi } from '@/lib/api/rutas';
import type { PosicionEnVivo, Ruta } from '@/lib/api/rutas';
import { armarDirectorio, nombreGestor } from './directorio';
import type { OpcionGestor } from './directorio';

/**
 * Rutas del ámbito (hasta 5 páginas de 100) + nombres de gestores conocidos, compartido por las
 * pantallas de campo para pintar "quién" y "qué ruta" en lugar de identificadores.
 */
export function useDatosCampo(): {
    rutas: ShallowRef<Ruta[]>;
    directorio: ComputedRef<OpcionGestor[]>;
    cargando: ShallowRef<boolean>;
    cargar: () => Promise<void>;
    ruta: (uuid: string | null | undefined) => Ruta | undefined;
    etiquetaRuta: (uuid: string | null | undefined) => string;
    gestor: (uuid: string | null | undefined) => string;
} {
    const pagina = usePage();
    const rutas = shallowRef<Ruta[]>([]);
    const enVivo = shallowRef<PosicionEnVivo[]>([]);
    const cargando = shallowRef(false);
    const permisos = computed(() => pagina.props.auth?.permisos ?? []);
    const superadmin = computed(() => pagina.props.auth?.usuario?.es_superadministrador === true);
    const usuario = computed(() => {
        const u = pagina.props.auth?.usuario;

        return u ? { uuid: String(u.uuid), name: String(u.name) } : null;
    });

    async function cargar(): Promise<void> {
        cargando.value = true;

        try {
            const todas: Ruta[] = [];
            let cursor: string | null = null;

            if (tienePermiso(permisos.value, 'rutas.ruta.ver', superadmin.value)) {
                for (let i = 0; i < 5; i++) {
                    const r = await rutasApi.rutas({ por_pagina: 100, cursor: cursor ?? undefined });
                    todas.push(...r.data);
                    cursor = r.meta?.siguiente_cursor ?? null;

                    if (!cursor) {
                        break;
                    }
                }
            }

            rutas.value = todas;

            const conocidos: PosicionEnVivo[] = [];

            if (tienePermiso(permisos.value, 'rutas.ubicacion.ver_equipo', superadmin.value)) {
                conocidos.push(...(await rutasApi.enVivo().then((r) => r.data).catch(() => [])));
            }

            // Los nombres de gestores también llegan en la efectividad del periodo más reciente.
            if (
                tienePermiso(permisos.value, 'cobranza.meta.ver', superadmin.value) &&
                tienePermiso(permisos.value, 'cobranza.efectividad.ver_equipo', superadmin.value)
            ) {
                try {
                    const periodos = (await cobranzaApi.periodos()).data;
                    const reciente = [...periodos].sort((a, b) => b.desde.localeCompare(a.desde))[0];

                    if (reciente) {
                        for (const f of (await cobranzaApi.efectividad(reciente.uuid, 'gestor')).data) {
                            if (f.alcance_uuid && f.alcance_nombre) {
                                conocidos.push({ gestor: { uuid: f.alcance_uuid, nombre: f.alcance_nombre } } as PosicionEnVivo);
                            }
                        }
                    }
                } catch {
                    // Sin efectividad disponible: se etiqueta por ruta.
                }
            }

            enVivo.value = conocidos;
        } finally {
            cargando.value = false;
        }
    }

    const directorio = computed(() => armarDirectorio(rutas.value, enVivo.value, usuario.value));
    const ruta = (uuid: string | null | undefined): Ruta | undefined => (uuid ? rutas.value.find((r) => r.uuid === uuid) : undefined);

    return {
        rutas,
        directorio,
        cargando,
        cargar,
        ruta,
        etiquetaRuta: (uuid) => {
            const r = ruta(uuid);

            return r ? `${r.clave} · ${r.nombre}` : uuid ? 'Ruta fuera de tu alcance' : 'Sin ruta';
        },
        gestor: (uuid) => nombreGestor(directorio.value, uuid),
    };
}
