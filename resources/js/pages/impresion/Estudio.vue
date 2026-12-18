<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { onKeyStroke } from '@vueuse/core';
import { computed, onBeforeUnmount, ref, shallowRef, watch } from 'vue';
import { toast } from 'vue-sonner';
import {
    ArrowLeft,
    Archive,
    Bluetooth,
    Braces,
    Download,
    FileImage,
    History,
    ImagePlus,
    Loader2,
    Minus,
    Plus,
    Printer,
    Redo2,
    Rocket,
    Save,
    ScrollText,
    Trash2,
    Undo2,
} from '@lucide/vue';
import DialogoConfirmar from '@/components/nucleo/DialogoConfirmar.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import PanelDetalle from '@/components/nucleo/PanelDetalle.vue';
import CapasBloques from '@/components/impresion/CapasBloques.vue';
import DialogoSubirRecurso from '@/components/impresion/DialogoSubirRecurso.vue';
import InspectorBloque from '@/components/impresion/InspectorBloque.vue';
import LienzoTicket from '@/components/impresion/LienzoTicket.vue';
import MiniaturaRaster from '@/components/impresion/MiniaturaRaster.vue';
import {
    bluetoothDisponible,
    descargarBytes,
    descargarCanvas,
    imprimirPorBluetooth,
} from '@/components/impresion/bluetooth';
import {
    BLOQUES,
    clonar,
    duplicarBloque,
    erroresPorBloque,
    Historial,
    insertarDespues,
    leerErroresDiseno,
    moverA,
    nuevoBloque,
    recursosCitados,
} from '@/components/impresion/estudio';
import { Button } from '@/components/ui/button';
import { usePermisos } from '@/composables/usePuede';
import { ErrorApi, mensajeDeError } from '@/lib/api';
import { etiquetaComprobante, impresionApi } from '@/lib/api/impresion';
import type {
    CatalogoEstudio,
    EntradaBitacora,
    PlantillaTicket,
    RecursoTicket,
    VersionPlantilla,
} from '@/lib/api/impresion';
import {
    datosEjemplo,
    mapaBitsDesdePbmBase64,
    renderizarTicket,
} from '@/lib/ticket';
import type {
    Bloque,
    DatosTicket,
    DisenoTicket,
    MapaBits,
    ResultadoRender,
    TipoBloque,
} from '@/lib/ticket';
import { dibujarEnCanvas } from '@/lib/ticket/canvas';
import type { RolEstado } from '@/lib/estados';

const props = defineProps<{ plantilla: string }>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Configuración', href: '/impresion/plantillas' },
            { title: 'Tickets', href: '/impresion/plantillas' },
            { title: 'Estudio', href: '#' },
        ],
    },
});

const { puede } = usePermisos();
const puedeEditar = computed(() => puede('impresion.plantilla.editar'));
const puedePublicar = computed(() => puede('impresion.plantilla.publicar'));
const puedeRestaurar = computed(() => puede('impresion.plantilla.restaurar'));
const puedeArchivar = computed(() => puede('impresion.plantilla.archivar'));
const puedeSubir = computed(() => puede('impresion.recurso.subir'));
const puedeEliminarRecurso = computed(() =>
    puede('impresion.recurso.eliminar'),
);
const puedeBitacora = computed(() => puede('impresion.bitacora.ver'));
const puedeVistaPrevia = computed(() => puede('impresion.vista_previa.ver'));

// ---- Estado ------------------------------------------------------------------------
const plantilla = shallowRef<PlantillaTicket | null>(null);
const diseno = ref<DisenoTicket | null>(null);
const nombre = ref('');
const catalogo = shallowRef<CatalogoEstudio | null>(null);
const recursos = ref<RecursoTicket[]>([]);
const rasters = ref<Record<string, MapaBits>>({});
const datos = shallowRef<DatosTicket>(datosEjemplo());
const escenario = ref('pago');
const reimpresion = ref(false);
const zoom = ref(1);
const seleccionado = ref<string | null>(null);
const erroresServidor = ref<Record<string, string[]>>({});
const errorCarga = shallowRef<unknown>(null);
const cargando = ref(true);
const guardando = ref(false);
const guardadoHash = ref('');
const resultado = shallowRef<ResultadoRender | null>(null);
const errorMotor = ref<string | null>(null);
const arrastrando = ref<TipoBloque | null>(null);
const lienzo = ref<InstanceType<typeof LienzoTicket> | null>(null);
const historial = new Historial();
const versionHistorial = ref(0);
const anuncio = ref('');

const editable = computed(
    () => puedeEditar.value && plantilla.value?.estado !== 'archivada',
);
const sucio = computed(
    () =>
        diseno.value !== null &&
        (JSON.stringify(diseno.value) !== guardadoHash.value ||
            nombre.value !== plantilla.value?.nombre),
);
const bloqueSel = computed(
    () =>
        diseno.value?.bloques.find((b) => b.id === seleccionado.value) ?? null,
);
const indiceSel = computed(
    () =>
        diseno.value?.bloques.findIndex((b) => b.id === seleccionado.value) ??
        -1,
);
const conErrores = computed(() => new Set(Object.keys(erroresServidor.value)));
const visibles = computed(
    () => new Set(resultado.value?.operaciones.map((o) => o.bloque) ?? []),
);
const ocultos = computed(
    () =>
        new Set(
            (diseno.value?.bloques ?? [])
                .filter((b) => !visibles.value.has(b.id))
                .map((b) => b.id),
        ),
);
const logos = computed(() =>
    recursos.value.filter(
        (r) =>
            r.tipo === 'logo' && r.ancho_papel === plantilla.value?.ancho_papel,
    ),
);
const fondos = computed(() =>
    recursos.value.filter(
        (r) =>
            r.tipo === 'fondo' &&
            r.ancho_papel === plantilla.value?.ancho_papel,
    ),
);
const hayErrores = computed(
    () => conErrores.value.size > 0 || errorMotor.value !== null,
);
const puedeDeshacer = computed(() => {
    void versionHistorial.value;

    return historial.puedeDeshacer;
});
const puedeRehacer = computed(() => {
    void versionHistorial.value;

    return historial.puedeRehacer;
});

/** Diseño que se pinta: omite imágenes/fondo cuyo raster aún no llega (o sin elegir). */
const disenoRender = computed<DisenoTicket | null>(() => {
    const d = diseno.value;

    if (!d) {
        return null;
    }

    return {
        ...d,
        fondo: d.fondo && rasters.value[d.fondo.recurso] ? d.fondo : undefined,
        bloques: d.bloques.filter(
            (b) => b.tipo !== 'imagen' || Boolean(rasters.value[b.recurso]),
        ),
    };
});

const ESTADOS: Record<string, { rol: RolEstado; etiqueta: string }> = {
    borrador: { rol: 'pendiente', etiqueta: 'Borrador' },
    publicada: { rol: 'positivo', etiqueta: 'Publicada' },
    archivada: { rol: 'neutro', etiqueta: 'Archivada' },
};

// ---- Carga -------------------------------------------------------------------------
async function cargar(): Promise<void> {
    cargando.value = true;
    errorCarga.value = null;

    try {
        const [p, c, r] = await Promise.all([
            impresionApi.plantilla(props.plantilla),
            impresionApi.variables(),
            impresionApi.recursos(),
        ]);
        plantilla.value = p.data;
        catalogo.value = c.data;
        recursos.value = r.data;
        nombre.value = p.data.nombre;
        diseno.value = clonar(
            p.data.diseno ?? {
                version: 1,
                ancho_papel: p.data.ancho_papel,
                bloques: [],
            },
        );
        guardadoHash.value = JSON.stringify(diseno.value);
        historial.reiniciar(diseno.value);
        versionHistorial.value++;
        seleccionado.value = diseno.value.bloques[0]?.id ?? null;
        await cargarDatos();
    } catch (e) {
        errorCarga.value = e;
    } finally {
        cargando.value = false;
    }
}

async function cargarDatos(): Promise<void> {
    if (!puedeVistaPrevia.value) {
        datos.value = datosEjemplo(escenario.value);

        return;
    }

    try {
        const v = (
            await impresionApi.vistaPrevia(props.plantilla, {
                escenario: escenario.value,
                reimpresion: reimpresion.value,
            })
        ).data;
        datos.value = v.datos;

        for (const [uuid, r] of Object.entries(v.recursos ?? {})) {
            rasters.value[uuid] = mapaBitsDesdePbmBase64(r.pbm_base64);
        }
    } catch {
        // El borrador guardado puede no ser válido todavía: datos de ejemplo del catálogo.
        const base = datosEjemplo(escenario.value);
        datos.value = reimpresion.value
            ? { ...base, reimpresion: { numero: 1 } }
            : base;
    }
}

watch([escenario, reimpresion], () => void cargarDatos());

const pidiendo = new Set<string>();

watch(
    () => (diseno.value ? recursosCitados(diseno.value) : []),
    async (uuids) => {
        for (const uuid of uuids) {
            if (
                rasters.value[uuid] ||
                pidiendo.has(uuid) ||
                !puedeVistaPrevia.value
            ) {
                continue;
            }

            pidiendo.add(uuid);

            try {
                const r = (await impresionApi.recurso(uuid)).data;

                if (r.pbm_base64) {
                    rasters.value[uuid] = mapaBitsDesdePbmBase64(r.pbm_base64);
                }
            } catch {
                // El inspector marca la imagen sin raster; el backend la valida al guardar.
            } finally {
                pidiendo.delete(uuid);
            }
        }
    },
    { immediate: true },
);

void cargar();

// ---- Edición -----------------------------------------------------------------------
function aplicar(nuevo: DisenoTicket, mensaje?: string): void {
    diseno.value = nuevo;
    historial.registrar(nuevo);
    versionHistorial.value++;

    if (mensaje) {
        anuncio.value = mensaje;
    }
}

function cambiarBloques(bloques: Bloque[], mensaje?: string): void {
    if (diseno.value) {
        aplicar({ ...diseno.value, bloques }, mensaje);
    }
}

function agregar(tipo: TipoBloque, indice?: number): void {
    if (!diseno.value || !editable.value) {
        return;
    }

    const bloque = nuevoBloque(
        tipo,
        diseno.value.bloques.map((b) => b.id),
        tipo === 'imagen' ? logos.value[0]?.uuid : undefined,
    );
    const bloques =
        indice === undefined
            ? insertarDespues(
                  diseno.value.bloques,
                  indiceSel.value >= 0 ? indiceSel.value : null,
                  bloque,
              )
            : [
                  ...diseno.value.bloques.slice(0, indice),
                  bloque,
                  ...diseno.value.bloques.slice(indice),
              ];
    cambiarBloques(
        bloques,
        `Se agregó ${BLOQUES.find((b) => b.tipo === tipo)?.nombre ?? tipo}`,
    );
    seleccionado.value = bloque.id;
}

function actualizarBloque(b: Bloque): void {
    if (!diseno.value) {
        return;
    }

    cambiarBloques(
        diseno.value.bloques.map((x) => (x.id === seleccionado.value ? b : x)),
    );
    delete erroresServidor.value[b.id];
}

function mover(desde: number, hasta: number): void {
    if (diseno.value && editable.value) {
        cambiarBloques(
            moverA(diseno.value.bloques, desde, hasta),
            `Bloque movido a la posición ${hasta + 1}`,
        );
    }
}

function duplicar(id: string): void {
    if (!diseno.value || !editable.value) {
        return;
    }

    const i = diseno.value.bloques.findIndex((b) => b.id === id);
    const bloques = duplicarBloque(diseno.value.bloques, i);
    cambiarBloques(bloques, 'Bloque duplicado');
    seleccionado.value = bloques[i + 1]?.id ?? id;
}

function eliminar(id: string): void {
    if (!diseno.value || !editable.value) {
        return;
    }

    const i = diseno.value.bloques.findIndex((b) => b.id === id);
    const bloques = diseno.value.bloques.filter((b) => b.id !== id);
    cambiarBloques(bloques, 'Bloque eliminado');
    seleccionado.value = bloques[Math.min(i, bloques.length - 1)]?.id ?? null;
}

function deshacer(): void {
    const d = historial.deshacer();

    if (d) {
        diseno.value = d;
        versionHistorial.value++;
        anuncio.value = 'Cambio deshecho';
    }
}

function rehacer(): void {
    const d = historial.rehacer();

    if (d) {
        diseno.value = d;
        versionHistorial.value++;
        anuncio.value = 'Cambio rehecho';
    }
}

function lienzoProp(parcial: Partial<DisenoTicket>): void {
    if (diseno.value) {
        aplicar({ ...diseno.value, ...parcial });
    }
}

function margen(lado: 'izquierdo' | 'derecho', texto: string): void {
    const n = Math.max(0, Math.min(96, Math.round(Number(texto)) || 0));
    lienzoProp({ margen: { ...diseno.value?.margen, [lado]: n } });
}

function fondo(uuid: string, posicion?: 'arriba' | 'centro' | 'mosaico'): void {
    lienzoProp({
        fondo: uuid
            ? {
                  recurso: uuid,
                  posicion:
                      posicion ?? diseno.value?.fondo?.posicion ?? 'centro',
              }
            : undefined,
    });
}

// ---- Teclado -----------------------------------------------------------------------
function enCampo(e: KeyboardEvent): boolean {
    const t = e.target as HTMLElement | null;

    return (
        !!t &&
        (t.isContentEditable ||
            ['INPUT', 'TEXTAREA', 'SELECT'].includes(t.tagName))
    );
}

onKeyStroke((e) => {
    if (!diseno.value) {
        return;
    }

    const ctrl = e.ctrlKey || e.metaKey;

    if (ctrl && e.key.toLowerCase() === 's') {
        e.preventDefault();
        void guardar();

        return;
    }

    if (enCampo(e)) {
        return;
    }

    const bloques = diseno.value.bloques;
    const i = indiceSel.value;

    if (ctrl && e.key.toLowerCase() === 'z') {
        e.preventDefault();

        if (e.shiftKey) {
            rehacer();
        } else {
            deshacer();
        }
    } else if (ctrl && e.key.toLowerCase() === 'y') {
        e.preventDefault();
        rehacer();
    } else if (ctrl && e.key.toLowerCase() === 'd' && seleccionado.value) {
        e.preventDefault();
        duplicar(seleccionado.value);
    } else if ((e.key === 'Delete' || e.key === 'Supr') && seleccionado.value) {
        e.preventDefault();
        eliminar(seleccionado.value);
    } else if (e.key === 'ArrowUp' || e.key === 'ArrowDown') {
        const delta = e.key === 'ArrowUp' ? -1 : 1;

        if (e.altKey && i >= 0) {
            e.preventDefault();
            mover(i, i + delta);
        } else if (!e.altKey && bloques.length) {
            e.preventDefault();
            seleccionado.value =
                bloques[Math.max(0, Math.min(bloques.length - 1, i + delta))]
                    ?.id ?? null;
        }
    }
});

// ---- Guardar / publicar ------------------------------------------------------------
function tratarErrorDiseno(e: unknown): void {
    if (
        e instanceof ErrorApi &&
        e.codigo === 'diseno_invalido' &&
        diseno.value
    ) {
        const errores = leerErroresDiseno(e.detalles);
        erroresServidor.value = erroresPorBloque(errores, diseno.value);
        const primero = Object.keys(erroresServidor.value).find(
            (k) => k !== 'diseno',
        );

        if (primero) {
            seleccionado.value = primero;
        }

        toast.error(
            `Hay ${errores.length === 1 ? 'un dato' : `${errores.length} datos`} por corregir en el diseño.`,
        );

        return;
    }

    toast.error(mensajeDeError(e));
}

async function guardar(): Promise<boolean> {
    if (
        !diseno.value ||
        !plantilla.value ||
        guardando.value ||
        !editable.value
    ) {
        return false;
    }

    if (!nombre.value.trim()) {
        toast.error('Falta el nombre de la plantilla.');

        return false;
    }

    guardando.value = true;

    try {
        const r = (
            await impresionApi.guardar(plantilla.value.uuid, {
                nombre: nombre.value.trim(),
                diseno: diseno.value,
            })
        ).data;
        plantilla.value = r;
        guardadoHash.value = JSON.stringify(diseno.value);
        erroresServidor.value = {};
        toast.success('Borrador guardado.');

        return true;
    } catch (e) {
        tratarErrorDiseno(e);

        return false;
    } finally {
        guardando.value = false;
    }
}

const dialogoPublicar = ref(false);
const programar = ref(false);
const vigenteDesde = ref('');
const publicando = ref(false);
const errorPublicar = shallowRef<unknown>(null);

function abrirPublicar(): void {
    programar.value = false;
    vigenteDesde.value = '';
    errorPublicar.value = null;
    dialogoPublicar.value = true;
}

async function publicar(): Promise<void> {
    if (!plantilla.value || publicando.value) {
        return;
    }

    if (programar.value && !vigenteDesde.value) {
        errorPublicar.value = null;
        toast.error('Falta la fecha y hora desde la que se imprime.');

        return;
    }

    publicando.value = true;
    errorPublicar.value = null;

    try {
        if (sucio.value && !(await guardar())) {
            dialogoPublicar.value = false;

            return;
        }

        const fecha = programar.value
            ? new Date(vigenteDesde.value).toISOString()
            : null;
        const v = (await impresionApi.publicar(plantilla.value.uuid, fecha))
            .data;
        plantilla.value = (
            await impresionApi.plantilla(plantilla.value.uuid)
        ).data;
        dialogoPublicar.value = false;
        toast.success(`Versión ${v.version} publicada.`, {
            description: fecha
                ? 'Se imprimirá desde la fecha elegida.'
                : 'Ya es la que imprimen los gestores.',
        });
        void recargarVersiones();
    } catch (e) {
        if (e instanceof ErrorApi && e.codigo === 'diseno_invalido') {
            dialogoPublicar.value = false;
            tratarErrorDiseno(e);
        } else {
            errorPublicar.value = e;
        }
    } finally {
        publicando.value = false;
    }
}

// ---- Versiones / bitácora / archivar -------------------------------------------------
const panelVersiones = ref(false);
const versiones = ref<VersionPlantilla[]>([]);
const cargandoVersiones = ref(false);
const versionPrevia = ref<VersionPlantilla | null>(null);
const canvasVersion = ref<HTMLCanvasElement | null>(null);
const aRestaurar = ref<VersionPlantilla | null>(null);
const restaurando = ref(false);

async function recargarVersiones(): Promise<void> {
    if (!plantilla.value) {
        return;
    }

    cargandoVersiones.value = true;

    try {
        versiones.value = (
            await impresionApi.versiones(plantilla.value.uuid, true)
        ).data;
    } catch (e) {
        toast.error(mensajeDeError(e));
    } finally {
        cargandoVersiones.value = false;
    }
}

watch(panelVersiones, (v) => v && void recargarVersiones());

watch([versionPrevia, canvasVersion], () => {
    const v = versionPrevia.value;

    if (!v?.diseno || !canvasVersion.value) {
        return;
    }

    try {
        const r = renderizarTicket(
            {
                ...v.diseno,
                bloques: v.diseno.bloques.filter(
                    (b) => b.tipo !== 'imagen' || rasters.value[b.recurso],
                ),
            },
            datos.value,
            { recursos: rasters.value },
        );
        dibujarEnCanvas(canvasVersion.value, r.mapaBits, {
            tinta: '#141414',
            papel: '#fdfdfb',
        });
    } catch {
        // Vista previa opcional.
    }
});

async function restaurar(): Promise<void> {
    if (!plantilla.value || !aRestaurar.value || restaurando.value) {
        return;
    }

    restaurando.value = true;

    try {
        const v = (
            await impresionApi.restaurar(
                plantilla.value.uuid,
                aRestaurar.value.version,
            )
        ).data;
        toast.success(
            `Se publicó la versión ${v.version} con el diseño de la versión ${aRestaurar.value.version}.`,
        );
        aRestaurar.value = null;
        await cargar();
        await recargarVersiones();
    } catch (e) {
        toast.error(mensajeDeError(e));
    } finally {
        restaurando.value = false;
    }
}

const panelBitacora = ref(false);
const bitacora = ref<EntradaBitacora[]>([]);
const cargandoBitacora = ref(false);

watch(panelBitacora, async (v) => {
    if (!v || !plantilla.value) {
        return;
    }

    cargandoBitacora.value = true;

    try {
        bitacora.value = (
            await impresionApi.bitacora(plantilla.value.uuid)
        ).data;
    } catch (e) {
        toast.error(mensajeDeError(e));
    } finally {
        cargandoBitacora.value = false;
    }
});

const ACCIONES: Record<string, string> = {
    'impresion.plantilla.creada': 'Creó la plantilla',
    'impresion.plantilla.editada': 'Editó el borrador',
    'impresion.plantilla.publicada': 'Publicó una versión',
    'impresion.plantilla.restaurada': 'Volvió a una versión anterior',
    'impresion.plantilla.archivada': 'Archivó la plantilla',
};

const dialogoArchivar = ref(false);
const archivando = ref(false);

async function archivar(): Promise<void> {
    if (!plantilla.value || archivando.value) {
        return;
    }

    archivando.value = true;

    try {
        plantilla.value = (
            await impresionApi.archivar(plantilla.value.uuid)
        ).data;
        dialogoArchivar.value = false;
        toast.success('Plantilla archivada. Ya no se imprime.');
    } catch (e) {
        toast.error(mensajeDeError(e));
    } finally {
        archivando.value = false;
    }
}

// ---- Recursos ----------------------------------------------------------------------
const dialogoSubir = ref(false);
const aEliminar = ref<RecursoTicket | null>(null);

function subido(r: RecursoTicket, mapa: MapaBits | null): void {
    recursos.value = [r, ...recursos.value];

    if (mapa) {
        rasters.value[r.uuid] = mapa;
    }
}

async function eliminarRecurso(): Promise<void> {
    const r = aEliminar.value;

    if (!r) {
        return;
    }

    try {
        await impresionApi.eliminarRecurso(r.uuid);
        recursos.value = recursos.value.filter((x) => x.uuid !== r.uuid);
        toast.success(`${r.nombre} ya no se puede usar en diseños nuevos.`);
    } catch (e) {
        toast.error(mensajeDeError(e));
    } finally {
        aEliminar.value = null;
    }
}

// ---- Impresión de prueba ------------------------------------------------------------
const imprimiendo = ref(false);
const conBluetooth = bluetoothDisponible();

async function imprimirPrueba(): Promise<void> {
    if (!resultado.value || imprimiendo.value) {
        return;
    }

    imprimiendo.value = true;

    try {
        const nombreImpresora = await imprimirPorBluetooth(
            resultado.value.escpos,
        );
        toast.success(`Ticket enviado a ${nombreImpresora}.`);
    } catch (e) {
        if (e instanceof DOMException && e.name === 'NotFoundError') {
            return;
        }

        toast.error(
            e instanceof Error && /[áéíóúñ]/i.test(e.message)
                ? e.message
                : 'No pudimos imprimir. Revisa que la impresora esté encendida y cerca.',
        );
    } finally {
        imprimiendo.value = false;
    }
}

function alResultado(r: ResultadoRender | null, error: string | null): void {
    resultado.value = r;
    errorMotor.value = error;
}

const archivoBase = computed(
    () =>
        `ticket-${plantilla.value?.tipo_comprobante ?? 'prueba'}-${plantilla.value?.ancho_papel ?? 58}mm`,
);

function alSalir(e: BeforeUnloadEvent): void {
    if (sucio.value) {
        e.preventDefault();
    }
}

window.addEventListener('beforeunload', alSalir);
onBeforeUnmount(() => window.removeEventListener('beforeunload', alSalir));

const control =
    'h-8 w-full rounded-md border border-input bg-card px-2.5 text-sm focus-visible:outline-2 focus-visible:outline-ring';
</script>

<template>
    <Head
        :title="
            plantilla ? `Estudio · ${plantilla.nombre}` : 'Estudio de tickets'
        "
    />

    <div class="flex min-h-0 flex-1 flex-col">
        <EstadoError
            v-if="errorCarga"
            class="m-6"
            :error="errorCarga"
            @reintentar="cargar"
        />

        <div
            v-else-if="cargando && !plantilla"
            class="grid flex-1 grid-cols-[16rem_1fr_20rem] gap-4 p-4"
        >
            <div class="animate-pulso rounded-lg bg-muted" />
            <div
                class="mx-auto h-[70vh] w-96 animate-pulso rounded-lg bg-muted"
            />
            <div class="animate-pulso rounded-lg bg-muted" />
        </div>

        <template v-else-if="plantilla && diseno">
            <!-- Barra superior -->
            <header
                class="flex flex-wrap items-center gap-x-3 gap-y-2 border-b bg-card/60 px-4 py-2.5"
            >
                <Link
                    href="/impresion/plantillas"
                    class="flex size-8 items-center justify-center rounded-md hover:bg-muted"
                    aria-label="Volver a las plantillas"
                >
                    <ArrowLeft class="size-4" aria-hidden="true" />
                </Link>
                <input
                    v-model="nombre"
                    :disabled="!editable"
                    maxlength="120"
                    aria-label="Nombre de la plantilla"
                    class="h-8 min-w-0 rounded-md border border-transparent bg-transparent px-2 text-subtitulo hover:border-input focus-visible:border-input focus-visible:bg-card focus-visible:outline-none"
                    :style="{ width: `${Math.max(12, nombre.length + 2)}ch` }"
                />
                <span class="rounded-md bg-muted px-2 py-0.5 text-xs">{{
                    etiquetaComprobante(plantilla.tipo_comprobante)
                }}</span>
                <span class="rounded-md bg-muted px-2 py-0.5 text-xs">{{
                    plantilla.sucursal?.nombre ?? 'Toda la empresa'
                }}</span>
                <span class="rounded-md bg-muted px-2 py-0.5 cifra text-xs"
                    >{{ plantilla.ancho_papel }} mm</span
                >
                <InsigniaEstado
                    :estado="plantilla.estado"
                    :rol="ESTADOS[plantilla.estado]?.rol"
                    :etiqueta="ESTADOS[plantilla.estado]?.etiqueta"
                />
                <span
                    v-if="plantilla.version"
                    class="cifra text-xs text-muted-foreground"
                    >v{{ plantilla.version }}</span
                >
                <Transition name="desvanecer">
                    <span
                        v-if="sucio"
                        class="flex items-center gap-1.5 text-xs text-pendiente"
                    >
                        <span
                            class="size-1.5 animate-pulse rounded-full bg-pendiente"
                            aria-hidden="true"
                        />Sin guardar
                    </span>
                    <span
                        v-else-if="plantilla.cambios_sin_publicar"
                        class="text-xs text-info"
                        >Cambios sin publicar</span
                    >
                </Transition>

                <div class="ml-auto flex flex-wrap items-center gap-1.5">
                    <div
                        v-if="editable"
                        class="mr-1 inline-flex rounded-md border p-0.5"
                    >
                        <button
                            type="button"
                            class="barra"
                            :disabled="!puedeDeshacer"
                            aria-label="Deshacer (Ctrl+Z)"
                            @click="deshacer"
                        >
                            <Undo2 class="size-4" aria-hidden="true" />
                        </button>
                        <button
                            type="button"
                            class="barra"
                            :disabled="!puedeRehacer"
                            aria-label="Rehacer (Ctrl+Shift+Z)"
                            @click="rehacer"
                        >
                            <Redo2 class="size-4" aria-hidden="true" />
                        </button>
                    </div>
                    <Button
                        variant="ghost"
                        size="sm"
                        @click="panelVersiones = true"
                        ><History
                            class="size-4"
                            aria-hidden="true"
                        />Versiones</Button
                    >
                    <Button
                        v-if="puedeBitacora"
                        variant="ghost"
                        size="sm"
                        @click="panelBitacora = true"
                        ><ScrollText
                            class="size-4"
                            aria-hidden="true"
                        />Bitácora</Button
                    >
                    <Button
                        v-if="puedeArchivar && plantilla.estado !== 'archivada'"
                        variant="ghost"
                        size="sm"
                        @click="dialogoArchivar = true"
                    >
                        <Archive class="size-4" aria-hidden="true" />Archivar
                    </Button>
                    <Button
                        v-if="editable"
                        variant="outline"
                        size="sm"
                        :disabled="guardando || !sucio"
                        @click="guardar"
                    >
                        <Loader2
                            v-if="guardando"
                            class="size-4 animate-spin"
                            aria-hidden="true"
                        />
                        <Save v-else class="size-4" aria-hidden="true" />
                        {{ guardando ? 'Guardando…' : 'Guardar' }}
                    </Button>
                    <Button
                        v-if="puedePublicar && plantilla.estado !== 'archivada'"
                        size="sm"
                        :disabled="hayErrores"
                        :title="
                            hayErrores
                                ? 'Corrige los bloques marcados antes de publicar.'
                                : undefined
                        "
                        @click="abrirPublicar"
                    >
                        <Rocket class="size-4" aria-hidden="true" />Publicar
                    </Button>
                </div>
            </header>

            <div
                class="grid min-h-0 flex-1 grid-cols-1 lg:grid-cols-[16.5rem_minmax(0,1fr)_20rem]"
            >
                <!-- Paleta + capas + recursos -->
                <aside
                    class="min-h-0 space-y-5 overflow-y-auto border-r p-3 lg:max-h-[calc(100svh-var(--altura-topbar)-3.5rem)]"
                    aria-label="Bloques"
                >
                    <section v-if="editable" class="space-y-2">
                        <h2 class="text-meta text-muted-foreground">Agregar</h2>
                        <div class="grid grid-cols-2 gap-1.5">
                            <button
                                v-for="(b, i) in BLOQUES"
                                :key="b.tipo"
                                type="button"
                                draggable="true"
                                class="pieza group flex animate-entrar flex-col items-start gap-0.5 rounded-md border bg-card px-2 py-1.5 text-left transition-[border-color,transform,box-shadow] duration-(--dur-rapida) hover:-translate-y-px hover:border-primary/50 hover:shadow-e1 active:scale-[0.98]"
                                :style="{ animationDelay: `${i * 18}ms` }"
                                :title="b.descripcion"
                                @click="agregar(b.tipo)"
                                @dragstart="
                                    (e: DragEvent) => {
                                        arrastrando = b.tipo;
                                        e.dataTransfer?.setData(
                                            'text/plain',
                                            b.tipo,
                                        );
                                    }
                                "
                                @dragend="arrastrando = null"
                            >
                                <span class="text-xs font-medium">{{
                                    b.nombre
                                }}</span>
                                <span
                                    class="line-clamp-1 text-[10px] text-muted-foreground"
                                    >{{ b.descripcion }}</span
                                >
                            </button>
                        </div>
                    </section>

                    <section class="space-y-2">
                        <h2
                            class="flex items-center justify-between text-meta text-muted-foreground"
                        >
                            Orden
                            <span class="cifra"
                                >{{ diseno.bloques.length }} /
                                {{ catalogo?.limites.bloques ?? 100 }}</span
                            >
                        </h2>
                        <CapasBloques
                            :bloques="diseno.bloques"
                            :seleccionado="seleccionado"
                            :con-errores="conErrores"
                            :ocultos="ocultos"
                            :editable="editable"
                            @seleccionar="(id) => (seleccionado = id)"
                            @mover="mover"
                        />
                        <button
                            type="button"
                            class="w-full rounded-md px-2 py-1 text-left text-xs text-muted-foreground hover:bg-muted"
                            :class="
                                seleccionado === null
                                    ? 'bg-muted text-foreground'
                                    : ''
                            "
                            @click="seleccionado = null"
                        >
                            Papel y fondo
                        </button>
                    </section>

                    <section class="space-y-2">
                        <h2
                            class="flex items-center justify-between text-meta text-muted-foreground"
                        >
                            Imágenes
                            <button
                                v-if="puedeSubir"
                                type="button"
                                class="inline-flex items-center gap-1 rounded-md px-1.5 py-0.5 text-xs text-primary normal-case hover:bg-primary/10"
                                @click="dialogoSubir = true"
                            >
                                <ImagePlus
                                    class="size-3.5"
                                    aria-hidden="true"
                                />Subir imagen
                            </button>
                        </h2>
                        <ul
                            v-if="logos.length || fondos.length"
                            class="grid grid-cols-2 gap-1.5"
                        >
                            <li
                                v-for="r in [...logos, ...fondos]"
                                :key="r.uuid"
                                class="group relative"
                            >
                                <div
                                    class="flex h-16 items-center justify-center overflow-hidden rounded-md border bg-[#fdfdfb] p-1"
                                >
                                    <MiniaturaRaster
                                        :mapa="rasters[r.uuid] ?? null"
                                        :etiqueta="r.nombre"
                                    />
                                </div>
                                <p
                                    class="mt-0.5 truncate text-[10px] text-muted-foreground"
                                >
                                    {{ r.tipo === 'fondo' ? 'Fondo · ' : ''
                                    }}{{ r.nombre }}
                                </p>
                                <button
                                    v-if="puedeEliminarRecurso"
                                    type="button"
                                    class="absolute top-1 right-1 hidden size-6 items-center justify-center rounded-sm bg-card/90 text-muted-foreground shadow-sm group-hover:flex hover:text-negativo focus-visible:flex"
                                    :aria-label="`Dar de baja ${r.nombre}`"
                                    @click="aEliminar = r"
                                >
                                    <Trash2
                                        class="size-3.5"
                                        aria-hidden="true"
                                    />
                                </button>
                            </li>
                        </ul>
                        <p v-else class="text-xs text-muted-foreground">
                            Aún no hay imágenes de
                            {{ plantilla.ancho_papel }} mm.
                        </p>
                    </section>
                </aside>

                <!-- Lienzo -->
                <main
                    class="relative min-h-0 overflow-auto bg-[radial-gradient(circle,var(--border)_1px,transparent_1px)] [background-size:16px_16px] lg:max-h-[calc(100svh-var(--altura-topbar)-3.5rem)]"
                >
                    <div
                        class="sticky top-0 z-10 flex flex-wrap items-center justify-center gap-2 bg-background/80 px-3 py-2 backdrop-blur-sm"
                    >
                        <select
                            v-model="escenario"
                            class="h-8 rounded-md border border-input bg-card px-2 text-sm"
                            aria-label="Datos de ejemplo"
                        >
                            <option
                                v-for="(
                                    desc, clave
                                ) in catalogo?.escenarios ?? { pago: 'Pago' }"
                                :key="clave"
                                :value="clave"
                            >
                                {{ desc }}
                            </option>
                        </select>
                        <label
                            class="flex h-8 items-center gap-2 rounded-md border bg-card px-2.5 text-sm"
                        >
                            <input
                                v-model="reimpresion"
                                type="checkbox"
                                class="size-4 accent-(--primary)"
                            />Reimpresión
                        </label>
                        <div
                            class="inline-flex items-center rounded-md border bg-card p-0.5"
                            role="group"
                            aria-label="Zoom"
                        >
                            <button
                                type="button"
                                class="barra"
                                :disabled="zoom <= 1"
                                aria-label="Alejar"
                                @click="zoom = Math.max(1, zoom - 1)"
                            >
                                <Minus class="size-4" aria-hidden="true" />
                            </button>
                            <span class="w-12 text-center cifra text-xs"
                                >{{ zoom * 100 }} %</span
                            >
                            <button
                                type="button"
                                class="barra"
                                :disabled="zoom >= 3"
                                aria-label="Acercar"
                                @click="zoom = Math.min(3, zoom + 1)"
                            >
                                <Plus class="size-4" aria-hidden="true" />
                            </button>
                        </div>
                        <div
                            class="inline-flex rounded-md border bg-card p-0.5"
                        >
                            <button
                                v-if="conBluetooth"
                                type="button"
                                class="barra w-auto gap-1.5 px-2 text-xs"
                                :disabled="!resultado || imprimiendo"
                                @click="imprimirPrueba"
                            >
                                <Loader2
                                    v-if="imprimiendo"
                                    class="size-4 animate-spin"
                                    aria-hidden="true"
                                />
                                <Bluetooth
                                    v-else
                                    class="size-4"
                                    aria-hidden="true"
                                />Imprimir prueba
                            </button>
                            <button
                                type="button"
                                class="barra w-auto gap-1.5 px-2 text-xs"
                                :disabled="!resultado"
                                @click="
                                    resultado &&
                                    descargarBytes(
                                        resultado.escpos,
                                        `${archivoBase}.bin`,
                                    )
                                "
                            >
                                <Download
                                    class="size-4"
                                    aria-hidden="true"
                                />.bin
                            </button>
                            <button
                                type="button"
                                class="barra w-auto gap-1.5 px-2 text-xs"
                                :disabled="!resultado"
                                @click="
                                    lienzo?.canvas &&
                                    descargarCanvas(
                                        lienzo.canvas,
                                        `${archivoBase}.png`,
                                    )
                                "
                            >
                                <FileImage
                                    class="size-4"
                                    aria-hidden="true"
                                />PNG
                            </button>
                        </div>
                    </div>
                    <div class="flex justify-center px-16 pt-4 pb-16">
                        <LienzoTicket
                            v-if="disenoRender"
                            ref="lienzo"
                            :diseno="disenoRender"
                            :datos="datos"
                            :recursos="rasters"
                            :zoom="zoom"
                            :seleccionado="seleccionado"
                            :con-errores="conErrores"
                            :editable="editable"
                            :arrastrando="arrastrando"
                            @seleccionar="(id) => (seleccionado = id)"
                            @duplicar="duplicar"
                            @eliminar="eliminar"
                            @soltar="
                                (t, i) => {
                                    agregar(t, i);
                                    arrastrando = null;
                                }
                            "
                            @resultado="alResultado"
                        />
                    </div>
                    <Printer
                        class="pointer-events-none absolute right-6 bottom-6 size-20 text-muted-foreground/10"
                        aria-hidden="true"
                    />
                </main>

                <!-- Inspector -->
                <aside
                    class="min-h-0 overflow-y-auto border-l p-4 lg:max-h-[calc(100svh-var(--altura-topbar)-3.5rem)]"
                    aria-label="Propiedades"
                >
                    <Transition name="desvanecer" mode="out-in">
                        <InspectorBloque
                            v-if="bloqueSel"
                            :key="bloqueSel.id"
                            :bloque="bloqueSel"
                            :variables="catalogo?.variables ?? []"
                            :logos="logos"
                            :errores="erroresServidor[bloqueSel.id] ?? []"
                            :solo-lectura="!editable"
                            @update:bloque="actualizarBloque"
                        />
                        <fieldset
                            v-else
                            key="papel"
                            :disabled="!editable"
                            class="space-y-5"
                        >
                            <p class="text-meta text-muted-foreground">
                                Papel y fondo
                            </p>
                            <ul
                                v-if="erroresServidor.diseno?.length"
                                class="space-y-1 rounded-md border border-negativo/30 bg-negativo-tenue px-3 py-2 text-sm"
                                role="alert"
                            >
                                <li
                                    v-for="(e, i) in erroresServidor.diseno"
                                    :key="i"
                                >
                                    {{ e }}
                                </li>
                            </ul>
                            <div class="grid grid-cols-2 gap-3">
                                <div class="space-y-1">
                                    <label
                                        for="margen-izq"
                                        class="text-xs text-muted-foreground"
                                        >Margen izquierdo (px)</label
                                    >
                                    <input
                                        id="margen-izq"
                                        type="number"
                                        min="0"
                                        max="96"
                                        :class="control"
                                        :value="diseno.margen?.izquierdo ?? 0"
                                        @input="
                                            margen(
                                                'izquierdo',
                                                (
                                                    $event.target as HTMLInputElement
                                                ).value,
                                            )
                                        "
                                    />
                                </div>
                                <div class="space-y-1">
                                    <label
                                        for="margen-der"
                                        class="text-xs text-muted-foreground"
                                        >Margen derecho (px)</label
                                    >
                                    <input
                                        id="margen-der"
                                        type="number"
                                        min="0"
                                        max="96"
                                        :class="control"
                                        :value="diseno.margen?.derecho ?? 0"
                                        @input="
                                            margen(
                                                'derecho',
                                                (
                                                    $event.target as HTMLInputElement
                                                ).value,
                                            )
                                        "
                                    />
                                </div>
                            </div>
                            <div class="space-y-1.5">
                                <label for="fondo" class="text-sm font-medium"
                                    >Fondo</label
                                >
                                <select
                                    id="fondo"
                                    :class="control"
                                    :value="diseno.fondo?.recurso ?? ''"
                                    @change="
                                        fondo(
                                            ($event.target as HTMLSelectElement)
                                                .value,
                                        )
                                    "
                                >
                                    <option value="">Sin fondo</option>
                                    <option
                                        v-for="r in fondos"
                                        :key="r.uuid"
                                        :value="r.uuid"
                                    >
                                        {{ r.nombre }}
                                    </option>
                                </select>
                            </div>
                            <div
                                v-if="diseno.fondo"
                                class="grid grid-cols-3 gap-1"
                                role="group"
                                aria-label="Posición del fondo"
                            >
                                <button
                                    v-for="p in [
                                        'arriba',
                                        'centro',
                                        'mosaico',
                                    ] as const"
                                    :key="p"
                                    type="button"
                                    class="h-8 rounded-md border text-xs capitalize transition-colors duration-(--dur-instant)"
                                    :class="
                                        (diseno.fondo.posicion ?? 'centro') ===
                                        p
                                            ? 'border-primary bg-primary/10 text-primary'
                                            : 'hover:bg-muted'
                                    "
                                    :aria-pressed="
                                        (diseno.fondo.posicion ?? 'centro') ===
                                        p
                                    "
                                    @click="fondo(diseno.fondo.recurso, p)"
                                >
                                    {{ p }}
                                </button>
                            </div>
                            <div
                                class="rounded-md border bg-muted/30 p-3 text-xs text-muted-foreground"
                            >
                                <p
                                    class="flex items-center gap-1.5 font-medium text-foreground"
                                >
                                    <Braces
                                        class="size-3.5"
                                        aria-hidden="true"
                                    />Atajos
                                </p>
                                <p class="mt-1.5 leading-relaxed">
                                    ↑ ↓ elegir · Alt+↑ ↓ mover · Supr eliminar ·
                                    Ctrl+D duplicar · Ctrl+Z deshacer · Ctrl+S
                                    guardar
                                </p>
                            </div>
                        </fieldset>
                    </Transition>
                </aside>
            </div>
        </template>
    </div>

    <p class="sr-only" aria-live="polite">{{ anuncio }}</p>

    <DialogoSubirRecurso
        v-if="plantilla"
        v-model:abierto="dialogoSubir"
        :ancho-papel="plantilla.ancho_papel"
        @subido="subido"
    />

    <DialogoConfirmar
        :abierto="dialogoPublicar"
        titulo="Publicar plantilla"
        :descripcion="
            plantilla
                ? `${etiquetaComprobante(plantilla.tipo_comprobante)} · ${plantilla.sucursal?.nombre ?? 'Toda la empresa'}`
                : undefined
        "
        texto-confirmar="Publicar"
        :procesando="publicando"
        :mostrar-espera="publicando"
        :error="errorPublicar"
        @update:abierto="(v) => (dialogoPublicar = v)"
        @confirmar="publicar"
    >
        <div class="space-y-3">
            <div
                class="grid grid-cols-2 gap-1 rounded-md border p-0.5"
                role="radiogroup"
                aria-label="Vigencia"
            >
                <button
                    type="button"
                    role="radio"
                    :aria-checked="!programar"
                    class="h-8 rounded-sm text-sm"
                    :class="
                        !programar
                            ? 'bg-primary text-primary-foreground'
                            : 'hover:bg-muted'
                    "
                    @click="programar = false"
                >
                    Desde ahora
                </button>
                <button
                    type="button"
                    role="radio"
                    :aria-checked="programar"
                    class="h-8 rounded-sm text-sm"
                    :class="
                        programar
                            ? 'bg-primary text-primary-foreground'
                            : 'hover:bg-muted'
                    "
                    @click="programar = true"
                >
                    Programar
                </button>
            </div>
            <div v-if="programar" class="space-y-1.5">
                <label for="vigente" class="text-sm font-medium"
                    >Se imprime desde</label
                >
                <input
                    id="vigente"
                    v-model="vigenteDesde"
                    type="datetime-local"
                    class="h-control w-full rounded-md border border-input bg-card px-3"
                />
            </div>
            <p v-if="sucio" class="text-xs text-muted-foreground">
                Primero se guarda el borrador.
            </p>
        </div>
    </DialogoConfirmar>

    <DialogoConfirmar
        :abierto="dialogoArchivar"
        titulo="Archivar plantilla"
        descripcion="Los gestores dejan de imprimirla. Puedes volver a publicarla desde sus versiones."
        texto-confirmar="Archivar"
        destructivo
        :procesando="archivando"
        @update:abierto="(v) => (dialogoArchivar = v)"
        @confirmar="archivar"
    />

    <DialogoConfirmar
        :abierto="aRestaurar !== null"
        :titulo="aRestaurar ? `Volver a la versión ${aRestaurar.version}` : ''"
        descripcion="Se publica como una versión nueva con ese diseño. Las versiones anteriores no cambian."
        texto-confirmar="Volver a esta versión"
        :procesando="restaurando"
        @update:abierto="(v) => !v && (aRestaurar = null)"
        @confirmar="restaurar"
    />

    <DialogoConfirmar
        :abierto="aEliminar !== null"
        :titulo="aEliminar ? `Dar de baja ${aEliminar.nombre}` : ''"
        descripcion="Las versiones ya publicadas la conservan."
        texto-confirmar="Dar de baja"
        destructivo
        @update:abierto="(v) => !v && (aEliminar = null)"
        @confirmar="eliminarRecurso"
    />

    <PanelDetalle
        v-model:abierto="panelVersiones"
        titulo="Versiones publicadas"
        ancho="lg"
    >
        <div v-if="cargandoVersiones && !versiones.length" class="space-y-2">
            <div
                v-for="n in 3"
                :key="n"
                class="h-14 animate-pulso rounded-md bg-muted"
            />
        </div>
        <p
            v-else-if="!versiones.length"
            class="py-8 text-center text-muted-foreground"
        >
            Aún no se ha publicado ninguna versión.
        </p>
        <div v-else class="grid gap-4 sm:grid-cols-[1fr_auto]">
            <TransitionGroup tag="ol" name="lista" class="space-y-1.5">
                <li
                    v-for="v in versiones"
                    :key="v.uuid"
                    class="flex items-center gap-3 rounded-md border px-3 py-2 transition-colors duration-(--dur-instant)"
                    :class="
                        versionPrevia?.uuid === v.uuid
                            ? 'border-primary/40 bg-primary/5'
                            : 'hover:bg-muted/50'
                    "
                    @mouseenter="versionPrevia = v"
                    @focusin="versionPrevia = v"
                >
                    <span
                        class="flex size-9 shrink-0 items-center justify-center rounded-md bg-muted cifra font-semibold"
                        >v{{ v.version }}</span
                    >
                    <div class="min-w-0 flex-1 text-sm">
                        <p>
                            <Fecha :valor="v.publicada_en" modo="fecha_hora" />
                            <span
                                v-if="v.version === plantilla?.version"
                                class="ml-1.5 rounded-sm bg-positivo-tenue px-1.5 py-0.5 text-[11px] text-positivo"
                                >Vigente</span
                            >
                        </p>
                        <p class="text-xs text-muted-foreground">
                            Desde
                            <Fecha :valor="v.vigente_desde" modo="fecha_hora" />
                            <template v-if="v.restaurada_de">
                                · copia de v{{ v.restaurada_de }}</template
                            >
                        </p>
                    </div>
                    <Button
                        v-if="
                            puedeRestaurar && v.version !== plantilla?.version
                        "
                        variant="outline"
                        size="sm"
                        @click="aRestaurar = v"
                        >Volver a esta versión</Button
                    >
                </li>
            </TransitionGroup>
            <div class="hidden sm:block">
                <div
                    v-if="versionPrevia?.diseno"
                    class="sticky top-0 rounded-md border bg-[#fdfdfb] p-2 shadow-e1"
                >
                    <canvas
                        ref="canvasVersion"
                        class="block w-48 [image-rendering:pixelated]"
                        :aria-label="`Vista previa de la versión ${versionPrevia.version}`"
                    />
                </div>
            </div>
        </div>
    </PanelDetalle>

    <PanelDetalle
        v-model:abierto="panelBitacora"
        titulo="Bitácora de cambios"
        ancho="md"
    >
        <div v-if="cargandoBitacora" class="space-y-2">
            <div
                v-for="n in 4"
                :key="n"
                class="h-12 animate-pulso rounded-md bg-muted"
            />
        </div>
        <p
            v-else-if="!bitacora.length"
            class="py-8 text-center text-muted-foreground"
        >
            Sin cambios registrados.
        </p>
        <ol v-else class="relative space-y-4 border-l pl-5">
            <li
                v-for="(b, i) in bitacora"
                :key="i"
                class="relative animate-entrar"
                :style="{ animationDelay: `${Math.min(i, 10) * 25}ms` }"
            >
                <span
                    class="absolute top-1.5 -left-[25px] size-2.5 rounded-full border-2 border-background bg-primary"
                    aria-hidden="true"
                />
                <p class="text-sm font-medium">
                    {{
                        ACCIONES[b.accion] ??
                        b.accion.replace('impresion.', '').replaceAll('_', ' ')
                    }}
                </p>
                <p class="text-xs text-muted-foreground">
                    {{ b.usuario ?? 'Sistema' }} ·
                    <Fecha :valor="b.registrado_en" modo="relativo" />
                </p>
            </li>
        </ol>
    </PanelDetalle>
</template>

<style scoped>
.barra {
    display: inline-flex;
    height: 1.75rem;
    min-width: 1.75rem;
    align-items: center;
    justify-content: center;
    border-radius: calc(var(--radius) - 4px);
    color: var(--muted-foreground);
    transition:
        background-color var(--dur-instant),
        color var(--dur-instant);
}
.barra:hover:not(:disabled) {
    background: var(--muted);
    color: var(--foreground);
}
.barra:disabled {
    opacity: 0.4;
}
</style>
