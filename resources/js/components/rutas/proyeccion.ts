/**
 * Proyección equirectangular local (corrige longitud por cos(latitud media)) a coordenadas 0–1
 * dentro de un recuadro con margen. Se usa en el esquema de campo cuando no hay estilo de mapa.
 */
export type Coordenada = { latitud: number; longitud: number };
export type PuntoPlano = { x: number; y: number };

export function proyectar<T extends Coordenada>(puntos: T[], margen = 0.12): (T & PuntoPlano)[] {
    const validos = puntos.filter((p) => Number.isFinite(p.latitud) && Number.isFinite(p.longitud));

    if (validos.length === 0) {
        return [];
    }

    const latMedia = validos.reduce((s, p) => s + p.latitud, 0) / validos.length;
    const k = Math.cos((latMedia * Math.PI) / 180) || 1;
    const xs = validos.map((p) => p.longitud * k);
    const ys = validos.map((p) => p.latitud);
    const [minX, maxX, minY, maxY] = [Math.min(...xs), Math.max(...xs), Math.min(...ys), Math.max(...ys)];
    const lado = Math.max(maxX - minX, maxY - minY) || 0.01;
    const cx = (minX + maxX) / 2;
    const cy = (minY + maxY) / 2;
    const escala = (1 - 2 * margen) / lado;

    return validos.map((p) => ({
        ...p,
        x: 0.5 + (p.longitud * k - cx) * escala,
        // y crece hacia abajo en pantalla.
        y: 0.5 - (p.latitud - cy) * escala,
    }));
}

/** Centro y extensión [[oeste, sur], [este, norte]] para encuadrar el mapa. */
export function limites(puntos: Coordenada[]): [[number, number], [number, number]] | null {
    const v = puntos.filter((p) => Number.isFinite(p.latitud) && Number.isFinite(p.longitud));

    if (v.length === 0) {
        return null;
    }

    const lng = v.map((p) => p.longitud);
    const lat = v.map((p) => p.latitud);

    return [
        [Math.min(...lng), Math.min(...lat)],
        [Math.max(...lng), Math.max(...lat)],
    ];
}
