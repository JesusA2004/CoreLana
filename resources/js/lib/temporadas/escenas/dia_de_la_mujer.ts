import { componer, crearLluvia } from './comun';
import { definirTemporada } from '@/lib/temporadas/tipos';

/** Día de la Mujer: pétalos lila que caen con calma. */
export default definirTemporada({
    clave: 'dia_de_la_mujer',
    paleta: ['lila', 'morado'],
    adorno: {
        cordon: { estilo: 'hilo', colores: ['lila'], arcos: 3, comba: 28 },
        colgantes: [
            { forma: 'flor', x: 12, hilo: 42, tam: 22, color: 'lila', color2: 'morado' },
            { forma: 'flor', x: 25, hilo: 22, tam: 16, color: 'morado-claro', color2: 'amarillo' },
            { forma: 'flor', x: 86, hilo: 46, tam: 20, color: 'lila', color2: 'morado' },
        ],
        marca: { brillo: 'lila', destellos: ['lila', 'morado-claro'] },
    },
    crearEscena(ctx) {
        const petalos = crearLluvia(ctx, {
            cantidad: 46,
            formas: ['petalo'],
            colores: ['lila', 'morado-claro', 'morado'],
            tam: [9, 15],
            velocidad: 22,
            viento: 8,
            vaiven: 30,
            giro: 1,
            opacidad: 0.6,
            apartar: true,
        });

        return componer([petalos], { evento: () => petalos.rafaga(45), intervaloEvento: [60, 110] });
    },
});
