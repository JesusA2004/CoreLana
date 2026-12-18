import { componer, crearListones, crearLluvia, segunTono } from './comun';
import { definirTemporada } from '@/lib/temporadas/tipos';

/** Fiestas Patrias: listones tricolor que ondean y confeti verde, blanco y rojo. */
export default definirTemporada({
    clave: 'fiestas_patrias',
    paleta: ['verde', 'rojo'],
    adorno: {
        cordon: { estilo: 'papel_picado', colores: ['plata', 'verde', 'plata', 'rojo'], arcos: 2, comba: 22, porArco: 6 },
        colgantes: [],
        marca: { brillo: 'verde', destellos: ['verde', 'blanco', 'rojo'] },
    },
    crearEscena(ctx) {
        const confeti = crearLluvia(ctx, {
            cantidad: 26,
            formas: ['confeti'],
            colores: segunTono(ctx, ['verde', 'blanco', 'rojo'], ['verde', 'plata', 'rojo']),
            tam: [6, 10],
            velocidad: 28,
            vaiven: 26,
            giro: 1.5,
            opacidad: 0.55,
        });

        return componer(
            [
                crearListones(ctx, {
                    colores: segunTono(ctx, ['verde', 'blanco', 'rojo'], ['verde', 'plata', 'rojo']),
                    grosor: ctx.movil ? 12 : 18,
                    amplitud: ctx.movil ? 18 : 34,
                    opacidad: ctx.intensidad === 'sutil' ? 0.3 : 0.5,
                    alturas: [-0.22, -0.3, -0.38],
                }),
                confeti,
            ],
            { evento: () => confeti.rafaga(50), intervaloEvento: [60, 110] },
        );
    },
});
