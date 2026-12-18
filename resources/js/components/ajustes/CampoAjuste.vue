<script setup lang="ts">
import { Eye, EyeOff, TriangleAlert } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import type { Component } from 'vue';

/**
 * Campo de ajustes con etiqueta flotante, ícono, mostrar/ocultar contraseña y aviso de Bloq Mayús.
 * No controlado (Inertia <Form> lee el `name`); `v-model` opcional para medir la contraseña.
 * Error: borde y texto en rojo + sacudida corta (sin sacudida con movimiento reducido).
 */
const modelo = defineModel<string>();

const props = withDefaults(
    defineProps<{
        id: string;
        nombre: string;
        etiqueta: string;
        tipo?: 'text' | 'email' | 'password';
        icono?: Component;
        valorInicial?: string;
        autocompletar?: string;
        error?: string;
        requerido?: boolean;
        maximo?: number;
        reglas?: string;
        describe?: string;
    }>(),
    { tipo: 'text', icono: undefined, valorInicial: '', autocompletar: 'off', error: undefined, maximo: undefined, reglas: undefined, describe: undefined },
);

const visible = ref(false);
const mayusculas = ref(false);
const sacudir = ref(false);
const esContrasena = computed(() => props.tipo === 'password');
const tipoReal = computed(() => (esContrasena.value && visible.value ? 'text' : props.tipo));
const descritoPor = computed(() => [props.error ? `${props.id}-error` : '', props.describe ?? ''].filter(Boolean).join(' ') || undefined);

watch(
    () => props.error,
    (nuevo, anterior) => {
        if (nuevo && nuevo !== anterior) {
            sacudir.value = false;
            requestAnimationFrame(() => (sacudir.value = true));
        }
    },
);

function alEscribir(e: Event): void {
    modelo.value = (e.target as HTMLInputElement).value;
}

function revisarMayusculas(e: KeyboardEvent): void {
    if (esContrasena.value && typeof e.getModifierState === 'function') {
        mayusculas.value = e.getModifierState('CapsLock');
    }
}
</script>

<template>
    <div class="space-y-1.5">
        <div
            :class="[
                'campo group relative flex h-14 items-center rounded-lg border bg-background transition-[border-color,box-shadow] duration-(--dur-rapida)',
                error ? 'border-negativo ring-2 ring-negativo/15' : 'border-input focus-within:border-primary focus-within:ring-2 focus-within:ring-primary/15',
                { sacudir },
            ]"
            @animationend="sacudir = false"
        >
            <component
                :is="icono"
                v-if="icono"
                :class="['ml-3.5 size-4 shrink-0 transition-colors duration-(--dur-rapida)', error ? 'text-negativo' : 'text-muted-foreground group-focus-within:text-primary']"
                :stroke-width="1.75"
                aria-hidden="true"
            />
            <div class="relative h-full min-w-0 flex-1">
                <input
                    :id="id"
                    :name="nombre"
                    :type="tipoReal"
                    :value="modelo ?? valorInicial"
                    :autocomplete="autocompletar"
                    :required="requerido"
                    :maxlength="maximo"
                    :passwordrules="reglas"
                    :aria-invalid="Boolean(error)"
                    :aria-describedby="descritoPor"
                    placeholder=" "
                    spellcheck="false"
                    class="peer h-full w-full bg-transparent px-3 pt-5 pb-1.5 text-[15px] outline-none"
                    @input="alEscribir"
                    @keyup="revisarMayusculas"
                    @keydown="revisarMayusculas"
                />
                <label
                    :for="id"
                    :class="[
                        'pointer-events-none absolute top-1/2 left-3 origin-left -translate-y-1/2 text-[15px] text-muted-foreground transition-transform duration-(--dur-rapida) ease-(--ease-salida)',
                        'peer-focus:-translate-y-[1.15rem] peer-focus:scale-[0.78] peer-focus:text-primary',
                        'peer-[:not(:placeholder-shown)]:-translate-y-[1.15rem] peer-[:not(:placeholder-shown)]:scale-[0.78]',
                        error ? 'text-negativo peer-focus:text-negativo' : '',
                    ]"
                >
                    {{ etiqueta }}
                </label>
            </div>
            <button
                v-if="esContrasena"
                type="button"
                class="mr-2 flex size-9 items-center justify-center rounded-md text-muted-foreground transition-colors hover:bg-muted hover:text-foreground"
                :aria-label="visible ? 'Ocultar contraseña' : 'Mostrar contraseña'"
                :aria-pressed="visible"
                @click="visible = !visible"
            >
                <EyeOff v-if="visible" class="size-4" aria-hidden="true" />
                <Eye v-else class="size-4" aria-hidden="true" />
            </button>
        </div>
        <Transition name="deslizar">
            <p v-if="error" :id="`${id}-error`" class="flex items-center gap-1.5 text-sm text-negativo">
                <TriangleAlert class="size-3.5 shrink-0" aria-hidden="true" />
                {{ error }}
            </p>
            <p v-else-if="mayusculas" class="text-sm text-pendiente" role="status">Tienes activadas las mayúsculas.</p>
        </Transition>
    </div>
</template>
