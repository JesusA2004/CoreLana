/**
 * Estado compartido de la temporada en la web. Módulo ligero (sin three/gsap).
 *
 * La temporada llega del servidor en la prop compartida `temporada`; aquí
 * solo se carga su definición (chunk de unos KB) y se recuerda si el usuario
 * ocultó la decoración en esta temporada.
 */
import { usePage } from '@inertiajs/vue3';
import { computed, ref, shallowRef, watch } from 'vue';
import type { ComputedRef, Ref, ShallowRef } from 'vue';
import { cargarTemporada } from '@/lib/temporadas/escenas';
import type { DefinicionTemporada, TemporadaActiva } from '@/lib/temporadas/tipos';

const definicion = shallowRef<DefinicionTemporada | null>(null);
const oculto = ref(false);
let claveCargada = '';

const llaveOculto = (t: TemporadaActiva): string =>
    `corelana.temporada.oculta.${t.clave}.${t.desde}`;

function leerOculto(t: TemporadaActiva | null): void {
    try {
        oculto.value = t !== null && window.localStorage.getItem(llaveOculto(t)) === '1';
    } catch {
        oculto.value = false;
    }
}

export interface EstadoTemporada {
    temporada: ComputedRef<TemporadaActiva | null>;
    definicion: ShallowRef<DefinicionTemporada | null>;
    /** El usuario ocultó la decoración de esta temporada (en este navegador). */
    oculto: Ref<boolean>;
    ocultar(): void;
    mostrar(): void;
}

function esTemporada(valor: unknown): valor is TemporadaActiva {
    return (
        typeof valor === 'object' &&
        valor !== null &&
        typeof (valor as { clave?: unknown }).clave === 'string' &&
        typeof (valor as { desde?: unknown }).desde === 'string'
    );
}

export function useTemporada(): EstadoTemporada {
    const pagina = usePage();
    const temporada = computed<TemporadaActiva | null>(() => {
        const valor = (pagina.props as { temporada?: unknown }).temporada;

        return esTemporada(valor) ? valor : null;
    });

    watch(
        () => temporada.value?.clave ?? '',
        (clave) => {
            if (clave === claveCargada) {
                return;
            }

            claveCargada = clave;
            leerOculto(temporada.value);

            if (clave === '') {
                definicion.value = null;

                return;
            }

            void cargarTemporada(clave).then((def) => {
                if (claveCargada === clave) {
                    definicion.value = def;
                }
            });
        },
        { immediate: true },
    );

    const guardar = (valor: boolean): void => {
        oculto.value = valor;

        try {
            if (temporada.value) {
                if (valor) {
                    window.localStorage.setItem(llaveOculto(temporada.value), '1');
                } else {
                    window.localStorage.removeItem(llaveOculto(temporada.value));
                }
            }
        } catch {
            // Sin almacenamiento: solo esta vista.
        }
    };

    return {
        temporada,
        definicion,
        oculto,
        ocultar: () => guardar(true),
        mostrar: () => guardar(false),
    };
}
