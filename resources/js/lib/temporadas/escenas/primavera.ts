import { componer, crearLluvia } from './comun';
import { definirTemporada } from '@/lib/temporadas/tipos';

/** Primavera: pétalos rosa y amarillo con brisa ligera. */
export default definirTemporada({
    clave: 'primavera',
    paleta: ['rosa', 'jade'],
    adorno: {
        cordon: { estilo: 'cuentas', colores: ['jade', 'rosa'], arcos: 3, comba: 28, porArco: 8 },
        colgantes: [
            { forma: 'flor', x: 10, hilo: 40, tam: 22, color: 'rosa', color2: 'amarillo' },
            { forma: 'flor', x: 22, hilo: 20, tam: 15, color: 'amarillo', color2: 'naranja' },
            { forma: 'flor', x: 80, hilo: 30, tam: 16, color: 'lila', color2: 'amarillo' },
            { forma: 'flor', x: 91, hilo: 50, tam: 22, color: 'rosa', color2: 'amarillo' },
        ],
        marca: { brillo: 'rosa', destellos: ['rosa', 'amarillo'] },
    },
    crearEscena(ctx) {
        const petalos = crearLluvia(ctx, {
            cantidad: 52,
            formas: ['petalo', 'petalo', 'circulo'],
            colores: ['rosa', 'amarillo', 'lila'],
            tam: [8, 14],
            velocidad: 24,
            viento: 14,
            vaiven: 30,
            giro: 1.1,
            opacidad: 0.6,
            apartar: true,
        });

        return componer([petalos], { evento: () => petalos.rafaga(55), intervaloEvento: [50, 100] });
    },
});
