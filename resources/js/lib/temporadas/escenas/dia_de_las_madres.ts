import { componer, crearLluvia } from './comun';
import { definirTemporada } from '@/lib/temporadas/tipos';

/** Día de las Madres: pétalos de rosa y algún corazón. */
export default definirTemporada({
    clave: 'dia_de_las_madres',
    paleta: ['rosa', 'rojo-claro'],
    adorno: {
        cordon: { estilo: 'cuentas', colores: ['rosa', 'champan'], arcos: 3, comba: 30, porArco: 9 },
        colgantes: [
            { forma: 'flor', x: 11, hilo: 44, tam: 24, color: 'rosa', color2: 'rojo-claro' },
            { forma: 'corazon', x: 23, hilo: 24, tam: 14, color: 'rojo-claro', color2: 'rosa' },
            { forma: 'flor', x: 87, hilo: 40, tam: 22, color: 'rojo-claro', color2: 'rosa' },
        ],
        marca: { brillo: 'rosa', destellos: ['rosa', 'champan'] },
    },
    crearEscena(ctx) {
        const petalos = crearLluvia(ctx, {
            cantidad: 46,
            formas: ['petalo', 'petalo', 'petalo', 'corazon'],
            colores: ['rosa', 'rojo-claro', 'rosa'],
            tam: [9, 15],
            velocidad: 22,
            viento: 6,
            vaiven: 28,
            giro: 1,
            opacidad: 0.6,
            apartar: true,
        });

        return componer([petalos], { evento: () => petalos.rafaga(40), intervaloEvento: [60, 110] });
    },
});
