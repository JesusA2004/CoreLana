import { componer, crearHalo, crearLluvia } from './comun';
import { definirTemporada } from '@/lib/temporadas/tipos';

/** Día del Padre: azul profundo y destellos plateados. */
export default definirTemporada({
    clave: 'dia_del_padre',
    paleta: ['azul', 'plata'],
    adorno: {
        cordon: { estilo: 'hilo', colores: ['plata'], arcos: 3, comba: 24 },
        colgantes: [
            { forma: 'rombo', x: 12, hilo: 42, tam: 18, color: 'azul', color2: 'plata' },
            { forma: 'estrella', x: 24, hilo: 22, tam: 14, color: 'plata', color2: 'blanco' },
            { forma: 'rombo', x: 88, hilo: 38, tam: 18, color: 'azul', color2: 'plata' },
        ],
        marca: { brillo: 'azul', destellos: ['plata', 'cielo'] },
    },
    crearEscena(ctx) {
        return componer([
            crearHalo(ctx, { color: 'azul', radio: 300, x: -0.3, y: 0.3, opacidad: 0.2 }),
            crearLluvia(ctx, {
                cantidad: 36,
                formas: ['destello', 'circulo'],
                colores: ['plata', 'cielo'],
                tam: [3, 8],
                velocidad: 9,
                vaiven: 12,
                sube: true,
                opacidad: 0.5,
                aditivo: ctx.tono === 'oscuro',
                apartar: true,
            }),
        ]);
    },
});
