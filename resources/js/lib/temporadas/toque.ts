/**
 * La decoración nunca le roba un clic a la interfaz (docs/temporadas.md).
 *
 * Lienzo y adorno viven con `pointer-events: none`. Quien quiera reaccionar
 * escucha en window (pasivo, sin preventDefault) y antes pregunta aquí si el
 * punto cae sobre algo que el usuario quería usar.
 */

const INTERACTIVOS = [
    'a[href]',
    'button',
    'input',
    'select',
    'textarea',
    'label',
    'summary',
    'form',
    'iframe',
    '[contenteditable=""]',
    '[contenteditable="true"]',
    '[role="button"]',
    '[role="link"]',
    '[role="tab"]',
    '[role="menuitem"]',
    '[role="option"]',
    '[role="checkbox"]',
    '[role="switch"]',
    '[role="slider"]',
    '[role="dialog"]',
    '[role="alertdialog"]',
    '[tabindex]:not([tabindex="-1"])',
    '[draggable="true"]',
    '.cursor-pointer',
    '[data-sin-temporada]',
].join(',');

/** ¿El punto (px de ventana) cae sobre un control de la interfaz? */
export function hayControlEn(x: number, y: number): boolean {
    const el = document.elementFromPoint(x, y);

    return el === null || el.closest(INTERACTIVOS) !== null;
}

/** El usuario está seleccionando texto: un clic ahí no es para la decoración. */
export function seleccionandoTexto(): boolean {
    const sel = window.getSelection?.();

    return sel !== null && sel !== undefined && !sel.isCollapsed;
}
