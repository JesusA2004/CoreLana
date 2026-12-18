<script setup lang="ts">
import { useDebounceFn } from '@vueuse/core';
import { ref, shallowRef } from 'vue';
import { Check, Loader2, Search, X } from '@lucide/vue';
import { mensajeDeError } from '@/lib/api';
import { personasApi } from '@/lib/api/personas';
import type { Persona } from '@/lib/api/personas';

/**
 * Busca una persona por nombre (mínimo 3 letras) y la deja elegida. Se usa al dar de alta un rol
 * (colaborador) sobre una persona que ya existe: la persona nunca se duplica.
 */
const props = defineProps<{ id: string; invalido?: boolean }>();
const elegida = defineModel<Persona | null>({ default: null });

const texto = ref('');
const resultados = shallowRef<Persona[]>([]);
const buscando = ref(false);
const aviso = ref<string | null>(null);
let control: AbortController | null = null;

const buscar = useDebounceFn(async (q: string) => {
    control?.abort();

    if (q.trim().length < 3) {
        resultados.value = [];
        aviso.value = q.trim() ? 'Escribe al menos 3 letras del nombre.' : null;
        buscando.value = false;

        return;
    }

    const actual = new AbortController();
    control = actual;
    buscando.value = true;
    aviso.value = null;

    try {
        const r = await personasApi.buscar(
            { q: q.trim(), por_pagina: 8 },
            actual.signal,
        );

        if (!actual.signal.aborted) {
            resultados.value = r.data;
            aviso.value = r.data.length
                ? null
                : 'No encontramos personas con ese nombre.';
        }
    } catch (e) {
        if (!(e instanceof DOMException && e.name === 'AbortError')) {
            aviso.value = mensajeDeError(e);
        }
    } finally {
        if (control === actual) {
            buscando.value = false;
        }
    }
}, 250);

function alEscribir(e: Event): void {
    texto.value = (e.target as HTMLInputElement).value;
    void buscar(texto.value);
}

function elegir(p: Persona): void {
    elegida.value = p;
    resultados.value = [];
    texto.value = '';
}
</script>

<template>
    <div class="space-y-2">
        <Transition name="desvanecer" mode="out-in">
            <div
                v-if="elegida"
                key="elegida"
                class="flex items-center gap-2 rounded-md border border-primary/40 bg-primary/5 px-3 py-2 text-sm"
            >
                <Check class="size-4 text-primary" aria-hidden="true" />
                <span class="min-w-0 flex-1 truncate font-medium">{{
                    elegida.nombre_completo
                }}</span>
                <span class="clave text-xs text-muted-foreground">{{
                    elegida.fisica?.curp ?? elegida.moral?.rfc ?? ''
                }}</span>
                <button
                    type="button"
                    class="rounded p-0.5 text-muted-foreground hover:bg-muted"
                    aria-label="Elegir otra persona"
                    @click="elegida = null"
                >
                    <X class="size-4" aria-hidden="true" />
                </button>
            </div>
            <div v-else key="buscar" class="relative">
                <Search
                    class="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground"
                    aria-hidden="true"
                />
                <input
                    :id="props.id"
                    :value="texto"
                    type="search"
                    autocomplete="off"
                    placeholder="Nombre de la persona"
                    :aria-invalid="invalido"
                    class="h-9 w-full rounded-md border border-input bg-card pr-8 pl-8 text-sm aria-invalid:border-destructive"
                    @input="alEscribir"
                />
                <Loader2
                    v-if="buscando"
                    class="absolute top-1/2 right-2.5 size-4 -translate-y-1/2 animate-spin text-muted-foreground"
                    aria-hidden="true"
                />
            </div>
        </Transition>
        <TransitionGroup
            v-if="!elegida && resultados.length"
            tag="ul"
            name="lista"
            class="max-h-56 divide-y overflow-y-auto rounded-md border bg-card"
            role="listbox"
        >
            <li
                v-for="p in resultados"
                :key="p.uuid"
                role="option"
                :aria-selected="false"
            >
                <button
                    type="button"
                    class="flex w-full items-center gap-2 px-3 py-2 text-left text-sm hover:bg-muted"
                    @click="elegir(p)"
                >
                    <span class="min-w-0 flex-1 truncate">{{
                        p.nombre_completo
                    }}</span>
                    <span
                        v-if="p.roles.colaborador"
                        class="text-xs text-pendiente"
                        >Ya es colaborador</span
                    >
                    <span class="clave text-xs text-muted-foreground">{{
                        p.fisica?.curp ?? p.moral?.rfc ?? ''
                    }}</span>
                </button>
            </li>
        </TransitionGroup>
        <p
            v-if="!elegida && aviso"
            class="text-xs text-muted-foreground"
            aria-live="polite"
        >
            {{ aviso }}
        </p>
    </div>
</template>
