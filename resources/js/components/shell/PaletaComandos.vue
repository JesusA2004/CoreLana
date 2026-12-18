<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { useDebounceFn, useMagicKeys, whenever } from '@vueuse/core';
import { computed, nextTick, ref, watch } from 'vue';
import { CornerDownLeft, Landmark, Loader2, Search } from '@lucide/vue';
import Monto from '@/components/nucleo/Monto.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import { Dialog, DialogContent, DialogDescription, DialogTitle } from '@/components/ui/dialog';
import { tienePermiso } from '@/composables/usePuede';
import { creditosApi } from '@/lib/api/servicios';
import type { Credito } from '@/lib/api/tipos';
import { navegacionPermitida } from '@/lib/navegacion';
import type { EntradaNavegacion } from '@/lib/navegacion';

/**
 * Paleta de comandos (Ctrl/⌘+K): navegar a módulos permitidos y buscar créditos por número de
 * contrato (prefijo) o por nombre del cliente. No hay endpoint de búsqueda global todavía: se usa
 * GET /api/v1/creditos?numero_contrato=X* y ?nombre=.
 */
const pagina = usePage();
const abierta = ref(false);
const texto = ref('');
const indice = ref(0);
const creditos = ref<Credito[]>([]);
const buscando = ref(false);
const entrada = ref<HTMLInputElement | null>(null);
let control: AbortController | null = null;

const permisos = computed(() => pagina.props.auth?.permisos ?? []);
const superadmin = computed(() => pagina.props.auth?.usuario?.es_superadministrador === true);
const puedeCreditos = computed(() => tienePermiso(permisos.value, 'creditos.credito.ver', superadmin.value));

const teclas = useMagicKeys({
    passive: false,
    onEventFired(e) {
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 'k' && e.type === 'keydown') {
            e.preventDefault();
        }
    },
});
whenever(teclas['Ctrl+K']!, () => (abierta.value = !abierta.value));
whenever(teclas['Meta+K']!, () => (abierta.value = !abierta.value));

const destinos = computed<EntradaNavegacion[]>(() => {
    const q = normalizar(texto.value);
    const todas = navegacionPermitida(permisos.value, superadmin.value).flatMap((g) => g.entradas);

    if (!q) {
        return todas;
    }

    return todas.filter((e) => normalizar([e.titulo, ...(e.palabras ?? [])].join(' ')).includes(q));
});

type Resultado = { tipo: 'destino'; destino: EntradaNavegacion } | { tipo: 'credito'; credito: Credito };

const resultados = computed<Resultado[]>(() => [
    ...destinos.value.map((d) => ({ tipo: 'destino' as const, destino: d })),
    ...creditos.value.map((c) => ({ tipo: 'credito' as const, credito: c })),
]);

function normalizar(v: string): string {
    return v
        .normalize('NFD')
        .replace(/[\u0300-\u036f]/g, '')
        .toLowerCase()
        .trim();
}

const buscarCreditos = useDebounceFn(async (q: string) => {
    control?.abort();

    if (!puedeCreditos.value || q.length < 3) {
        creditos.value = [];
        buscando.value = false;

        return;
    }

    const actual = new AbortController();
    control = actual;
    buscando.value = true;

    const esContrato = /^[A-Za-z0-9]+$/.test(q) && /\d/.test(q);

    try {
        const r = await creditosApi.listar(
            esContrato ? { numero_contrato: `${q.toUpperCase()}*`, por_pagina: 8 } : { nombre: q, por_pagina: 8 },
            actual.signal,
        );
        creditos.value = r.data;
    } catch {
        creditos.value = [];
    } finally {
        if (control === actual) {
            buscando.value = false;
        }
    }
}, 200);

watch(texto, (v) => {
    indice.value = 0;
    void buscarCreditos(v.trim());
});

watch(abierta, async (v) => {
    if (v) {
        texto.value = '';
        creditos.value = [];
        await nextTick();
        entrada.value?.focus();
    }
});

function ir(r: Resultado | undefined): void {
    if (!r) {
        return;
    }

    abierta.value = false;
    router.visit(r.tipo === 'destino' ? r.destino.href : `/creditos/${r.credito.uuid}`);
}

function teclado(e: KeyboardEvent): void {
    if (e.key === 'ArrowDown') {
        indice.value = Math.min(indice.value + 1, resultados.value.length - 1);
        e.preventDefault();
    } else if (e.key === 'ArrowUp') {
        indice.value = Math.max(indice.value - 1, 0);
        e.preventDefault();
    } else if (e.key === 'Enter') {
        ir(resultados.value[indice.value]);
        e.preventDefault();
    }
}

defineExpose({ abrir: () => (abierta.value = true) });
</script>

<template>
    <Dialog v-model:open="abierta">
        <DialogContent class="top-[18%] max-w-xl translate-y-0 gap-0 overflow-hidden p-0 shadow-e2" :show-close-button="false">
            <DialogTitle class="sr-only">Buscar o ir a…</DialogTitle>
            <DialogDescription class="sr-only">
                Escribe un módulo, un número de contrato o el nombre de un cliente. Usa las flechas y Enter.
            </DialogDescription>
            <div class="flex items-center gap-2 border-b px-3">
                <Search class="size-4 text-muted-foreground" aria-hidden="true" />
                <input
                    ref="entrada"
                    v-model="texto"
                    class="h-12 flex-1 bg-transparent text-sm outline-none placeholder:text-muted-foreground"
                    placeholder="Ir a un módulo, número de contrato o nombre del cliente…"
                    role="combobox"
                    aria-expanded="true"
                    aria-controls="paleta-resultados"
                    :aria-activedescendant="resultados.length ? `paleta-op-${indice}` : undefined"
                    @keydown="teclado"
                />
                <Loader2 v-if="buscando" class="size-4 animate-spin text-muted-foreground" aria-label="Buscando" />
                <kbd class="clave rounded-sm border px-1.5 text-[10px] text-muted-foreground">Esc</kbd>
            </div>
            <ul id="paleta-resultados" role="listbox" class="max-h-96 overflow-y-auto p-1.5">
                <li v-if="resultados.length === 0" class="px-3 py-8 text-center text-muted-foreground">
                    {{ texto.length >= 3 && !buscando ? 'Sin coincidencias.' : 'Escribe para buscar.' }}
                </li>
                <template v-for="(r, i) in resultados" :key="r.tipo === 'destino' ? r.destino.href : r.credito.uuid">
                    <li
                        v-if="r.tipo === 'credito' && (i === 0 || resultados[i - 1].tipo !== 'credito')"
                        class="text-meta px-2.5 pt-3 pb-1 text-muted-foreground"
                        role="presentation"
                    >
                        Créditos
                    </li>
                    <li
                        v-else-if="i === 0 && r.tipo === 'destino'"
                        class="text-meta px-2.5 pt-2 pb-1 text-muted-foreground"
                        role="presentation"
                    >
                        Ir a
                    </li>
                    <li
                        :id="`paleta-op-${i}`"
                        role="option"
                        :aria-selected="i === indice"
                        :class="[
                            'flex cursor-pointer items-center gap-3 rounded-md px-2.5 py-2 transition-colors duration-(--dur-instant)',
                            i === indice ? 'bg-accent text-accent-foreground' : '',
                        ]"
                        @mouseenter="indice = i"
                        @click="ir(r)"
                    >
                        <template v-if="r.tipo === 'destino'">
                            <component :is="r.destino.icono" class="size-4 text-muted-foreground" aria-hidden="true" />
                            <span class="flex-1">{{ r.destino.titulo }}</span>
                            <kbd v-if="r.destino.atajo" class="clave text-[10px] text-muted-foreground">{{ r.destino.atajo }}</kbd>
                        </template>
                        <template v-else>
                            <Landmark class="size-4 text-muted-foreground" aria-hidden="true" />
                            <span class="min-w-0 flex-1">
                                <span class="clave mr-2 font-medium">{{ r.credito.numero_contrato }}</span>
                                <span class="truncate text-muted-foreground">{{ r.credito.cliente?.nombre }}</span>
                            </span>
                            <InsigniaEstado :estado="r.credito.estado" />
                            <Monto v-if="r.credito.saldo" :valor="r.credito.saldo.saldo_total" class="text-xs" />
                        </template>
                        <CornerDownLeft v-if="i === indice" class="size-3.5 text-muted-foreground" aria-hidden="true" />
                    </li>
                </template>
            </ul>
        </DialogContent>
    </Dialog>
</template>
