<script setup lang="ts" generic="T extends object">
import { computed, ref } from 'vue';
import { ChevronLeft, ChevronRight, Columns3, FilterX, Search } from '@lucide/vue';
import { onKeyStroke, useStorage } from '@vueuse/core';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import Monto from '@/components/nucleo/Monto.vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuCheckboxItem,
    DropdownMenuContent,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { formatearEntero, formatearPorcentaje } from '@/lib/formato';
import { leerRuta } from './tipos';
import type { Columna, DefinicionFiltro, ValoresFiltro } from './tipos';

/**
 * TablaDatos (docs/diseno-ui.md §4): presentacional, paginación por cursor en servidor.
 * El estado (filas, cursores, filtros) vive en `useTablaCursor`; esta pieza solo dibuja.
 * - Siempre ofrece búsqueda por número de contrato (`filtroContrato`), salvo que se pase `null`.
 * - Selector de columnas persistido por `idTabla` en localStorage.
 * - Estados: cargando (esqueleto de filas), vacío, sin resultados de filtro, error.
 * - Teclado: `/` enfoca la búsqueda; ↑/↓ entre filas; Enter abre el detalle.
 */
const props = withDefaults(
    defineProps<{
        idTabla: string;
        columnas: Columna<T>[];
        filas: T[];
        cargando?: boolean;
        error?: unknown;
        filtros?: ValoresFiltro;
        definicionesFiltro?: DefinicionFiltro[];
        /** Clave del parámetro de búsqueda por contrato; `null` para ocultarlo. */
        filtroContrato?: string | null;
        pagina?: number;
        haySiguiente?: boolean;
        hayAnterior?: boolean;
        claveFila?: (fila: T) => string;
        tituloVacio?: string;
        descripcionVacio?: string;
        seleccionable?: boolean;
        etiqueta?: string;
    }>(),
    {
        cargando: false,
        filtros: () => ({}),
        definicionesFiltro: () => [],
        filtroContrato: 'numero_contrato',
        pagina: 1,
        haySiguiente: false,
        hayAnterior: false,
        claveFila: undefined,
        tituloVacio: 'Sin registros',
        descripcionVacio: undefined,
        seleccionable: true,
        etiqueta: undefined,
    },
);

const emit = defineEmits<{
    filtrar: [clave: string, valor: string];
    limpiarFiltros: [];
    siguiente: [];
    anterior: [];
    reintentar: [];
    seleccionar: [fila: T];
}>();

const ocultas = useStorage<string[]>(
    `corelana.tabla.${props.idTabla}.ocultas`,
    props.columnas.filter((c) => c.visible === false).map((c) => c.clave),
);

const visibles = computed(() => props.columnas.filter((c) => !ocultas.value.includes(c.clave)));

function alternarColumna(clave: string, mostrar: boolean): void {
    ocultas.value = mostrar ? ocultas.value.filter((c) => c !== clave) : [...ocultas.value, clave];
}

const hayFiltros = computed(() => Object.values(props.filtros).some((v) => v !== '' && v !== undefined));
const busqueda = ref<HTMLInputElement | null>(null);

onKeyStroke('/', (e) => {
    const destino = e.target as HTMLElement | null;

    if (destino && (['INPUT', 'TEXTAREA', 'SELECT'].includes(destino.tagName) || destino.isContentEditable)) {
        return;
    }

    e.preventDefault();
    busqueda.value?.focus();
});

function valorDe(fila: T, col: Columna<T>): unknown {
    return col.valor ? col.valor(fila) : leerRuta(fila, col.clave);
}

function cadena(fila: T, col: Columna<T>): string | null {
    const v = valorDe(fila, col);

    return v === null || v === undefined ? null : String(v);
}

function monedaDe(fila: T, col: Columna<T>): string {
    if (typeof col.moneda === 'function') {
        return col.moneda(fila) ?? 'MXN';
    }

    const propia = (fila as Record<string, unknown>).moneda;

    return col.moneda ?? (typeof propia === 'string' ? propia : 'MXN');
}

function alineacion(col: Columna<T>): string {
    const alinear =
        col.alinear ?? (['monto', 'entero', 'porcentaje'].includes(col.tipo ?? '') ? 'derecha' : 'izquierda');

    return alinear === 'derecha' ? 'text-right' : alinear === 'centro' ? 'text-center' : 'text-left';
}

function texto(valor: unknown): string {
    return valor === null || valor === undefined || valor === '' ? '—' : String(valor);
}

function claveDe(fila: T, i: number): string {
    if (props.claveFila) {
        return props.claveFila(fila);
    }

    const uuid = (fila as Record<string, unknown>).uuid;

    return typeof uuid === 'string' ? uuid : String(i);
}

function moverFoco(e: KeyboardEvent, i: number): void {
    const filas = (e.currentTarget as HTMLElement).parentElement?.querySelectorAll<HTMLElement>('tr[data-fila]');
    const destino = e.key === 'ArrowDown' ? i + 1 : i - 1;

    filas?.[Math.max(0, Math.min(destino, filas.length - 1))]?.focus();
    e.preventDefault();
}

function valorFiltro(clave: string): string {
    return props.filtros[clave] ?? '';
}

function alEscribir(clave: string, e: Event, mayusculas = false): void {
    const v = (e.target as HTMLInputElement | HTMLSelectElement).value;
    emit('filtrar', clave, mayusculas ? v.toUpperCase() : v);
}
</script>

<template>
    <section class="flex min-w-0 flex-col gap-3" :aria-label="etiqueta">
        <div class="flex flex-wrap items-center gap-2">
            <div v-if="filtroContrato" class="relative w-full max-w-xs">
                <Search
                    class="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground"
                    aria-hidden="true"
                />
                <input
                    ref="busqueda"
                    type="search"
                    :value="valorFiltro(filtroContrato)"
                    class="clave h-control w-full rounded-md border border-input bg-card pr-8 pl-8 text-sm uppercase placeholder:font-sans placeholder:normal-case placeholder:text-muted-foreground"
                    placeholder="Número de contrato"
                    aria-label="Buscar por número de contrato"
                    aria-keyshortcuts="/"
                    data-filtro="contrato"
                    @input="(e) => alEscribir(filtroContrato!, e, true)"
                />
                <kbd
                    class="clave pointer-events-none absolute top-1/2 right-2 -translate-y-1/2 rounded-sm border px-1 text-[10px] text-muted-foreground"
                    aria-hidden="true"
                    >/</kbd
                >
            </div>

            <template v-for="f in definicionesFiltro" :key="f.clave">
                <select
                    v-if="f.tipo === 'seleccion'"
                    :value="valorFiltro(f.clave)"
                    :aria-label="f.etiqueta"
                    class="h-control rounded-md border border-input bg-card px-2 text-sm"
                    @change="(e) => alEscribir(f.clave, e)"
                >
                    <option value="">{{ f.etiqueta }}: todos</option>
                    <option v-for="o in f.opciones ?? []" :key="o.valor" :value="o.valor">{{ o.etiqueta }}</option>
                </select>
                <label v-else-if="f.tipo === 'fecha'" class="flex items-center gap-1.5 text-xs text-muted-foreground">
                    {{ f.etiqueta }}
                    <input
                        type="date"
                        :value="valorFiltro(f.clave)"
                        class="h-control rounded-md border border-input bg-card px-2 text-sm text-foreground"
                        @change="(e) => alEscribir(f.clave, e)"
                    />
                </label>
                <input
                    v-else
                    type="search"
                    :value="valorFiltro(f.clave)"
                    class="h-control w-52 rounded-md border border-input bg-card px-3 text-sm placeholder:text-muted-foreground"
                    :placeholder="f.marcador ?? f.etiqueta"
                    :aria-label="f.etiqueta"
                    @input="(e) => alEscribir(f.clave, e)"
                />
            </template>

            <slot name="filtros" />

            <Button v-if="hayFiltros" variant="ghost" size="sm" @click="emit('limpiarFiltros')">
                <FilterX class="size-4" aria-hidden="true" />
                Limpiar
            </Button>

            <div class="ml-auto flex items-center gap-2">
                <slot name="acciones" />
                <DropdownMenu>
                    <DropdownMenuTrigger as-child>
                        <Button variant="outline" size="sm">
                            <Columns3 class="size-4" aria-hidden="true" />
                            Columnas
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end" class="w-56">
                        <DropdownMenuLabel>Columnas visibles</DropdownMenuLabel>
                        <DropdownMenuSeparator />
                        <DropdownMenuCheckboxItem
                            v-for="c in columnas.filter((x) => x.ocultable !== false)"
                            :key="c.clave"
                            :model-value="!ocultas.includes(c.clave)"
                            @update:model-value="(v: boolean) => alternarColumna(c.clave, v)"
                            @select.prevent
                        >
                            {{ c.etiqueta }}
                        </DropdownMenuCheckboxItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            </div>
        </div>

        <EstadoError v-if="error" :error="error" @reintentar="emit('reintentar')" />

        <div v-else class="relative overflow-x-auto rounded-md border bg-card">
            <table class="w-full border-collapse text-tabla" :aria-busy="cargando">
                <thead class="sticky top-0 z-10 bg-card">
                    <tr class="border-b">
                        <th
                            v-for="c in visibles"
                            :key="c.clave"
                            scope="col"
                            :class="['text-meta h-9 px-3 whitespace-nowrap text-muted-foreground', alineacion(c)]"
                            :style="c.ancho ? { width: c.ancho } : undefined"
                        >
                            {{ c.etiqueta }}
                        </th>
                    </tr>
                </thead>
                <tbody v-if="cargando && filas.length === 0">
                    <tr v-for="n in 6" :key="n" class="h-fila border-b last:border-0" data-esqueleto>
                        <td v-for="c in visibles" :key="c.clave" class="px-3">
                            <div
                                class="h-3 animate-pulso rounded-sm bg-muted"
                                :style="{ width: `${40 + ((n * 17) % 50)}%` }"
                            />
                        </td>
                    </tr>
                </tbody>
                <TransitionGroup
                    v-else-if="filas.length > 0"
                    tag="tbody"
                    name="lista"
                    :class="cargando ? 'opacity-60 transition-opacity' : ''"
                >
                    <tr
                        v-for="(fila, i) in filas"
                        :key="claveDe(fila, i)"
                        data-fila
                        :tabindex="seleccionable ? 0 : undefined"
                        :class="[
                            'h-fila border-b transition-colors duration-(--dur-instant) last:border-0',
                            seleccionable &&
                                'cursor-pointer hover:bg-muted/70 focus-visible:bg-muted focus-visible:outline-none',
                        ]"
                        @click="seleccionable && emit('seleccionar', fila)"
                        @keydown.enter="seleccionable && emit('seleccionar', fila)"
                        @keydown.down="(e: KeyboardEvent) => moverFoco(e, i)"
                        @keydown.up="(e: KeyboardEvent) => moverFoco(e, i)"
                    >
                        <td v-for="c in visibles" :key="c.clave" :class="['px-3 py-1', alineacion(c)]">
                            <slot :name="`celda-${c.clave}`" :fila="fila" :valor="valorDe(fila, c)">
                                <Monto v-if="c.tipo === 'monto'" :valor="cadena(fila, c)" :moneda="monedaDe(fila, c)" />
                                <Fecha v-else-if="c.tipo === 'fecha'" :valor="cadena(fila, c)" />
                                <Fecha v-else-if="c.tipo === 'fecha_hora'" :valor="cadena(fila, c)" modo="fecha_hora" />
                                <InsigniaEstado v-else-if="c.tipo === 'estado'" :estado="cadena(fila, c)" />
                                <span v-else-if="c.tipo === 'clave'" class="clave">{{ texto(valorDe(fila, c)) }}</span>
                                <span v-else-if="c.tipo === 'entero'" class="cifra">{{
                                    formatearEntero(cadena(fila, c))
                                }}</span>
                                <span v-else-if="c.tipo === 'porcentaje'" class="cifra">{{
                                    formatearPorcentaje(cadena(fila, c))
                                }}</span>
                                <span v-else>{{ texto(valorDe(fila, c)) }}</span>
                            </slot>
                        </td>
                    </tr>
                </TransitionGroup>
            </table>

            <div v-if="!cargando && filas.length === 0" data-estado="vacio">
                <slot name="vacio">
                    <EstadoVacio
                        v-if="hayFiltros"
                        titulo="Sin resultados con estos filtros"
                        descripcion="Cambia o limpia los filtros para ver más registros."
                    >
                        <Button variant="outline" size="sm" @click="emit('limpiarFiltros')">Limpiar filtros</Button>
                    </EstadoVacio>
                    <EstadoVacio v-else :titulo="tituloVacio" :descripcion="descripcionVacio" />
                </slot>
            </div>
        </div>

        <nav
            v-if="!error && (hayAnterior || haySiguiente)"
            class="flex items-center justify-end gap-2 text-muted-foreground"
            aria-label="Paginación"
        >
            <span class="cifra text-xs" aria-live="polite">Página {{ pagina }}</span>
            <Button variant="outline" size="sm" :disabled="!hayAnterior || cargando" @click="emit('anterior')">
                <ChevronLeft class="size-4" aria-hidden="true" />
                Anterior
            </Button>
            <Button variant="outline" size="sm" :disabled="!haySiguiente || cargando" @click="emit('siguiente')">
                Siguiente
                <ChevronRight class="size-4" aria-hidden="true" />
            </Button>
        </nav>
    </section>
</template>
