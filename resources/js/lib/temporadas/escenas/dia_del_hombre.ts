import { componer, crearLluvia } from './comun';
import { definirTemporada } from '@/lib/temporadas/tipos';

/** Día del Hombre: azul y plata, apenas un polvo luminoso. */
export default definirTemporada({
    clave: 'dia_del_hombre',
    paleta: ['azul', 'plata'],
    adorno: {
        cordon: { estilo: 'hilo', colores: ['plata'], arcos: 3, comba: 22 },
        colgantes: [
            { forma: 'rombo', x: 14, hilo: 36, tam: 16, color: 'azul', color2: 'plata' },
            { forma: 'rombo', x: 86, hilo: 42, tam: 16, color: 'azul', color2: 'plata' },
        ],
        marca: { brillo: 'azul', destellos: ['plata'] },
    },
    crearEscena(ctx) {
        return componer([
            crearLluvia(ctx, {
                cantidad: 30,
                formas: ['circulo', 'destello'],
                colores: ['plata', 'azul', 'cielo'],
                tam: [3, 8],
                velocidad: 8,
                vaiven: 12,
                sube: true,
                opacidad: 0.45,
                aditivo: ctx.tono === 'oscuro',
                apartar: true,
            }),
        ]);
    },
});
