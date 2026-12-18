import { computed, reactive, ref } from 'vue';
import { useBloqueo } from '@/composables/useAcceso';
import { api, ErrorApi, mensajeDeError, solicitarCrudo } from '@/lib/api';

type Validador<T> = (datos: T) => string | null;

/**
 * Formulario de acceso (login, recuperar, restablecer):
 * - valida en el navegador con las mismas reglas del servidor ANTES de enviar
 *   (un intento claramente inválido nunca llega al servidor);
 * - envía JSON a las rutas de Fortify con el campo trampa `sitio_web` (honeypot);
 * - traduce 422/429/419/red a mensajes para personas y marca el campo exacto;
 * - bloqueo por intentos con cuenta regresiva (Retry-After).
 */
export function useFormularioAcceso<T extends Record<string, string | boolean>>(opciones: {
    ruta: string;
    datos: T;
    validadores: Partial<Record<keyof T & string, Validador<T>>>;
    etiquetas: Partial<Record<keyof T & string, string>>;
    /** Orden de los campos para enfocar el primero con error. */
    orden: (keyof T & string)[];
}) {
    const datos = reactive({ ...opciones.datos }) as T;
    const errores = reactive<Record<string, string>>({});
    const tocados = reactive<Record<string, boolean>>({});
    const intentado = ref(false);
    const enviando = ref(false);
    const general = ref<string | null>(null);
    const intentos = ref(0);
    const bloqueo = useBloqueo();
    const trampa = ref('');

    function validarCampo(campo: keyof T & string): string | null {
        const v = opciones.validadores[campo]?.(datos) ?? null;

        if (v) {
            errores[campo] = v;
        } else {
            delete errores[campo];
        }

        return v;
    }

    /** Al salir del campo (o al teclear tras un intento) se valida; antes no se regaña. */
    function alSalir(campo: keyof T & string): void {
        tocados[campo] = true;

        if (String(datos[campo]) !== '' || intentado.value) {
            validarCampo(campo);
        }
    }

    function alEscribir(campo: keyof T & string): void {
        general.value = null;

        if (errores[campo] && (tocados[campo] || intentado.value)) {
            validarCampo(campo);
        }
    }

    const primerError = computed(() => opciones.orden.find((c) => errores[c]) ?? null);
    const esValido = (campo: keyof T & string) => computed(() => tocados[campo] === true && !errores[campo] && String(datos[campo]) !== '');

    async function refrescarCsrf(): Promise<void> {
        await solicitarCrudo('GET', '/sanctum/csrf-cookie').catch(() => undefined);
    }

    /** `{ respuesta }` si el servidor aceptó; `null` si no se envió o fue rechazado. */
    async function enviar<R = unknown>(): Promise<{ respuesta: R | null } | null> {
        if (enviando.value || bloqueo.activo.value) {
            return null;
        }

        intentado.value = true;
        general.value = null;
        opciones.orden.forEach((c) => validarCampo(c));

        if (primerError.value) {
            return null;
        }

        enviando.value = true;
        const cuerpo = { ...datos, sitio_web: trampa.value };

        try {
            try {
                return { respuesta: await api.post<R>(opciones.ruta, cuerpo) };
            } catch (e) {
                if (e instanceof ErrorApi && e.estado === 419) {
                    await refrescarCsrf();

                    return { respuesta: await api.post<R>(opciones.ruta, cuerpo) };
                }

                throw e;
            }
        } catch (e) {
            intentos.value++;

            if (e instanceof ErrorApi && e.tipo === 'limite') {
                if (!bloqueo.iniciar(e.reintentarEn ? String(e.reintentarEn) : null)) {
                    general.value = mensajeDeError(e);
                }
            } else if (e instanceof ErrorApi && e.tipo === 'validacion') {
                const crudos = (e.detalles ?? {}) as Record<string, unknown>;

                for (const [campo, mensaje] of Object.entries(e.campos)) {
                    errores[campo] = mensaje;
                    const crudo = crudos[campo];
                    const original = typeof crudo === 'string' ? crudo : Array.isArray(crudo) && typeof crudo[0] === 'string' ? crudo[0] : '';

                    // Fortify reporta el bloqueo por intentos como error de validación con los segundos.
                    if (/(intentos|attempts)/i.test(original) && bloqueo.iniciar(null, original)) {
                        delete errores[campo];
                    }
                }

                if (Object.keys(e.campos).length === 0) {
                    general.value = mensajeDeError(e, opciones.etiquetas as Record<string, string>);
                }
            } else {
                general.value = mensajeDeError(e);
            }

            return null;
        } finally {
            enviando.value = false;
        }
    }

    /** Mensaje visible bajo el botón: el bloqueo (con cuenta regresiva en vivo) tiene prioridad. */
    const aviso = computed(() =>
        bloqueo.activo.value ? `Hiciste muchos intentos. Espera ${bloqueo.texto.value} para volver a intentar.` : general.value,
    );

    return { aviso, datos, errores, trampa, enviando, general, intentos, bloqueo, primerError, alSalir, alEscribir, esValido, enviar };
}
