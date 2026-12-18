/**
 * Directorio de gestores conocido por la UI de campo. La API aún no expone un listado de usuarios
 * con nombre; se arma con lo que sí devuelve: nombres de las jornadas en vivo y titulares/suplentes
 * de las rutas (etiquetados por su ruta cuando no se conoce el nombre).
 */
import type { PosicionEnVivo, Ruta } from '@/lib/api/rutas';

export type OpcionGestor = { uuid: string; etiqueta: string; detalle?: string };

export function armarDirectorio(rutas: Ruta[], enVivo: PosicionEnVivo[] = [], propio?: { uuid: string; name: string } | null): OpcionGestor[] {
    const nombres = new Map<string, string>();

    for (const p of enVivo) {
        if (p.gestor?.uuid && p.gestor.nombre) {
            nombres.set(p.gestor.uuid, p.gestor.nombre);
        }
    }

    if (propio?.uuid) {
        nombres.set(propio.uuid, propio.name);
    }

    const opciones = new Map<string, OpcionGestor>();
    const agregar = (uuid: string | null, rol: string, ruta: Ruta): void => {
        if (!uuid) {
            return;
        }

        const previa = opciones.get(uuid);
        const detalle = `${rol} de ${ruta.clave}`;

        if (previa) {
            previa.detalle = previa.detalle ? `${previa.detalle} · ${detalle}` : detalle;

            return;
        }

        opciones.set(uuid, { uuid, etiqueta: nombres.get(uuid) ?? `${rol} de ${ruta.clave} · ${ruta.nombre}`, detalle: nombres.has(uuid) ? detalle : undefined });
    };

    for (const r of rutas) {
        agregar(r.gestor_titular_uuid, 'Titular', r);
        agregar(r.gestor_suplente_uuid, 'Suplente', r);
    }

    for (const [uuid, nombre] of nombres) {
        if (!opciones.has(uuid)) {
            opciones.set(uuid, { uuid, etiqueta: nombre });
        }
    }

    return [...opciones.values()].sort((a, b) => a.etiqueta.localeCompare(b.etiqueta, 'es'));
}

export function nombreGestor(directorio: OpcionGestor[], uuid: string | null | undefined): string {
    if (!uuid) {
        return 'Sin asignar';
    }

    return directorio.find((o) => o.uuid === uuid)?.etiqueta ?? 'Gestor sin nombre registrado';
}
