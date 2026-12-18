import { componer, crearHalo, crearLluvia, crearRafaga, segunTono } from './comun';
import { definirTemporada } from '@/lib/temporadas/tipos';

/**
 * Navidad: nieve suave en dos profundidades (bokeh lejano + copos cercanos
 * que se apartan del puntero), calidez detrás del monograma y, de vez en
 * cuando, una ráfaga de viento. Un toque en espacio vacío suelta escarcha.
 */
export default definirTemporada({
    clave: 'navidad',
    paleta: ['calido', 'pino', 'rojo'],
    adorno: {
        cordon: { estilo: 'focos', colores: ['pino-oscuro', 'calido', 'oro', 'rojo-claro', 'calido'], arcos: 3, comba: 36, porArco: 7 },
        colgantes: [
            { forma: 'estrella', x: 9, hilo: 50, tam: 24, color: 'oro', color2: 'champan' },
            { forma: 'esfera', x: 18, hilo: 30, tam: 18, color: 'rojo', color2: 'vino' },
            { forma: 'campana', x: 27, hilo: 16, tam: 16, color: 'oro', color2: 'champan' },
            { forma: 'copo', x: 74, hilo: 24, tam: 16, color: 'plata', color2: 'blanco' },
            { forma: 'esfera', x: 83, hilo: 46, tam: 20, color: 'vino', color2: 'rojo' },
            { forma: 'esfera', x: 92, hilo: 28, tam: 15, color: 'oro', color2: 'champan' },
        ],
        marca: { brillo: 'calido', destellos: ['nieve', 'oro'] },
    },
    crearEscena(ctx) {
        const blancos = segunTono(ctx, ['nieve', 'blanco'], ['escarcha', 'plata']);
        const lejana = crearLluvia(ctx, {
            cantidad: ctx.calidad === 'baja' ? 90 : 170,
            formas: ['circulo'],
            colores: blancos,
            tam: [2, 6],
            velocidad: 20,
            viento: 4,
            vaiven: 16,
            opacidad: 0.55,
            semilla: 3,
        });
        const cercana = crearLluvia(ctx, {
            cantidad: 34,
            formas: ['copo', 'copo', 'circulo'],
            colores: blancos,
            tam: [11, 20],
            velocidad: 36,
            viento: 6,
            vaiven: 26,
            giro: 0.6,
            opacidad: 0.7,
            apartar: true,
            semilla: 5,
        });
        const escarcha = crearRafaga(ctx, {
            cantidad: 24,
            formas: ['destello', 'copo'],
            colores: segunTono(ctx, ['nieve', 'oro'], ['escarcha', 'oro']),
            tam: [5, 11],
            velocidad: [70, 200],
            gravedad: 60,
            duracion: 2.8,
            aditivo: ctx.tono === 'oscuro',
        });

        return componer(
            [
                crearHalo(ctx, { color: 'calido', radio: ctx.movil ? 220 : 380, x: -0.28, y: 0.3, opacidad: 0.2 }),
                lejana,
                cercana,
                escarcha,
            ],
            {
                evento() {
                    const fuerza = (Math.random() > 0.5 ? 1 : -1) * (40 + Math.random() * 30);
                    lejana.rafaga(fuerza);
                    cercana.rafaga(fuerza * 1.4);
                },
                intervaloEvento: [45, 90],
                alTocar: (x, y) => escarcha.disparar(x, y),
            },
        );
    },
});
