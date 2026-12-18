import { componer, crearHalo, crearLluvia } from './comun';
import { definirTemporada } from '@/lib/temporadas/tipos';

/** Día de Reyes: la estrella guía como halo dorado y destellos que ascienden. */
export default definirTemporada({
    clave: 'dia_de_reyes',
    paleta: ['oro', 'morado'],
    adorno: {
        cordon: { estilo: 'cuentas', colores: ['oro', 'morado-claro'], arcos: 3, comba: 30, porArco: 9 },
        colgantes: [
            { forma: 'estrella', x: 14, hilo: 52, tam: 26, color: 'oro', color2: 'champan' },
            { forma: 'esfera', x: 27, hilo: 28, tam: 16, color: 'morado', color2: 'oro' },
            { forma: 'esfera', x: 84, hilo: 40, tam: 18, color: 'morado', color2: 'oro' },
        ],
        marca: { brillo: 'oro', destellos: ['oro', 'morado-claro'] },
    },
    crearEscena(ctx) {
        return componer([
            crearHalo(ctx, { color: 'oro', radio: 260, x: 0.32, y: 0.34, opacidad: 0.22 }),
            crearLluvia(ctx, {
                cantidad: 44,
                formas: ['destello', 'circulo'],
                colores: ['oro', 'morado-claro', 'champan'],
                tam: [4, 10],
                velocidad: 9,
                vaiven: 14,
                sube: true,
                opacidad: 0.55,
                aditivo: ctx.tono === 'oscuro',
                apartar: true,
            }),
        ]);
    },
});
