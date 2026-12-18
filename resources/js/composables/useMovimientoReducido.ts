import { usePreferredReducedMotion } from '@vueuse/core';
import { computed, ref } from 'vue';
import type { ComputedRef, Ref } from 'vue';

/**
 * Movimiento reducido (docs/diseno-ui.md §3.4): preferencia del sistema O preferencia del usuario
 * guardada en este navegador. Con "reducido" se marca <html data-movimiento="reducido"> (los tokens
 * de duración pasan a 0 en app.css) y la clase `sin-animaciones` (la usan las temporadas).
 */
export type PreferenciaMovimiento = 'sistema' | 'reducido';

const CLAVE = 'corelana.movimiento';
const preferencia = ref<PreferenciaMovimiento>('sistema');

export function leerPreferenciaMovimiento(): PreferenciaMovimiento {
    if (typeof localStorage === 'undefined') {
        return 'sistema';
    }

    return localStorage.getItem(CLAVE) === 'reducido' ? 'reducido' : 'sistema';
}

export function aplicarMovimiento(valor: PreferenciaMovimiento): void {
    if (typeof document === 'undefined') {
        return;
    }

    const raiz = document.documentElement;

    if (valor === 'reducido') {
        raiz.dataset.movimiento = 'reducido';
        raiz.classList.add('sin-animaciones');
    } else {
        delete raiz.dataset.movimiento;
        raiz.classList.remove('sin-animaciones');
    }
}

export function inicializarMovimiento(): void {
    preferencia.value = leerPreferenciaMovimiento();
    aplicarMovimiento(preferencia.value);
}

export function useMovimientoReducido(): {
    preferencia: Ref<PreferenciaMovimiento>;
    reducido: ComputedRef<boolean>;
    cambiar: (valor: PreferenciaMovimiento) => void;
} {
    const sistema = usePreferredReducedMotion();

    function cambiar(valor: PreferenciaMovimiento): void {
        preferencia.value = valor;
        localStorage.setItem(CLAVE, valor);
        aplicarMovimiento(valor);
    }

    return {
        preferencia,
        reducido: computed(() => preferencia.value === 'reducido' || sistema.value === 'reduce'),
        cambiar,
    };
}
