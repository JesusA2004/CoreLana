<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed, onMounted, ref, watch } from 'vue';
import { CalendarClock, HandCoins, ListOrdered, RefreshCw, Search } from '@lucide/vue';
import EncabezadoPagina from '@/components/nucleo/EncabezadoPagina.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import Monto from '@/components/nucleo/Monto.vue';
import Segmentos from '@/components/rutas/Segmentos.vue';
import SelectorGestor from '@/components/rutas/SelectorGestor.vue';
import { useDatosCampo } from '@/components/rutas/useDatosCampo';
import { Button } from '@/components/ui/button';
import { useConsulta } from '@/composables/useConsulta';
import { usePermisos } from '@/composables/usePuede';
import { cobranzaApi, ETIQUETAS_ORIGEN, etiquetaMotivoCola } from '@/lib/api/cobranza';
import type { ElementoCola, OrigenCartera } from '@/lib/api/cobranza';
import { rolPorDiasAtraso } from '@/lib/estados';
import { formatearEntero } from '@/lib/formato';

defineOptions({ layout: { breadcrumbs: [{ title: 'Cobranza y campo', href: '/cobranza/cola' }, { title: 'Cola del día', href: '/cobranza/cola' }] } });

const { puede } = usePermisos();
const campo = useDatosCampo();
const verPropia = puede('cobranza.cola.ver_propia');
const gestor = ref<string | null>(null);
const busqueda = ref('');
const origen = ref<'todos' | OrigenCartera>('todos');

onMounted(() => void campo.cargar());

const cola = useConsulta<ElementoCola[]>(
    async (senal) => {
        if (gestor.value) {
            return (await cobranzaApi.colaGestor(gestor.value, senal)).data;
        }

        return verPropia ? (await cobranzaApi.colaPropia(senal)).data : [];
    },
    { dependencias: [gestor] },
);

watch(
    () => campo.directorio.value,
    (d) => {
        if (!verPropia && !gestor.value && d.length > 0) {
            gestor.value = d[0]!.uuid;
        }
    },
);

const elementos = computed(() => cola.datos.value ?? []);
const maxPuntaje = computed(() => elementos.value.reduce((m, e) => Math.max(m, Number(e.puntaje) || 0), 0));
const filtrados = computed(() => {
    const q = busqueda.value.trim().toLowerCase();

    return elementos.value.filter(
        (e) =>
            (origen.value === 'todos' || e.origen === origen.value) &&
            (!q || e.numero_contrato.toLowerCase().includes(q) || e.cliente.toLowerCase().includes(q)),
    );
});

const cuentaOrigen = (o: OrigenCartera): number => elementos.value.filter((e) => e.origen === o).length;
const segmentos = computed(() => [
    { valor: 'todos' as const, etiqueta: 'Todas', cuenta: elementos.value.length },
    { valor: 'titular' as const, etiqueta: ETIQUETAS_ORIGEN.titular, cuenta: cuentaOrigen('titular') },
    { valor: 'cobertura' as const, etiqueta: ETIQUETAS_ORIGEN.cobertura, cuenta: cuentaOrigen('cobertura') },
    { valor: 'tarea' as const, etiqueta: ETIQUETAS_ORIGEN.tarea, cuenta: cuentaOrigen('tarea') },
]);

const resumen = computed(() => ({
    conAtraso: elementos.value.filter((e) => e.dias_atraso > 0).length,
    promesas: elementos.value.filter((e) => e.promesa).length,
    agendadas: elementos.value.filter((e) => e.siguiente_accion).length,
}));

function proporcion(e: ElementoCola): number {
    return maxPuntaje.value > 0 ? Math.max(0.04, (Number(e.puntaje) || 0) / maxPuntaje.value) : 0;
}
</script>

<template>
    <Head title="Cola del día" />

    <div class="flex flex-col gap-5 p-4 md:p-6">
        <EncabezadoPagina titulo="Cola del día">
            <template #acciones>
                <div class="w-72">
                    <label for="cola-gestor" class="sr-only">Gestor</label>
                    <SelectorGestor
                        id="cola-gestor"
                        v-model="gestor"
                        :opciones="campo.directorio.value"
                        :permitir-vacio="verPropia"
                        etiqueta-vacio="Mi cola"
                        marcador="Elige un gestor"
                    />
                </div>
                <Button variant="outline" size="icon" aria-label="Actualizar" :disabled="cola.cargando.value" @click="cola.recargar">
                    <RefreshCw class="size-4" :class="cola.cargando.value ? 'animate-spin' : ''" aria-hidden="true" />
                </Button>
            </template>
        </EncabezadoPagina>

        <section class="grid gap-3 sm:grid-cols-3" aria-label="Resumen de la cola">
            <div v-for="(k, i) in [
                { t: 'Con atraso', v: resumen.conAtraso, icono: HandCoins },
                { t: 'Con promesa', v: resumen.promesas, icono: CalendarClock },
                { t: 'Con acción agendada', v: resumen.agendadas, icono: ListOrdered },
            ]" :key="k.t" class="flex animate-entrar items-center gap-3 rounded-lg border bg-card p-3" :style="{ animationDelay: `${i * 40}ms` }">
                <span class="flex size-9 items-center justify-center rounded-md bg-primary/10 text-primary"><component :is="k.icono" class="size-4" aria-hidden="true" /></span>
                <div>
                    <p class="text-meta text-muted-foreground">{{ k.t }}</p>
                    <p class="cifra text-lg font-semibold">{{ formatearEntero(k.v) }}</p>
                </div>
            </div>
        </section>

        <div class="flex flex-wrap items-center gap-2">
            <Segmentos v-model="origen" :opciones="segmentos" etiqueta="Origen de la cuenta" />
            <div class="relative ml-auto w-full max-w-xs">
                <Search class="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground" aria-hidden="true" />
                <input
                    v-model="busqueda"
                    type="search"
                    class="h-control w-full rounded-md border border-input bg-card pr-3 pl-8 text-sm"
                    placeholder="Contrato o cliente"
                    aria-label="Buscar en la cola por contrato o cliente"
                />
            </div>
        </div>

        <EstadoError v-if="cola.error.value" :error="cola.error.value" @reintentar="cola.recargar" />
        <div v-else-if="cola.cargando.value && !cola.datos.value" class="space-y-2">
            <div v-for="n in 6" :key="n" class="h-20 animate-pulso rounded-lg bg-muted" />
        </div>
        <EstadoVacio
            v-else-if="!gestor && !verPropia"
            titulo="Elige un gestor"
            descripcion="Verás sus cobros de hoy en orden de prioridad."
            :icono="ListOrdered"
        />
        <EstadoVacio v-else-if="elementos.length === 0" titulo="No hay cobros pendientes hoy" :icono="HandCoins" />
        <EstadoVacio v-else-if="filtrados.length === 0" titulo="Sin coincidencias" descripcion="Prueba con otro contrato o nombre." :icono="Search" />

        <TransitionGroup v-else tag="ol" name="lista" class="space-y-2" aria-label="Cobros priorizados">
            <li
                v-for="(e, i) in filtrados"
                :key="e.credito_uuid"
                class="group relative grid animate-entrar gap-3 overflow-hidden rounded-lg border bg-card p-3 transition-colors duration-(--dur-instant) hover:border-primary/40 md:grid-cols-[2.5rem_minmax(0,1.4fr)_minmax(0,1fr)_minmax(0,1.2fr)] md:items-center"
                :style="{ animationDelay: `${Math.min(i, 12) * 25}ms` }"
            >
                <span
                    class="absolute inset-y-0 left-0 w-1 origin-bottom rounded-r bg-primary/70"
                    :style="{ transform: `scaleY(${proporcion(e)})` }"
                    aria-hidden="true"
                />
                <span class="cifra flex size-9 items-center justify-center rounded-full bg-muted text-sm font-semibold text-muted-foreground">
                    {{ e.orden_ruta ?? i + 1 }}
                </span>
                <div class="min-w-0">
                    <Link :href="`/creditos/${e.credito_uuid}`" class="clave text-sm font-medium text-primary hover:underline after:absolute after:inset-0">
                        {{ e.numero_contrato }}
                    </Link>
                    <p class="truncate">{{ e.cliente }}</p>
                    <p class="text-xs text-muted-foreground">
                        {{ ETIQUETAS_ORIGEN[e.origen] }}
                        <template v-if="e.ultima_gestion_en"> · última gestión <Fecha :valor="e.ultima_gestion_en" modo="relativo" /></template>
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-2">
                    <InsigniaEstado
                        :estado="String(e.dias_atraso)"
                        :rol="rolPorDiasAtraso(e.dias_atraso)"
                        :etiqueta="e.dias_atraso > 0 ? `${e.dias_atraso} d de atraso` : 'Al día'"
                    />
                    <span v-if="e.promesa" class="inline-flex items-center gap-1 rounded-md bg-info-tenue px-1.5 py-0.5 text-xs text-info">
                        <CalendarClock class="size-3.5" aria-hidden="true" />
                        Promesa <Monto :valor="e.promesa.monto" compacto /> · <Fecha :valor="e.promesa.fecha_compromiso" />
                    </span>
                    <span v-for="m in e.motivos" :key="m" class="rounded-md border px-1.5 py-0.5 text-[11px] text-muted-foreground">{{ etiquetaMotivoCola(m) }}</span>
                </div>
                <dl class="grid grid-cols-3 gap-2 text-right">
                    <div>
                        <dt class="text-meta text-muted-foreground">Hoy</dt>
                        <dd><Monto :valor="e.monto_hoy" /></dd>
                    </div>
                    <div>
                        <dt class="text-meta text-muted-foreground">Vencido</dt>
                        <dd><Monto :valor="e.monto_vencido" /></dd>
                    </div>
                    <div>
                        <dt class="text-meta text-muted-foreground">Exigible</dt>
                        <dd class="font-semibold"><Monto :valor="e.monto_exigible" /></dd>
                    </div>
                </dl>
                <p v-if="e.siguiente_accion" class="text-xs text-muted-foreground md:col-span-3 md:col-start-2">
                    Siguiente acción: {{ e.siguiente_accion }}<template v-if="e.siguiente_accion_fecha"> · <Fecha :valor="e.siguiente_accion_fecha" /></template>
                </p>
            </li>
        </TransitionGroup>
    </div>
</template>
