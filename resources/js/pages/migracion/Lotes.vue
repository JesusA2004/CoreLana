<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref, shallowRef, watch } from 'vue';
import { toast } from 'vue-sonner';
import {
    ChevronLeft,
    ChevronRight,
    DatabaseZap,
    FileSpreadsheet,
    Loader2,
    Upload,
    X,
} from '@lucide/vue';
import EncabezadoPagina from '@/components/nucleo/EncabezadoPagina.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import { Button } from '@/components/ui/button';
import { useConsulta } from '@/composables/useConsulta';
import { usePermisos } from '@/composables/usePuede';
import { ErrorApi } from '@/lib/api';
import {
    enProceso,
    ESTADOS_LOTE,
    etiquetaFuente,
    FUENTES,
    migracionApi,
    porcentaje,
} from '@/lib/api/migracion';
import type { EstadoLote, TipoFuente } from '@/lib/api/migracion';
import { formatearEntero } from '@/lib/formato';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Configuración', href: '/migracion' },
            { title: 'Migración', href: '/migracion' },
        ],
    },
});

const { puede } = usePermisos();
const fuente = ref<TipoFuente | ''>('');
const estado = ref<EstadoLote | ''>('');
const pagina = ref(1);

watch([fuente, estado], () => (pagina.value = 1));

const lotes = useConsulta(
    (senal) =>
        migracionApi.lotes(
            {
                tipo_fuente: fuente.value || undefined,
                estado: estado.value || undefined,
                page: pagina.value,
                por_pagina: 20,
            },
            senal,
        ),
    { dependencias: [fuente, estado, pagina] },
);
const totalPaginas = computed(() => {
    const m = lotes.datos.value?.meta;

    return m ? Math.max(1, Math.ceil(m.total / m.por_pagina)) : 1;
});

// ---- Carga ----
const plantillas = useConsulta(
    (senal) => migracionApi.plantillas(senal).then((r) => r.data),
    { inmediata: puede('migracion.plantilla.ver') },
);
const cargaAbierta = ref(false);
const nuevaFuente = ref<TipoFuente>('cartera');
const fechaCorte = ref('');
const crearUsuarios = ref(false);
const archivos = ref<Record<string, File | undefined>>({});
const subiendo = ref(false);
const errorCarga = shallowRef<unknown>(null);
const campos = ref<Record<string, string>>({});
const sobre = ref<string | null>(null);

const roles = computed(
    () =>
        plantillas.datos.value?.find((p) => p.tipo_fuente === nuevaFuente.value)
            ?.archivos ??
        (nuevaFuente.value === 'cartera'
            ? [
                  { archivo: 'saldos', tipo_registro: 'credito', columnas: [] },
                  {
                      archivo: 'calendario',
                      tipo_registro: 'cuota',
                      columnas: [],
                  },
              ]
            : [
                  {
                      archivo: nuevaFuente.value,
                      tipo_registro: nuevaFuente.value,
                      columnas: [],
                  },
              ]),
);
const faltan = computed(() =>
    roles.value.filter((r) => !archivos.value[r.archivo]).map((r) => r.archivo),
);

watch(nuevaFuente, () => {
    archivos.value = {};
    campos.value = {};
});

const NOMBRES_ROL: Record<string, string> = {
    saldos: 'Saldos de cartera',
    calendario: 'Calendario de pagos',
    empleados: 'Empleados',
    colocacion: 'Colocación',
    cobranza: 'Ingresos de cobranza',
};

function elegir(rol: string, lista: FileList | null | undefined): void {
    const f = lista?.[0];

    if (f) {
        archivos.value = { ...archivos.value, [rol]: f };
        delete campos.value[`archivos.${rol}`];
    }
}

function tamano(bytes: number): string {
    return bytes > 1048576
        ? `${(bytes / 1048576).toFixed(1)} MB`
        : `${Math.max(1, Math.round(bytes / 1024))} KB`;
}

async function cargar(): Promise<void> {
    if (subiendo.value) {
        return;
    }

    if (faltan.value.length) {
        campos.value = Object.fromEntries(
            faltan.value.map((r) => [
                `archivos.${r}`,
                `Falta el archivo de ${NOMBRES_ROL[r] ?? r}.`,
            ]),
        );

        return;
    }

    subiendo.value = true;
    errorCarga.value = null;

    try {
        const presentes = Object.fromEntries(
            Object.entries(archivos.value).filter(
                (e): e is [string, File] => e[1] !== undefined,
            ),
        );
        const l = (
            await migracionApi.cargar({
                tipo_fuente: nuevaFuente.value,
                fecha_corte: fechaCorte.value || undefined,
                crear_usuarios:
                    nuevaFuente.value === 'empleados' && crearUsuarios.value,
                archivos: presentes,
            })
        ).data;
        toast.success('Archivos recibidos. Revisa y valida el lote.');
        router.visit(`/migracion/${l.uuid}`);
    } catch (e) {
        if (e instanceof ErrorApi && e.esValidacion) {
            campos.value = e.campos;
        }

        errorCarga.value = e;
    } finally {
        subiendo.value = false;
    }
}
</script>

<template>
    <Head title="Migración" />

    <div class="flex flex-col gap-5 p-4 md:p-6">
        <EncabezadoPagina titulo="Migración desde Lendus">
            <template #acciones>
                <select
                    v-model="fuente"
                    class="h-9 rounded-md border border-input bg-card px-2.5 text-sm"
                    aria-label="Fuente"
                >
                    <option value="">Todas las fuentes</option>
                    <option
                        v-for="f in FUENTES"
                        :key="f.valor"
                        :value="f.valor"
                    >
                        {{ f.etiqueta }}
                    </option>
                </select>
                <select
                    v-model="estado"
                    class="h-9 rounded-md border border-input bg-card px-2.5 text-sm"
                    aria-label="Estado"
                >
                    <option value="">Todos los estados</option>
                    <option v-for="(d, e) in ESTADOS_LOTE" :key="e" :value="e">
                        {{ d.etiqueta }}
                    </option>
                </select>
                <Button
                    v-if="puede('migracion.lote.cargar')"
                    @click="cargaAbierta = !cargaAbierta"
                >
                    <component
                        :is="cargaAbierta ? X : Upload"
                        class="size-4"
                        aria-hidden="true"
                    />{{ cargaAbierta ? 'Cerrar' : 'Nueva carga' }}
                </Button>
            </template>
        </EncabezadoPagina>

        <Transition name="deslizar">
            <section
                v-if="cargaAbierta"
                class="space-y-5 rounded-xl border bg-card p-5 shadow-e1"
                aria-label="Nueva carga"
            >
                <div
                    class="grid gap-2 sm:grid-cols-2 lg:grid-cols-4"
                    role="radiogroup"
                    aria-label="Qué vas a migrar"
                >
                    <button
                        v-for="(f, i) in FUENTES"
                        :key="f.valor"
                        type="button"
                        role="radio"
                        :aria-checked="nuevaFuente === f.valor"
                        class="flex animate-entrar items-center gap-3 rounded-lg border px-3 py-3 text-left transition-[border-color,background-color,transform] duration-(--dur-rapida) active:scale-[0.99]"
                        :class="
                            nuevaFuente === f.valor
                                ? 'border-primary bg-primary/8'
                                : 'hover:border-primary/40'
                        "
                        :style="{ animationDelay: `${i * 30}ms` }"
                        @click="nuevaFuente = f.valor"
                    >
                        <span
                            class="flex size-9 shrink-0 items-center justify-center rounded-md"
                            :class="
                                nuevaFuente === f.valor
                                    ? 'bg-primary text-primary-foreground'
                                    : 'bg-muted text-muted-foreground'
                            "
                        >
                            <FileSpreadsheet
                                class="size-4.5"
                                aria-hidden="true"
                            />
                        </span>
                        <span class="text-sm font-medium">{{
                            f.etiqueta
                        }}</span>
                    </button>
                </div>

                <div
                    class="grid gap-3"
                    :class="roles.length > 1 ? 'md:grid-cols-2' : ''"
                >
                    <div
                        v-for="r in roles"
                        :key="r.archivo"
                        class="space-y-1.5"
                    >
                        <label
                            class="flex min-h-28 cursor-pointer flex-col items-center justify-center gap-1.5 rounded-lg border-2 border-dashed px-4 py-5 text-center transition-colors duration-(--dur-instant)"
                            :class="[
                                archivos[r.archivo]
                                    ? 'border-positivo/50 bg-positivo-tenue/40'
                                    : sobre === r.archivo
                                      ? 'border-primary bg-primary/5'
                                      : 'hover:border-primary/40',
                                campos[`archivos.${r.archivo}`]
                                    ? 'border-negativo/60'
                                    : '',
                            ]"
                            @dragover.prevent="sobre = r.archivo"
                            @dragleave="sobre = null"
                            @drop.prevent="
                                (e: DragEvent) => {
                                    sobre = null;
                                    elegir(r.archivo, e.dataTransfer?.files);
                                }
                            "
                        >
                            <span class="text-sm font-medium">{{
                                NOMBRES_ROL[r.archivo] ?? r.archivo
                            }}</span>
                            <span
                                v-if="archivos[r.archivo]"
                                class="text-xs text-positivo"
                            >
                                {{ archivos[r.archivo]!.name }} ·
                                {{ tamano(archivos[r.archivo]!.size) }}
                            </span>
                            <span v-else class="text-xs text-muted-foreground"
                                >Arrastra o elige un CSV o XLSX</span
                            >
                            <input
                                type="file"
                                accept=".csv,.txt,.xlsx"
                                class="sr-only"
                                @change="
                                    elegir(
                                        r.archivo,
                                        ($event.target as HTMLInputElement)
                                            .files,
                                    )
                                "
                            />
                        </label>
                        <p
                            v-if="campos[`archivos.${r.archivo}`]"
                            class="text-xs text-negativo"
                        >
                            {{ campos[`archivos.${r.archivo}`] }}
                        </p>
                        <details
                            v-if="r.columnas.length"
                            class="text-xs text-muted-foreground"
                        >
                            <summary class="cursor-pointer">
                                Columnas ({{
                                    r.columnas.filter((c) => c.obligatoria)
                                        .length
                                }}
                                obligatorias)
                            </summary>
                            <p class="mt-1.5 clave leading-relaxed">
                                <span
                                    v-for="c in r.columnas"
                                    :key="c.campo"
                                    class="mr-2 inline-block"
                                    :class="
                                        c.obligatoria
                                            ? 'font-semibold text-foreground'
                                            : ''
                                    "
                                    >{{ c.columna }}</span
                                >
                            </p>
                        </details>
                    </div>
                </div>

                <div class="flex flex-wrap items-end gap-4">
                    <div class="space-y-1.5">
                        <label for="fecha-corte" class="text-sm font-medium"
                            >Fecha de corte</label
                        >
                        <input
                            id="fecha-corte"
                            v-model="fechaCorte"
                            type="date"
                            class="h-control rounded-md border border-input bg-card px-3 text-sm"
                        />
                        <p
                            v-if="campos.fecha_corte"
                            class="text-xs text-negativo"
                        >
                            {{ campos.fecha_corte }}
                        </p>
                    </div>
                    <label
                        v-if="nuevaFuente === 'empleados'"
                        class="flex h-control items-center gap-2 text-sm"
                    >
                        <input
                            v-model="crearUsuarios"
                            type="checkbox"
                            class="size-4 accent-(--primary)"
                        />Crear usuarios para los empleados
                    </label>
                    <Button
                        class="ml-auto min-w-36"
                        :disabled="subiendo"
                        @click="cargar"
                    >
                        <Loader2
                            v-if="subiendo"
                            class="size-4 animate-spin"
                            aria-hidden="true"
                        />
                        <Upload v-else class="size-4" aria-hidden="true" />{{
                            subiendo ? 'Subiendo…' : 'Subir archivos'
                        }}
                    </Button>
                </div>
                <EstadoError
                    v-if="errorCarga && !Object.keys(campos).length"
                    :error="errorCarga"
                    compacto
                />
            </section>
        </Transition>

        <EstadoError
            v-if="lotes.error.value"
            :error="lotes.error.value"
            @reintentar="lotes.recargar"
        />

        <div
            v-else-if="lotes.cargando.value && !lotes.datos.value"
            class="space-y-2"
        >
            <div
                v-for="n in 4"
                :key="n"
                class="h-20 animate-pulso rounded-lg bg-muted"
            />
        </div>

        <EstadoVacio
            v-else-if="!lotes.datos.value?.data.length"
            titulo="Aún no hay cargas"
            :icono="DatabaseZap"
        />

        <template v-else>
            <TransitionGroup tag="ul" name="lista" class="space-y-2">
                <li v-for="l in lotes.datos.value.data" :key="l.uuid">
                    <Link
                        :href="`/migracion/${l.uuid}`"
                        class="group flex flex-wrap items-center gap-x-5 gap-y-2 rounded-lg border bg-card px-4 py-3 transition-[border-color,box-shadow] duration-(--dur-rapida) hover:border-primary/40 hover:shadow-e1"
                    >
                        <div class="min-w-48 flex-1">
                            <p class="font-medium">
                                {{ etiquetaFuente(l.tipo_fuente) }}
                            </p>
                            <p class="truncate text-xs text-muted-foreground">
                                {{ l.nombre_archivo ?? 'Archivos'
                                }}<template v-if="l.fecha_corte">
                                    · corte <Fecha :valor="l.fecha_corte"
                                /></template>
                            </p>
                        </div>
                        <dl class="flex gap-5 cifra text-sm">
                            <div>
                                <dt class="text-[11px] text-muted-foreground">
                                    Filas
                                </dt>
                                <dd>{{ formatearEntero(l.filas.total) }}</dd>
                            </div>
                            <div>
                                <dt class="text-[11px] text-muted-foreground">
                                    Válidas
                                </dt>
                                <dd class="text-positivo">
                                    {{ formatearEntero(l.filas.validas) }}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-[11px] text-muted-foreground">
                                    Con error
                                </dt>
                                <dd
                                    :class="
                                        l.filas.con_error ? 'text-negativo' : ''
                                    "
                                >
                                    {{ formatearEntero(l.filas.con_error) }}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-[11px] text-muted-foreground">
                                    Aplicadas
                                </dt>
                                <dd>
                                    {{ formatearEntero(l.filas.aplicadas) }}
                                </dd>
                            </div>
                        </dl>
                        <div class="flex w-40 flex-col items-end gap-1">
                            <InsigniaEstado
                                :estado="l.estado"
                                :rol="ESTADOS_LOTE[l.estado]?.rol"
                                :etiqueta="ESTADOS_LOTE[l.estado]?.etiqueta"
                            />
                            <div
                                v-if="enProceso(l)"
                                class="h-1 w-full overflow-hidden rounded-full bg-muted"
                            >
                                <div
                                    class="h-full origin-left rounded-full bg-primary transition-transform duration-(--dur-lenta)"
                                    :style="{
                                        transform: `scaleX(${porcentaje(l) / 100})`,
                                    }"
                                />
                            </div>
                            <span
                                v-else
                                class="text-[11px] text-muted-foreground"
                                ><Fecha :valor="l.creado_en" modo="relativo"
                            /></span>
                        </div>
                        <ChevronRight
                            class="size-4 text-muted-foreground transition-transform duration-(--dur-rapida) group-hover:translate-x-0.5"
                            aria-hidden="true"
                        />
                    </Link>
                </li>
            </TransitionGroup>
            <nav
                v-if="totalPaginas > 1"
                class="flex items-center justify-end gap-2"
                aria-label="Páginas"
            >
                <Button
                    variant="outline"
                    size="sm"
                    :disabled="pagina <= 1"
                    @click="pagina--"
                    ><ChevronLeft
                        class="size-4"
                        aria-hidden="true"
                    />Anterior</Button
                >
                <span class="cifra text-sm text-muted-foreground"
                    >{{ pagina }} de {{ totalPaginas }}</span
                >
                <Button
                    variant="outline"
                    size="sm"
                    :disabled="pagina >= totalPaginas"
                    @click="pagina++"
                    >Siguiente<ChevronRight class="size-4" aria-hidden="true"
                /></Button>
            </nav>
        </template>
    </div>
</template>
