/**
 * Registro de escenas: una entrada por clave de App\Nucleo\Temporadas\Temporada,
 * cada una en su propio chunk (import dinámico, unos KB sin three/gsap).
 */
import type { ClaveTemporada, DefinicionTemporada } from '@/lib/temporadas/tipos';

type Cargador = () => Promise<{ default: DefinicionTemporada }>;

export const ESCENAS: Record<ClaveTemporada, Cargador> = {
    ano_nuevo: () => import('./ano_nuevo'),
    dia_de_reyes: () => import('./dia_de_reyes'),
    amor_y_amistad: () => import('./amor_y_amistad'),
    dia_de_la_mujer: () => import('./dia_de_la_mujer'),
    primavera: () => import('./primavera'),
    dia_del_nino: () => import('./dia_del_nino'),
    dia_del_trabajo: () => import('./dia_del_trabajo'),
    dia_de_las_madres: () => import('./dia_de_las_madres'),
    dia_del_padre: () => import('./dia_del_padre'),
    verano: () => import('./verano'),
    fiestas_patrias: () => import('./fiestas_patrias'),
    dia_de_muertos: () => import('./dia_de_muertos'),
    dia_del_hombre: () => import('./dia_del_hombre'),
    navidad: () => import('./navidad'),
    fin_de_ano: () => import('./fin_de_ano'),
};

const cache = new Map<string, Promise<DefinicionTemporada | null>>();

/** Definición de la temporada, o null si la clave no existe o el chunk no llega. */
export function cargarTemporada(clave: string): Promise<DefinicionTemporada | null> {
    const cargador = ESCENAS[clave as ClaveTemporada] as Cargador | undefined;

    if (!cargador) {
        return Promise.resolve(null);
    }

    let promesa = cache.get(clave);

    if (!promesa) {
        promesa = cargador()
            .then((m) => m.default)
            .catch(() => {
                cache.delete(clave);

                return null;
            });
        cache.set(clave, promesa);
    }

    return promesa;
}
