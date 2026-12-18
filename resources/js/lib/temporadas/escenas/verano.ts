import { componer, crearHalo, crearLluvia } from './comun';
import { definirTemporada } from '@/lib/temporadas/tipos';

/** Verano: sol cálido en la esquina y burbujas turquesa. */
export default definirTemporada({
    clave: 'verano',
    paleta: ['amarillo', 'turquesa'],
    adorno: {
        cordon: { estilo: 'banderines', colores: ['plata', 'turquesa', 'amarillo', 'naranja'], arcos: 3, comba: 24, porArco: 7 },
        colgantes: [
            { forma: 'esfera', x: 86, hilo: 40, tam: 18, color: 'turquesa', color2: 'blanco' },
        ],
        marca: { brillo: 'amarillo', destellos: ['amarillo', 'turquesa'] },
    },
    crearEscena(ctx) {
        return componer([
            crearHalo(ctx, { color: 'amarillo', radio: 360, x: 0.42, y: 0.42, opacidad: 0.26 }),
            crearLluvia(ctx, {
                cantidad: 22,
                formas: ['burbuja'],
                colores: ['turquesa', 'cielo', 'blanco'],
                tam: [12, 28],
                velocidad: 14,
                vaiven: 20,
                sube: true,
                opacidad: 0.45,
                apartar: true,
            }),
        ]);
    },
});
