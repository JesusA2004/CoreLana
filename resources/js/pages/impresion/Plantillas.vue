<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { computed, ref, shallowRef, watch } from 'vue';
import { toast } from 'vue-sonner';
import { Building2, Loader2, Plus, ReceiptText } from '@lucide/vue';
import EncabezadoPagina from '@/components/nucleo/EncabezadoPagina.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import { disenoInicial } from '@/components/impresion/estudio';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { useConsulta } from '@/composables/useConsulta';
import { usePermisos } from '@/composables/usePuede';
import { api, ErrorApi } from '@/lib/api';
import {
    etiquetaComprobante,
    impresionApi,
    TIPOS_COMPROBANTE,
} from '@/lib/api/impresion';
import type {
    EstadoPlantilla,
    PlantillaTicket,
    TipoComprobante,
} from '@/lib/api/impresion';
import type { RolEstado } from '@/lib/estados';

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Configuración', href: '/impresion/plantillas' },
            { title: 'Tickets', href: '/impresion/plantillas' },
        ],
    },
});

const { puede } = usePermisos();
const tipo = ref<TipoComprobante | ''>('');
const estado = ref<EstadoPlantilla | ''>('');

const consulta = useConsulta(
    (senal) =>
        impresionApi
            .plantillas(
                {
                    tipo_comprobante: tipo.value || undefined,
                    estado: estado.value || undefined,
                },
                senal,
            )
            .then((r) => r.data),
    { dependencias: [tipo, estado] },
);

const ESTADOS: Record<EstadoPlantilla, { rol: RolEstado; etiqueta: string }> = {
    borrador: { rol: 'pendiente', etiqueta: 'Borrador' },
    publicada: { rol: 'positivo', etiqueta: 'Publicada' },
    archivada: { rol: 'neutro', etiqueta: 'Archivada' },
};

const grupos = computed(() => {
    const mapa = new Map<string, PlantillaTicket[]>();

    for (const p of consulta.datos.value ?? []) {
        mapa.set(p.tipo_comprobante, [
            ...(mapa.get(p.tipo_comprobante) ?? []),
            p,
        ]);
    }

    return TIPOS_COMPROBANTE.filter((t) => mapa.has(t.valor)).map((t) => ({
        ...t,
        plantillas: mapa.get(t.valor) ?? [],
    }));
});

// ---- Nueva plantilla ----
const dialogo = ref(false);
const nuevo = ref<{
    nombre: string;
    tipo: TipoComprobante;
    ancho: 58 | 80;
    sucursal: string;
}>({ nombre: '', tipo: 'pago', ancho: 58, sucursal: '' });
const sucursales = shallowRef<{ uuid: string; nombre: string }[]>([]);
const creando = ref(false);
const campos = ref<Record<string, string>>({});
const errorCrear = shallowRef<unknown>(null);

watch(dialogo, async (v) => {
    if (!v) {
        return;
    }

    nuevo.value = {
        nombre: '',
        tipo: tipo.value || 'pago',
        ancho: 58,
        sucursal: '',
    };
    campos.value = {};
    errorCrear.value = null;

    if (!sucursales.value.length) {
        try {
            sucursales.value = (
                await api.get<{ data: { uuid: string; nombre: string }[] }>(
                    'organizacion/sucursales',
                    { por_pagina: 100 },
                )
            ).data;
        } catch {
            sucursales.value = [];
        }
    }
});

async function crear(): Promise<void> {
    campos.value = {};

    if (!nuevo.value.nombre.trim()) {
        campos.value = { nombre: 'Falta el nombre de la plantilla.' };

        return;
    }

    creando.value = true;
    errorCrear.value = null;

    try {
        const p = (
            await impresionApi.crear({
                nombre: nuevo.value.nombre.trim(),
                tipo_comprobante: nuevo.value.tipo,
                ancho_papel: nuevo.value.ancho,
                sucursal: nuevo.value.sucursal || null,
                diseno: disenoInicial(nuevo.value.ancho),
            })
        ).data;
        toast.success(
            'Plantilla creada. Diseña el ticket y publícalo cuando esté listo.',
        );
        router.visit(`/impresion/plantillas/${p.uuid}`);
    } catch (e) {
        if (e instanceof ErrorApi && e.esValidacion) {
            campos.value = e.campos;
        }

        errorCrear.value = e;
    } finally {
        creando.value = false;
    }
}

const control =
    'h-control w-full rounded-md border border-input bg-card px-3 text-sm focus-visible:outline-2 focus-visible:outline-ring';
</script>

<template>
    <Head title="Tickets" />

    <div class="flex flex-col gap-5 p-4 md:p-6">
        <EncabezadoPagina titulo="Tickets">
            <template #acciones>
                <select
                    v-model="tipo"
                    class="h-9 rounded-md border border-input bg-card px-2.5 text-sm"
                    aria-label="Comprobante"
                >
                    <option value="">Todos los comprobantes</option>
                    <option
                        v-for="t in TIPOS_COMPROBANTE"
                        :key="t.valor"
                        :value="t.valor"
                    >
                        {{ t.etiqueta }}
                    </option>
                </select>
                <select
                    v-model="estado"
                    class="h-9 rounded-md border border-input bg-card px-2.5 text-sm"
                    aria-label="Estado"
                >
                    <option value="">Todos los estados</option>
                    <option value="borrador">Borrador</option>
                    <option value="publicada">Publicada</option>
                    <option value="archivada">Archivada</option>
                </select>
                <Button
                    v-if="puede('impresion.plantilla.crear')"
                    @click="dialogo = true"
                    ><Plus class="size-4" aria-hidden="true" />Nueva
                    plantilla</Button
                >
            </template>
        </EncabezadoPagina>

        <EstadoError
            v-if="consulta.error.value"
            :error="consulta.error.value"
            @reintentar="consulta.recargar"
        />

        <div
            v-else-if="consulta.cargando.value && !consulta.datos.value"
            class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4"
        >
            <div
                v-for="n in 4"
                :key="n"
                class="h-52 animate-pulso rounded-lg bg-muted"
            />
        </div>

        <EstadoVacio
            v-else-if="!grupos.length"
            titulo="Aún no hay plantillas de ticket"
            :icono="ReceiptText"
        >
            <Button
                v-if="puede('impresion.plantilla.crear')"
                @click="dialogo = true"
                ><Plus class="size-4" aria-hidden="true" />Nueva
                plantilla</Button
            >
        </EstadoVacio>

        <section v-for="g in grupos" v-else :key="g.valor" class="space-y-3">
            <h2 class="text-subtitulo">{{ g.etiqueta }}</h2>
            <ul class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                <li
                    v-for="(p, i) in g.plantillas"
                    :key="p.uuid"
                    class="animate-entrar"
                    :style="{ animationDelay: `${Math.min(i, 8) * 35}ms` }"
                >
                    <Link
                        :href="`/impresion/plantillas/${p.uuid}`"
                        class="tarjeta group relative flex h-full flex-col overflow-hidden rounded-lg border bg-card transition-[border-color,box-shadow,transform] duration-(--dur-rapida) hover:-translate-y-0.5 hover:border-primary/40 hover:shadow-e1 focus-visible:outline-2 focus-visible:outline-ring"
                    >
                        <div
                            class="relative flex h-28 justify-center overflow-hidden bg-muted/50 pt-4"
                        >
                            <div
                                class="ticket w-24 rounded-t-[3px] bg-[#fdfdfb] px-2.5 pt-3 shadow-e1 transition-transform duration-(--dur-lenta) ease-(--ease-salida) group-hover:-translate-y-1.5"
                                :class="p.ancho_papel === 80 ? 'w-32' : 'w-24'"
                                aria-hidden="true"
                            >
                                <span
                                    class="mx-auto block h-1.5 w-12 rounded-full bg-neutral-800"
                                />
                                <span
                                    class="mx-auto mt-1.5 block h-1 w-8 rounded-full bg-neutral-400"
                                />
                                <span
                                    class="mt-2.5 block border-t border-dashed border-neutral-400"
                                />
                                <span
                                    v-for="n in 4"
                                    :key="n"
                                    class="mt-1.5 flex justify-between gap-2"
                                >
                                    <span
                                        class="h-1 w-8 rounded-full bg-neutral-400"
                                    /><span
                                        class="h-1 w-5 rounded-full bg-neutral-700"
                                    />
                                </span>
                            </div>
                            <span
                                class="absolute top-2 right-2 rounded-sm bg-card/90 px-1.5 py-0.5 cifra text-[11px]"
                                >{{ p.ancho_papel }} mm</span
                            >
                        </div>
                        <div class="flex flex-1 flex-col gap-2 p-3.5">
                            <div class="flex items-start justify-between gap-2">
                                <p class="leading-tight font-semibold">
                                    {{ p.nombre }}
                                </p>
                                <InsigniaEstado
                                    :estado="p.estado"
                                    :rol="ESTADOS[p.estado].rol"
                                    :etiqueta="ESTADOS[p.estado].etiqueta"
                                />
                            </div>
                            <p
                                class="flex items-center gap-1.5 text-xs text-muted-foreground"
                            >
                                <Building2
                                    class="size-3.5"
                                    aria-hidden="true"
                                />{{ p.sucursal?.nombre ?? 'Toda la empresa' }}
                            </p>
                            <p
                                class="mt-auto flex items-center justify-between text-xs text-muted-foreground"
                            >
                                <span class="cifra">{{
                                    p.version
                                        ? `Versión ${p.version}`
                                        : 'Sin publicar'
                                }}</span>
                                <span
                                    v-if="p.cambios_sin_publicar && p.version"
                                    class="text-info"
                                    >Cambios sin publicar</span
                                >
                                <Fecha
                                    v-else
                                    :valor="p.actualizada_en"
                                    modo="relativo"
                                />
                            </p>
                        </div>
                    </Link>
                </li>
            </ul>
        </section>
    </div>

    <Dialog
        :open="dialogo"
        @update:open="(v: boolean) => !creando && (dialogo = v)"
    >
        <DialogContent class="max-w-md shadow-e2">
            <DialogHeader>
                <DialogTitle>Nueva plantilla</DialogTitle>
                <DialogDescription
                    >{{ etiquetaComprobante(nuevo.tipo) }} ·
                    {{ nuevo.ancho }} mm</DialogDescription
                >
            </DialogHeader>
            <form class="space-y-4" @submit.prevent="crear">
                <div class="space-y-1.5">
                    <label for="pl-nombre" class="text-sm font-medium"
                        >Nombre</label
                    >
                    <input
                        id="pl-nombre"
                        v-model="nuevo.nombre"
                        v-focus
                        maxlength="120"
                        :class="control"
                        :aria-invalid="!!campos.nombre"
                    />
                    <p v-if="campos.nombre" class="text-xs text-negativo">
                        {{ campos.nombre }}
                    </p>
                </div>
                <div class="space-y-1.5">
                    <label for="pl-tipo" class="text-sm font-medium"
                        >Comprobante</label
                    >
                    <select id="pl-tipo" v-model="nuevo.tipo" :class="control">
                        <option
                            v-for="t in TIPOS_COMPROBANTE"
                            :key="t.valor"
                            :value="t.valor"
                        >
                            {{ t.etiqueta }}
                        </option>
                    </select>
                </div>
                <div class="space-y-1.5">
                    <label for="pl-sucursal" class="text-sm font-medium"
                        >Aplica a</label
                    >
                    <select
                        id="pl-sucursal"
                        v-model="nuevo.sucursal"
                        :class="control"
                    >
                        <option value="">Toda la empresa</option>
                        <option
                            v-for="s in sucursales"
                            :key="s.uuid"
                            :value="s.uuid"
                        >
                            {{ s.nombre }}
                        </option>
                    </select>
                    <p v-if="campos.sucursal" class="text-xs text-negativo">
                        {{ campos.sucursal }}
                    </p>
                </div>
                <div class="space-y-1.5">
                    <span class="text-sm font-medium">Ancho del papel</span>
                    <div
                        class="grid grid-cols-2 gap-2"
                        role="radiogroup"
                        aria-label="Ancho del papel"
                    >
                        <button
                            v-for="a in [58, 80] as const"
                            :key="a"
                            type="button"
                            role="radio"
                            :aria-checked="nuevo.ancho === a"
                            class="flex items-end justify-center gap-2 rounded-md border px-3 py-3 transition-colors duration-(--dur-instant)"
                            :class="
                                nuevo.ancho === a
                                    ? 'border-primary bg-primary/8 text-primary'
                                    : 'hover:bg-muted'
                            "
                            @click="nuevo.ancho = a"
                        >
                            <span
                                class="block rounded-t-sm border border-current"
                                :class="a === 58 ? 'h-8 w-5' : 'h-8 w-7'"
                                aria-hidden="true"
                            />
                            <span class="cifra text-sm font-semibold"
                                >{{ a }} mm</span
                            >
                        </button>
                    </div>
                </div>
                <EstadoError
                    v-if="errorCrear && !Object.keys(campos).length"
                    :error="errorCrear"
                    compacto
                />
            </form>
            <DialogFooter>
                <Button
                    variant="outline"
                    :disabled="creando"
                    @click="dialogo = false"
                    >Cancelar</Button
                >
                <Button :disabled="creando" class="min-w-28" @click="crear">
                    <Loader2
                        v-if="creando"
                        class="size-4 animate-spin"
                        aria-hidden="true"
                    />{{ creando ? 'Creando…' : 'Crear' }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
