import { onMounted, onUnmounted } from 'vue';
import type { Ref } from 'vue';

/**
 * Escribe la posición del puntero relativa al elemento como variables CSS `--px` y `--py`
 * (de -0.5 a 0.5) sin provocar renders de Vue. Solo con puntero fino y sin movimiento reducido.
 * Idea tomada de Dasti (usePointerVars).
 */
export function useVariablesPuntero(objetivo: Ref<HTMLElement | null | undefined>): void {
    let cuadro = 0;
    let nx = 0;
    let ny = 0;
    let activo = false;

    const aplicar = () => {
        cuadro = 0;
        objetivo.value?.style.setProperty('--px', nx.toFixed(4));
        objetivo.value?.style.setProperty('--py', ny.toFixed(4));
    };

    const mover = (e: PointerEvent) => {
        const el = objetivo.value;

        if (e.pointerType !== 'mouse' || !el) {
            return;
        }

        const r = el.getBoundingClientRect();
        nx = (e.clientX - r.left) / r.width - 0.5;
        ny = (e.clientY - r.top) / r.height - 0.5;
        cuadro ||= requestAnimationFrame(aplicar);
    };

    const salir = () => {
        nx = 0;
        ny = 0;
        cuadro ||= requestAnimationFrame(aplicar);
    };

    onMounted(() => {
        const el = objetivo.value;

        if (!el || !window.matchMedia?.('(pointer: fine)').matches || window.matchMedia?.('(prefers-reduced-motion: reduce)').matches) {
            return;
        }

        activo = true;
        el.addEventListener('pointermove', mover, { passive: true });
        el.addEventListener('pointerleave', salir, { passive: true });
    });

    onUnmounted(() => {
        if (cuadro) {
            cancelAnimationFrame(cuadro);
        }

        if (activo && objetivo.value) {
            objetivo.value.removeEventListener('pointermove', mover);
            objetivo.value.removeEventListener('pointerleave', salir);
        }
    });
}
