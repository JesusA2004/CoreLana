/**
 * Análisis local (solo presentación) de un plan de rotación de rutas: arma las cadenas
 * A→B→C y los ciclos A→B→C→A y marca problemas evidentes antes de enviarlo. La validación
 * definitiva la hace el backend (rutas/rotaciones/{plan}/validar).
 */
export type MovimientoBorrador = {
    rutaUuid: string;
    /** Gestor titular actual de la ruta (sale). */
    saliente: string | null;
    /** Gestor que se queda con la ruta (entra); null = queda sin asignar. */
    entrante: string | null;
};

export type Eslabon = { gestor: string | null; rutaUuid: string };

export type Cadena = {
    /** Orden de paso: cada gestor toma la ruta indicada (la que deja el siguiente eslabón). */
    eslabones: Eslabon[];
    ciclo: boolean;
};

export type Hallazgo = { nivel: 'error' | 'aviso'; codigo: string; rutaUuid?: string; gestor?: string | null; mensaje: string };

/**
 * Cadenas de movimiento. Arista: entrante → saliente (el entrante ocupa la ruta que deja el saliente).
 * Una cadena empieza en un gestor que no deja ruta en el plan (o en cualquiera si es ciclo).
 */
export function armarCadenas(movimientos: MovimientoBorrador[]): Cadena[] {
    const validos = movimientos.filter((m) => m.rutaUuid);
    const porEntrante = new Map<string, MovimientoBorrador>();

    for (const m of validos) {
        if (m.entrante && !porEntrante.has(m.entrante)) {
            porEntrante.set(m.entrante, m);
        }
    }

    const salientes = new Set(validos.map((m) => m.saliente).filter((s): s is string => Boolean(s)));
    const usados = new Set<MovimientoBorrador>();
    const cadenas: Cadena[] = [];

    const recorrer = (inicio: MovimientoBorrador): Cadena => {
        const eslabones: Eslabon[] = [];
        let actual: MovimientoBorrador | undefined = inicio;
        let ciclo = false;

        while (actual && !usados.has(actual)) {
            usados.add(actual);
            eslabones.push({ gestor: actual.entrante, rutaUuid: actual.rutaUuid });
            const siguiente: MovimientoBorrador | undefined = actual.saliente ? porEntrante.get(actual.saliente) : undefined;

            if (siguiente && siguiente === inicio) {
                ciclo = true;
                break;
            }

            actual = siguiente;
        }

        return { eslabones, ciclo };
    };

    // Primero las cadenas abiertas: arrancan en un entrante que no deja ruta en este plan.
    for (const m of validos) {
        if (!usados.has(m) && (!m.entrante || !salientes.has(m.entrante))) {
            cadenas.push(recorrer(m));
        }
    }

    // Lo que queda forma ciclos.
    for (const m of validos) {
        if (!usados.has(m)) {
            cadenas.push(recorrer(m));
        }
    }

    return cadenas;
}

export function revisarPlan(
    movimientos: MovimientoBorrador[],
    permiteSinAsignar: boolean,
    nombre: (gestor: string | null) => string,
): Hallazgo[] {
    const hallazgos: Hallazgo[] = [];
    const conteo = new Map<string, number>();
    const rutas = new Set<string>();

    for (const m of movimientos) {
        if (!m.rutaUuid) {
            hallazgos.push({ nivel: 'error', codigo: 'falta_ruta', mensaje: 'Elige la ruta en cada renglón.' });
            continue;
        }

        if (rutas.has(m.rutaUuid)) {
            hallazgos.push({ nivel: 'error', codigo: 'ruta_repetida', rutaUuid: m.rutaUuid, mensaje: 'Una ruta aparece dos veces.' });
        }

        rutas.add(m.rutaUuid);

        if (!m.entrante) {
            hallazgos.push(
                permiteSinAsignar
                    ? { nivel: 'aviso', codigo: 'ruta_sin_asignar', rutaUuid: m.rutaUuid, mensaje: 'Esta ruta quedará sin gestor.' }
                    : { nivel: 'error', codigo: 'ruta_sin_asignar', rutaUuid: m.rutaUuid, mensaje: 'Elige quién se queda con la ruta.' },
            );
            continue;
        }

        if (m.entrante === m.saliente) {
            hallazgos.push({ nivel: 'aviso', codigo: 'sin_cambio', rutaUuid: m.rutaUuid, mensaje: 'El gestor es el mismo que ya la tiene.' });
        }

        conteo.set(m.entrante, (conteo.get(m.entrante) ?? 0) + 1);
    }

    for (const [gestor, n] of conteo) {
        if (n > 1) {
            hallazgos.push({ nivel: 'error', codigo: 'gestor_en_varias_rutas', gestor, mensaje: `${nombre(gestor)} quedaría en ${n} rutas.` });
        }
    }

    const entrantes = new Set(conteo.keys());

    for (const m of movimientos) {
        if (m.saliente && m.entrante !== m.saliente && !entrantes.has(m.saliente)) {
            hallazgos.push({ nivel: 'aviso', codigo: 'gestor_sin_ruta', gestor: m.saliente, mensaje: `${nombre(m.saliente)} se queda sin ruta.` });
        }
    }

    return hallazgos;
}

/** Texto legible de los hallazgos que devuelve el backend al validar el plan. */
export function mensajeHallazgoServidor(codigo: string): string {
    const m: Record<string, string> = {
        ruta_inactiva: 'La ruta está inactiva.',
        titular_cambio: 'El titular de la ruta cambió desde que se armó el plan. Vuelve a armarlo.',
        ruta_sin_asignar: 'La ruta quedará sin gestor.',
        ruta_sin_asignar_no_permitida: 'Falta elegir quién se queda con la ruta.',
        entrante_es_suplente: 'El gestor que entra ya es suplente de esa ruta.',
        gestor_en_varias_rutas: 'Un gestor quedaría en varias rutas.',
        jornada_abierta: 'El gestor tiene su jornada abierta. Debe cerrarla antes de rotar.',
        caja_abierta: 'El gestor tiene su caja abierta. Debe cerrarla y entregar el efectivo antes de rotar.',
        gestor_sin_ruta: 'Un gestor se queda sin ruta.',
        gestor_con_varias_rutas: 'Un gestor queda con varias rutas.',
    };

    return m[codigo] ?? 'Revisa este movimiento.';
}
