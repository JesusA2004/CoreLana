<script setup lang="ts">
import { useDebounceFn } from '@vueuse/core';
import { computed, reactive, ref, watch } from 'vue';
import { Loader2, Search } from '@lucide/vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import Monto from '@/components/nucleo/Monto.vue';
import { Button } from '@/components/ui/button';
import { creditosApi } from '@/lib/api/servicios';
import type { Credito } from '@/lib/api/tipos';
import type { FiltroTraspaso } from '@/lib/api/traspasos';
import { humanizar, rolPorDiasAtraso } from '@/lib/estados';
import { formatearEntero } from '@/lib/formato';

/**
 * Cartera del origen con filtros (nombre, número de contrato, estado, días de atraso) y
 * selección uno a uno. En modo `filtro`/`todos` solo muestra la vista previa: el backend
 * resuelve el universo al crear el traspaso.
 */
const props = defineProps<{
    modo: 'seleccion' | 'filtro' | 'todos';
    rutaUuid: string | null;
    gestorUuid: string | null;
}>();

const seleccion = defineModel<string[]>('seleccion', { required: true });
const filtro = defineModel<FiltroTraspaso>('filtro', { required: true });

const ESTADOS = ['vigente', 'vencido', 'reestructurado', 'pendiente_desembolso'];
const campos = reactive({ nombre: '', numero_contrato: '', estado: '', min: '', max: '' });
const filas = ref<Credito[]>([]);
const siguiente = ref<string | null>(null);
const cargando = ref(false);
const error = ref<unknown>(null);
let control: AbortController | null = null;

const usaFiltros = computed(() => props.modo !== 'todos');

function filtroActual(): FiltroTraspaso {
    const f: FiltroTraspaso = {};

    if (!usaFiltros.value) {
        return f;
    }

    if (campos.nombre.trim().length >= 3) {
        f.nombre = campos.nombre.trim();
    }

    if (campos.numero_contrato.trim()) {
        f.numero_contrato = campos.numero_contrato.trim().toUpperCase();
    }

    if (campos.estado) {
        f.estado = [campos.estado];
    }

    if (campos.min !== '' && Number.isInteger(Number(campos.min))) {
        f.dias_atraso_min = Number(campos.min);
    }

    if (campos.max !== '' && Number.isInteger(Number(campos.max))) {
        f.dias_atraso_max = Number(campos.max);
    }

    return f;
}

async function cargar(continuar = false): Promise<void> {
    if (!props.rutaUuid && !props.gestorUuid) {
        filas.value = [];
        siguiente.value = null;

        return;
    }

    control?.abort();
    const actual = new AbortController();
    control = actual;
    cargando.value = true;
    error.value = null;
    const f = filtroActual();

    try {
        const r = await creditosApi.listar(
            {
                ruta: props.rutaUuid ?? undefined,
                gestor: props.rutaUuid ? undefined : (props.gestorUuid ?? undefined),
                nombre: f.nombre,
                numero_contrato: f.numero_contrato ? `${f.numero_contrato}*` : undefined,
                estado: f.estado,
                dias_atraso_min: f.dias_atraso_min,
                dias_atraso_max: f.dias_atraso_max,
                por_pagina: 50,
                cursor: continuar ? (siguiente.value ?? undefined) : undefined,
            },
            actual.signal,
        );
        const meta = (r.meta ?? {}) as Record<string, unknown>;
        filas.value = continuar ? [...filas.value, ...r.data] : r.data;
        siguiente.value = typeof meta.siguiente === 'string' ? meta.siguiente : (r.siguiente ?? null);
        filtro.value = f;
    } catch (e) {
        if (!(e instanceof DOMException && e.name === 'AbortError')) {
            error.value = e;
        }
    } finally {
        if (control === actual) {
            cargando.value = false;
        }
    }
}

const recargarSuave = useDebounceFn(() => void cargar(), 300);

watch(() => [props.rutaUuid, props.gestorUuid, props.modo], () => void cargar(), { immediate: true });
watch(campos, () => recargarSuave());

const marcados = computed(() => new Set(seleccion.value));
const todosVisiblesMarcados = computed(() => filas.value.length > 0 && filas.value.every((c) => marcados.value.has(c.uuid)));

function alternar(uuid: string): void {
    seleccion.value = marcados.value.has(uuid) ? seleccion.value.filter((u) => u !== uuid) : [...seleccion.value, uuid];
}

function alternarVisibles(): void {
    if (todosVisiblesMarcados.value) {
        const visibles = new Set(filas.value.map((c) => c.uuid));
        seleccion.value = seleccion.value.filter((u) => !visibles.has(u));
    } else {
        seleccion.value = [...new Set([...seleccion.value, ...filas.value.map((c) => c.uuid)])];
    }
}
</script>

<template>
    <div class="space-y-3">
        <div v-if="usaFiltros" class="grid gap-2 sm:grid-cols-2 lg:grid-cols-5">
            <label class="relative lg:col-span-2">
                <span class="sr-only">Nombre del cliente</span>
                <Search class="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground" aria-hidden="true" />
                <input v-model="campos.nombre" class="h-control w-full rounded-md border border-input bg-card pr-3 pl-8 text-sm" placeholder="Nombre del cliente" />
            </label>
            <label>
                <span class="sr-only">Número de contrato</span>
                <input v-model="campos.numero_contrato" class="clave h-control w-full rounded-md border border-input bg-card px-3 text-sm uppercase placeholder:font-sans placeholder:normal-case" placeholder="Contrato" maxlength="21" />
            </label>
            <label>
                <span class="sr-only">Estado</span>
                <select v-model="campos.estado" class="h-control w-full rounded-md border border-input bg-card px-2 text-sm">
                    <option value="">Cualquier estado</option>
                    <option v-for="e in ESTADOS" :key="e" :value="e">{{ humanizar(e) }}</option>
                </select>
            </label>
            <div class="flex items-center gap-1.5">
                <label class="flex-1">
                    <span class="sr-only">Días de atraso desde</span>
                    <input v-model="campos.min" type="number" min="0" inputmode="numeric" class="cifra h-control w-full rounded-md border border-input bg-card px-2 text-sm" placeholder="Atraso desde" />
                </label>
                <span class="text-muted-foreground" aria-hidden="true">–</span>
                <label class="flex-1">
                    <span class="sr-only">Días de atraso hasta</span>
                    <input v-model="campos.max" type="number" min="0" inputmode="numeric" class="cifra h-control w-full rounded-md border border-input bg-card px-2 text-sm" placeholder="hasta" />
                </label>
            </div>
        </div>

        <div class="flex items-center gap-2 text-sm">
            <template v-if="modo === 'seleccion'">
                <span class="cifra font-medium">{{ formatearEntero(seleccion.length) }} seleccionados</span>
                <Button v-if="seleccion.length" variant="ghost" size="sm" @click="seleccion = []">Quitar selección</Button>
            </template>
            <span v-else class="text-muted-foreground">
                {{ modo === 'todos' ? 'Se traspasa toda la cartera del origen.' : 'Se traspasan los créditos que cumplan los filtros.' }}
                Vista previa:
                <span class="cifra font-medium text-foreground">{{ formatearEntero(filas.length) }}{{ siguiente ? '+' : '' }}</span>
            </span>
            <Loader2 v-if="cargando" class="ml-auto size-4 animate-spin text-muted-foreground" aria-hidden="true" />
        </div>

        <EstadoError v-if="error" :error="error" compacto @reintentar="cargar()" />
        <p v-else-if="!rutaUuid && !gestorUuid" class="rounded-md border border-dashed p-6 text-center text-sm text-muted-foreground">
            Elige la ruta o el gestor de origen.
        </p>
        <p v-else-if="!cargando && filas.length === 0" class="rounded-md border border-dashed p-6 text-center text-sm text-muted-foreground">
            No hay créditos con estos datos.
        </p>
        <div v-else class="max-h-[22rem] overflow-y-auto rounded-md border">
            <table class="w-full text-tabla">
                <thead class="sticky top-0 z-10 border-b bg-card text-left text-meta text-muted-foreground">
                    <tr>
                        <th v-if="modo === 'seleccion'" class="w-10 px-3 py-2">
                            <input type="checkbox" class="size-4 accent-(--primary)" :checked="todosVisiblesMarcados" aria-label="Seleccionar los visibles" @change="alternarVisibles" />
                        </th>
                        <th class="px-3 py-2 font-medium">Contrato</th>
                        <th class="px-3 py-2 font-medium">Cliente</th>
                        <th class="px-3 py-2 font-medium">Estado</th>
                        <th class="px-3 py-2 text-right font-medium">Atraso</th>
                        <th class="px-3 py-2 text-right font-medium">Saldo</th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="c in filas"
                        :key="c.uuid"
                        class="h-fila border-b last:border-0 transition-colors duration-(--dur-instant)"
                        :class="[modo === 'seleccion' ? 'cursor-pointer hover:bg-muted/50' : '', marcados.has(c.uuid) ? 'bg-primary/5' : '']"
                        @click="modo === 'seleccion' && alternar(c.uuid)"
                    >
                        <td v-if="modo === 'seleccion'" class="px-3">
                            <input type="checkbox" class="size-4 accent-(--primary)" :checked="marcados.has(c.uuid)" :aria-label="`Seleccionar ${c.numero_contrato}`" @click.stop @change="alternar(c.uuid)" />
                        </td>
                        <td class="clave px-3">{{ c.numero_contrato }}</td>
                        <td class="max-w-48 truncate px-3">{{ c.cliente?.nombre ?? '—' }}</td>
                        <td class="px-3"><InsigniaEstado :estado="c.estado" /></td>
                        <td class="px-3 text-right">
                            <InsigniaEstado
                                :estado="String(c.saldo?.dias_atraso ?? 0)"
                                :rol="rolPorDiasAtraso(c.saldo?.dias_atraso ?? 0)"
                                :etiqueta="(c.saldo?.dias_atraso ?? 0) > 0 ? `${c.saldo?.dias_atraso} d` : 'Al día'"
                            />
                        </td>
                        <td class="px-3 text-right"><Monto :valor="c.saldo?.saldo_total ?? null" /></td>
                    </tr>
                </tbody>
            </table>
            <div v-if="siguiente" class="border-t p-2 text-center">
                <Button variant="ghost" size="sm" :disabled="cargando" @click="cargar(true)">Cargar más</Button>
            </div>
        </div>
    </div>
</template>
