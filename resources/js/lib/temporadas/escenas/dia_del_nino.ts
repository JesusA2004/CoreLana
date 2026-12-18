import { componer, crearLluvia } from './comun';
import { definirTemporada } from '@/lib/temporadas/tipos';

/** Día del Niño: confeti de colores muy ligero y burbujas que suben. */
export default definirTemporada({
    clave: 'dia_del_nino',
    paleta: ['amarillo', 'cielo'],
    adorno: {
        cordon: { estilo: 'banderines', colores: ['plata', 'rojo-claro', 'amarillo', 'cielo', 'jade'], arcos: 3, comba: 26, porArco: 7 },
        colgantes: [
            { forma: 'estrella', x: 14, hilo: 38, tam: 20, color: 'amarillo', color2: 'naranja' },
            { forma: 'esfera', x: 86, hilo: 44, tam: 18, color: 'cielo', color2: 'blanco' },
        ],
        marca: { brillo: 'amarillo', destellos: ['amarillo', 'cielo', 'rojo-claro'] },
    },
    crearEscena(ctx) {
        return componer([
            crearLluvia(ctx, {
                cantidad: 34,
                formas: ['confeti', 'circulo'],
                colores: ['rojo-claro', 'amarillo', 'cielo', 'jade'],
                tam: [6, 11],
                velocidad: 26,
                vaiven: 24,
                giro: 1.4,
                opacidad: 0.55,
            }),
            crearLluvia(ctx, {
                cantidad: 18,
                formas: ['burbuja'],
                colores: ['cielo', 'blanco'],
                tam: [12, 26],
                velocidad: 16,
                vaiven: 18,
                sube: true,
                opacidad: 0.5,
                apartar: true,
                semilla: 19,
            }),
        ]);
    },
});
