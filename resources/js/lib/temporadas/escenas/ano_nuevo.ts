import { componer, crearLluvia, crearRafaga, segunTono } from './comun';
import { definirTemporada } from '@/lib/temporadas/tipos';

/**
 * Año Nuevo: un único estallido de confeti dorado al entrar y polvo de oro
 * que asciende muy despacio. Un toque en espacio vacío suelta un destello.
 */
export default definirTemporada({
    clave: 'ano_nuevo',
    paleta: ['oro', 'champan'],
    adorno: {
        cordon: { estilo: 'cuentas', colores: ['oro', 'champan'], arcos: 3, comba: 34, porArco: 11 },
        colgantes: [
            { forma: 'estrella', x: 12, hilo: 46, tam: 22, color: 'oro', color2: 'champan' },
            { forma: 'esfera', x: 24, hilo: 26, tam: 16, color: 'champan', color2: 'oro' },
            { forma: 'estrella', x: 78, hilo: 34, tam: 16, color: 'champan', color2: 'oro' },
            { forma: 'esfera', x: 90, hilo: 54, tam: 20, color: 'oro', color2: 'champan' },
        ],
        marca: { brillo: 'oro', destellos: ['oro', 'champan'] },
    },
    crearEscena(ctx) {
        const polvo = crearLluvia(ctx, {
            cantidad: 60,
            formas: ['circulo', 'destello', 'circulo'],
            colores: segunTono(ctx, ['oro', 'champan'], ['oro', 'oro-profundo']),
            tam: [3, 9],
            velocidad: 10,
            vaiven: 18,
            sube: true,
            opacidad: 0.6,
            aditivo: ctx.tono === 'oscuro',
            apartar: true,
        });
        const estallido = crearRafaga(ctx, {
            cantidad: ctx.intensidad === 'sutil' ? 70 : 150,
            formas: ['confeti', 'confeti', 'destello'],
            colores: segunTono(ctx, ['oro', 'champan', 'plata'], ['oro', 'oro-profundo', 'plata']),
            tam: [7, 13],
            velocidad: [240, 640],
            gravedad: 300,
            duracion: 5.5,
            angulo: Math.PI / 2,
            apertura: 2.3,
        });
        const toque = crearRafaga(ctx, {
            cantidad: 26,
            formas: ['destello', 'confeti'],
            colores: ['oro', 'champan'],
            tam: [5, 10],
            velocidad: [80, 220],
            gravedad: 120,
            duracion: 2.6,
            aditivo: ctx.tono === 'oscuro',
            semilla: 31,
        });
        const salida = window.setTimeout(() => estallido.disparar(0, ctx.alto * 0.02), 700);

        return componer(
            [
                polvo,
                estallido,
                toque,
                { actualizar() {}, redimensionar() {}, destruir: () => window.clearTimeout(salida) },
            ],
            { alTocar: (x, y) => toque.disparar(x, y) },
        );
    },
});
