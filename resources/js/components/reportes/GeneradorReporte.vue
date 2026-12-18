<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { Download, FileSpreadsheet, FileText, Loader2, Play, Sheet, X } from '@lucide/vue';
import { toast } from 'vue-sonner';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import ProgresoTrabajo from '@/components/nucleo/ProgresoTrabajo.vue';
import { Button } from '@/components/ui/button';
import { useConsulta } from '@/composables/useConsulta';
import { usePuede } from '@/composables/usePuede';
import { ErrorApi, mensajeDeError } from '@/lib/api';
import { descargarSolicitud, reportesApi } from '@/lib/api/reportes';
import type { FormatoReporte, SolicitudReporte } from '@/lib/api/reportes';
import type { ProgresoTrabajo as Progreso } from '@/lib/api/tipos';
import FormularioParametros from './FormularioParametros.vue';
import { camposDeParametros, faltantes, limpiarParametros, valoresIniciales } from './parametros';
import type { ValoresParametros } from './parametros';

/**
 * Solicita un reporte (asíncrono): parámetros generados desde el tipo, formato, progreso en vivo
 * y descarga con enlace temporal. Reutilizable desde cualquier pantalla (Reportes, Gastos, Cortes).
 */
const props = defineProps<{
    tipo: string;
    /** Valores iniciales (p. ej. el corte elegido o el rango ya filtrado en pantalla). */
    previos?: ValoresParametros;
}>();

const emit = defineEmits<{ creada: [solicitud: SolicitudReporte]; terminada: [solicitud: SolicitudReporte] }>();

const puedeDescargar = usePuede('reportes.solicitud.descargar');
const puedeCancelar = usePuede('reportes.solicitud.cancelar');

const detalle = useConsulta((s) => reportesApi.tipo(props.tipo, s).then((r) => r.data), { dependencias: [() => props.tipo] });
const campos = computed(() => camposDeParametros(detalle.datos.value?.parametros));
const valores = ref<ValoresParametros>({});
const formato = ref<FormatoReporte>('xlsx');
const errores = ref<Record<string, string>>({});
const enviando = ref(false);
const errorEnvio = ref<unknown>(null);
const solicitud = ref<SolicitudReporte | null>(null);
const estadoFinal = ref<string | null>(null);
const descargando = ref(false);

watch(
    () => detalle.datos.value,
    (d) => {
        if (!d) {
            return;
        }

        valores.value = valoresIniciales(campos.value, new Date(), props.previos ?? {});
        formato.value = d.formatos.includes('xlsx') ? 'xlsx' : (d.formatos[0] ?? 'xlsx');
        solicitud.value = null;
        estadoFinal.value = null;
        errores.value = {};
    },
);

const ICONOS: Record<FormatoReporte, typeof FileSpreadsheet> = { xlsx: FileSpreadsheet, csv: Sheet, pdf: FileText };
const NOMBRES: Record<FormatoReporte, string> = { xlsx: 'Excel', csv: 'CSV', pdf: 'PDF' };

async function generar(): Promise<void> {
    errores.value = faltantes(campos.value, valores.value);

    if (Object.keys(errores.value).length > 0 || enviando.value) {
        return;
    }

    enviando.value = true;
    errorEnvio.value = null;

    try {
        const r = await reportesApi.solicitar({ tipo: props.tipo, formato: formato.value, parametros: limpiarParametros(campos.value, valores.value) });
        solicitud.value = r.data;
        estadoFinal.value = ['completado', 'fallido', 'cancelado', 'expirado'].includes(r.data.estado) ? r.data.estado : null;
        emit('creada', r.data);
    } catch (e) {
        if (e instanceof ErrorApi && Object.keys(e.campos).length > 0) {
            errores.value = Object.fromEntries(Object.entries(e.campos).map(([k, v]) => [k.replace(/^parametros\./, '').replace(/\.\d+$/, ''), v]));
        }

        errorEnvio.value = e;
    } finally {
        enviando.value = false;
    }
}

function alTerminar(p: Progreso): void {
    estadoFinal.value = p.estado;

    if (solicitud.value) {
        const s = { ...solicitud.value, estado: p.estado as SolicitudReporte['estado'] };
        solicitud.value = s;
        emit('terminada', s);
    }

    if (p.estado === 'completado') {
        toast.success('Tu reporte está listo para descargar.');
    }
}

async function descargar(): Promise<void> {
    if (!solicitud.value || descargando.value) {
        return;
    }

    descargando.value = true;

    try {
        await descargarSolicitud(solicitud.value.uuid);
    } catch (e) {
        toast.error(mensajeDeError(e));
    } finally {
        descargando.value = false;
    }
}

async function cancelar(): Promise<void> {
    if (!solicitud.value) {
        return;
    }

    try {
        await reportesApi.cancelar(solicitud.value.uuid);
        toast.success('Pediste cancelar el reporte.');
    } catch (e) {
        toast.error(mensajeDeError(e));
    }
}

function otro(): void {
    solicitud.value = null;
    estadoFinal.value = null;
}
</script>

<template>
    <div class="space-y-5">
        <EstadoError v-if="detalle.error.value" :error="detalle.error.value" compacto @reintentar="detalle.recargar" />
        <div v-else-if="detalle.cargando.value && !detalle.datos.value" class="grid gap-3 sm:grid-cols-2">
            <div v-for="n in 4" :key="n" class="h-14 animate-pulso rounded-md bg-muted" />
        </div>

        <template v-else-if="detalle.datos.value">
            <Transition name="desvanecer" mode="out-in">
                <form v-if="!solicitud" key="form" class="space-y-5" novalidate @submit.prevent="generar">
                    <FormularioParametros v-model="valores" :campos="campos" :errores="errores" :prefijo="`rp-${tipo}`" />

                    <fieldset v-if="detalle.datos.value.formatos.length > 1" class="space-y-1.5">
                        <legend class="text-sm font-medium">Formato</legend>
                        <div class="inline-flex rounded-md border bg-muted/50 p-0.5" role="radiogroup">
                            <button
                                v-for="f in detalle.datos.value.formatos"
                                :key="f"
                                type="button"
                                role="radio"
                                :aria-checked="formato === f"
                                :class="[
                                    'flex h-8 items-center gap-1.5 rounded px-3 text-sm transition-[background-color,box-shadow,color] duration-(--dur-rapida)',
                                    formato === f ? 'bg-card text-foreground shadow-sm' : 'text-muted-foreground hover:text-foreground',
                                ]"
                                @click="formato = f"
                            >
                                <component :is="ICONOS[f]" class="size-4" aria-hidden="true" />{{ NOMBRES[f] }}
                            </button>
                        </div>
                    </fieldset>

                    <EstadoError v-if="errorEnvio" :error="errorEnvio" compacto />

                    <div class="flex justify-end">
                        <Button type="submit" :disabled="enviando" class="min-w-36 active:scale-[0.98]">
                            <Loader2 v-if="enviando" class="size-4 animate-spin" aria-hidden="true" />
                            <Play v-else class="size-4" aria-hidden="true" />
                            {{ enviando ? 'Enviando…' : 'Generar reporte' }}
                        </Button>
                    </div>
                </form>

                <div v-else key="progreso" class="space-y-3">
                    <ProgresoTrabajo
                        :url="reportesApi.urlProgreso(solicitud.uuid)"
                        :titulo="detalle.datos.value.nombre"
                        @terminado="alTerminar"
                    />
                    <div class="flex flex-wrap items-center justify-end gap-2">
                        <Button v-if="!estadoFinal && puedeCancelar" variant="ghost" size="sm" @click="cancelar">
                            <X class="size-4" aria-hidden="true" />Cancelar
                        </Button>
                        <Button v-if="estadoFinal" variant="outline" size="sm" @click="otro">Generar otro</Button>
                        <Button v-if="estadoFinal === 'completado' && puedeDescargar" size="sm" class="animate-entrar" :disabled="descargando" @click="descargar">
                            <Download class="size-4" aria-hidden="true" />Descargar
                        </Button>
                    </div>
                </div>
            </Transition>
        </template>
    </div>
</template>
