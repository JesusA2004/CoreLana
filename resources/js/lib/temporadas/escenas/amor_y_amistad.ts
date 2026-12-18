import { componer, crearLluvia } from './comun';
import { definirTemporada } from '@/lib/temporadas/tipos';

/** Amor y Amistad: pocos corazones que suben despacio, nunca saturan. */
export default definirTemporada({
    clave: 'amor_y_amistad',
    paleta: ['rosa', 'rojo'],
    adorno: {
        cordon: { estilo: 'hilo', colores: ['rosa'], arcos: 3, comba: 26 },
        colgantes: [
            { forma: 'corazon', x: 11, hilo: 44, tam: 20, color: 'rojo', color2: 'rosa' },
            { forma: 'corazon', x: 22, hilo: 24, tam: 14, color: 'rosa', color2: 'rojo' },
            { forma: 'corazon', x: 82, hilo: 34, tam: 16, color: 'rosa', color2: 'rojo' },
            { forma: 'corazon', x: 92, hilo: 56, tam: 20, color: 'rojo', color2: 'rosa' },
        ],
        marca: { brillo: 'rosa', destellos: ['rosa', 'rojo-claro'] },
    },
    crearEscena(ctx) {
        const corazones = crearLluvia(ctx, {
            cantidad: 26,
            formas: ['corazon'],
            colores: ['rosa', 'rojo-claro', 'rojo'],
            tam: [9, 18],
            velocidad: 18,
            vaiven: 24,
            sube: true,
            giro: 0.4,
            opacidad: 0.5,
            apartar: true,
        });

        return componer([corazones], { evento: () => corazones.rafaga(30), intervaloEvento: [70, 120] });
    },
});
