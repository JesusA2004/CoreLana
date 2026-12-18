import { componer, crearLluvia, crearRafaga, segunTono } from './comun';
import { definirTemporada } from '@/lib/temporadas/tipos';

/** Fin de Año: destellos champán y, de cuando en cuando, un fuego artificial discreto. */
export default definirTemporada({
    clave: 'fin_de_ano',
    paleta: ['oro', 'plata'],
    adorno: {
        cordon: { estilo: 'cuentas', colores: ['oro', 'plata'], arcos: 3, comba: 32, porArco: 10 },
        colgantes: [
            { forma: 'luna', x: 11, hilo: 44, tam: 22, color: 'plata', color2: 'blanco' },
            { forma: 'estrella', x: 22, hilo: 24, tam: 15, color: 'oro', color2: 'champan' },
            { forma: 'esfera', x: 84, hilo: 30, tam: 17, color: 'champan', color2: 'oro' },
            { forma: 'estrella', x: 93, hilo: 52, tam: 20, color: 'oro', color2: 'champan' },
        ],
        marca: { brillo: 'oro', destellos: ['oro', 'plata'] },
    },
    crearEscena(ctx) {
        const fuego = crearRafaga(ctx, {
            cantidad: 60,
            formas: ['destello', 'circulo'],
            colores: segunTono(ctx, ['oro', 'champan', 'plata'], ['oro', 'oro-profundo', 'plata']),
            tam: [4, 9],
            velocidad: [90, 260],
            gravedad: 90,
            duracion: 3.2,
            aditivo: ctx.tono === 'oscuro',
        });

        return componer(
            [
                crearLluvia(ctx, {
                    cantidad: 46,
                    formas: ['destello', 'circulo', 'circulo'],
                    colores: segunTono(ctx, ['oro', 'champan', 'plata'], ['oro', 'oro-profundo', 'plata']),
                    tam: [3, 8],
                    velocidad: 10,
                    vaiven: 14,
                    sube: true,
                    opacidad: 0.55,
                    aditivo: ctx.tono === 'oscuro',
                    apartar: true,
                }),
                fuego,
            ],
            {
                evento() {
                    fuego.disparar((Math.random() - 0.5) * ctx.ancho * 0.6, ctx.alto * (0.1 + Math.random() * 0.25));
                },
                intervaloEvento: [35, 75],
                alTocar: (x, y) => fuego.disparar(x, y),
            },
        );
    },
});
