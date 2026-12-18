import { componer, crearLluvia } from './comun';
import { definirTemporada } from '@/lib/temporadas/tipos';

/** Día del Trabajo: destellos jade y oro, sobrios. */
export default definirTemporada({
    clave: 'dia_del_trabajo',
    paleta: ['jade', 'oro'],
    adorno: {
        cordon: { estilo: 'hilo', colores: ['jade'], arcos: 3, comba: 24 },
        colgantes: [
            { forma: 'rombo', x: 13, hilo: 40, tam: 18, color: 'jade', color2: 'oro' },
            { forma: 'estrella', x: 24, hilo: 22, tam: 14, color: 'oro', color2: 'champan' },
            { forma: 'rombo', x: 88, hilo: 44, tam: 18, color: 'jade', color2: 'oro' },
        ],
        marca: { brillo: 'jade', destellos: ['jade', 'oro'] },
    },
    crearEscena(ctx) {
        return componer([
            crearLluvia(ctx, {
                cantidad: 34,
                formas: ['destello', 'circulo'],
                colores: ['jade', 'oro'],
                tam: [4, 9],
                velocidad: 10,
                vaiven: 14,
                sube: true,
                opacidad: 0.5,
                aditivo: ctx.tono === 'oscuro',
                apartar: true,
            }),
        ]);
    },
});
