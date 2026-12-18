import { componer, crearHalo, crearLluvia } from './comun';
import { definirTemporada } from '@/lib/temporadas/tipos';

/**
 * Día de Muertos: pétalos de cempasúchil que caen con el viento, velas que
 * titilan abajo y papel picado con calado real en el adorno.
 */
export default definirTemporada({
    clave: 'dia_de_muertos',
    paleta: ['cempasuchil', 'magenta', 'morado'],
    adorno: {
        cordon: {
            estilo: 'papel_picado',
            colores: ['plata', 'magenta', 'cempasuchil', 'morado', 'turquesa', 'amarillo'],
            arcos: 2,
            comba: 24,
            porArco: 6,
        },
        colgantes: [
            { forma: 'flor', x: 8, hilo: 58, tam: 24, color: 'cempasuchil', color2: 'naranja' },
            { forma: 'flor', x: 94, hilo: 62, tam: 22, color: 'cempasuchil', color2: 'naranja' },
        ],
        marca: { brillo: 'cempasuchil', destellos: ['cempasuchil', 'magenta'] },
    },
    crearEscena(ctx) {
        const petalos = crearLluvia(ctx, {
            cantidad: 54,
            formas: ['petalo', 'petalo', 'petalo', 'circulo'],
            colores: ['cempasuchil', 'naranja', 'amarillo', 'cempasuchil'],
            tam: [10, 17],
            velocidad: 26,
            viento: 12,
            vaiven: 32,
            giro: 1.2,
            opacidad: 0.65,
            apartar: true,
        });
        const velas = [-0.36, -0.08, 0.22, 0.4].map((x, i) =>
            crearHalo(ctx, {
                color: i % 2 === 0 ? 'calido' : 'cempasuchil',
                radio: ctx.movil ? 70 : 110,
                x,
                y: -0.46,
                opacidad: 0.3,
                modo: 'titila',
            }),
        );

        return componer([...velas, petalos], {
            evento: () => petalos.rafaga(70),
            intervaloEvento: [45, 90],
        });
    },
});
