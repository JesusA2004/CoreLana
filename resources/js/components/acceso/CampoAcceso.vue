<script setup lang="ts">
import { computed, ref, useId, watch } from 'vue';
import type { Component } from 'vue';
import { Eye, EyeOff, TriangleAlert } from '@lucide/vue';
import MarcaValida from '@/components/acceso/MarcaValida.vue';

/**
 * Campo de acceso con etiqueta flotante (un <label for> real que se encoge al enfocar o al
 * tener texto), ícono, mostrar/ocultar contraseña y aviso de Bloq Mayús. Estados animados:
 * inválido (borde y línea en rojo + sacudida corta) y válido (palomita que se dibuja).
 * Permite pegar (WCAG 3.3.8). Idea de etiqueta flotante tomada de Dasti (FloatInput).
 */
const modelo = defineModel<string>({ default: '' });

const props = withDefaults(
    defineProps<{
        etiqueta: string;
        nombre: string;
        icono?: Component;
        tipo?: 'email' | 'password' | 'text';
        autocompletar?: string;
        error?: string | null;
        valido?: boolean;
        enfocar?: boolean;
        soloLectura?: boolean;
        reglas?: string;
        maximo?: number;
    }>(),
    { icono: undefined, tipo: 'text', autocompletar: 'off', error: null, reglas: undefined, maximo: undefined },
);

const emit = defineEmits<{ blur: [] }>();

const id = useId();
const entrada = ref<HTMLInputElement | null>(null);

defineExpose({ focus: () => entrada.value?.focus() });
const visible = ref(false);
const mayusculas = ref(false);
const sacudir = ref(false);
const esContrasena = computed(() => props.tipo === 'password');
const tipoReal = computed(() => (esContrasena.value ? (visible.value ? 'text' : 'password') : props.tipo));

watch(
    () => props.error,
    (nuevo, anterior) => {
        if (nuevo && nuevo !== anterior) {
            sacudir.value = false;
            requestAnimationFrame(() => (sacudir.value = true));
        }
    },
);

function revisarMayusculas(e: KeyboardEvent): void {
    if (esContrasena.value && typeof e.getModifierState === 'function') {
        mayusculas.value = e.getModifierState('CapsLock');
    }
}
</script>

<template>
    <div class="campo" :class="{ invalido: error, valido: valido && !error, 'con-icono': icono, 'con-boton': esContrasena }">
        <div class="caja" :class="sacudir && 'sacudir'" @animationend="sacudir = false">
            <span v-if="icono" class="icono" aria-hidden="true">
                <component :is="icono" class="size-[18px]" :stroke-width="1.8" />
            </span>
            <input
                :id="id"
                ref="entrada"
                v-model="modelo"
                v-focus="enfocar"
                :name="nombre"
                :type="tipoReal"
                :autocomplete="autocompletar"
                :readonly="soloLectura"
                :maxlength="maximo"
                :passwordrules="reglas"
                :aria-invalid="error ? true : undefined"
                :aria-describedby="error ? `${id}-error` : undefined"
                autocapitalize="off"
                spellcheck="false"
                placeholder=" "
                class="entrada"
                @keydown="revisarMayusculas"
                @keyup="revisarMayusculas"
                @blur="
                    mayusculas = false;
                    emit('blur');
                "
            />
            <label :for="id" class="etiqueta">{{ etiqueta }}</label>
            <span class="linea" aria-hidden="true" />
            <span v-if="valido && !error && !esContrasena" class="estado" aria-hidden="true"><MarcaValida :tamano="18" /></span>
            <button
                v-if="esContrasena"
                type="button"
                class="alternar"
                :aria-controls="id"
                :aria-label="visible ? 'Ocultar contraseña' : 'Mostrar contraseña'"
                :aria-pressed="visible"
                @click="visible = !visible"
            >
                <component :is="visible ? EyeOff : Eye" class="size-[18px]" aria-hidden="true" />
            </button>
        </div>
        <Transition name="nota">
            <p v-if="error" :id="`${id}-error`" class="nota text-(--acceso-error)" role="alert">{{ error }}</p>
            <p v-else-if="mayusculas" class="nota flex items-center gap-1.5 text-(--acceso-aviso)" role="status">
                <TriangleAlert class="size-3.5" aria-hidden="true" />
                Bloq Mayús está activado
            </p>
        </Transition>
    </div>
</template>

<style scoped>
.caja {
    position: relative;
}
.entrada {
    width: 100%;
    height: 58px;
    padding: 22px 14px 6px 14px;
    border-radius: 12px;
    border: 1px solid var(--acceso-borde);
    background: var(--acceso-campo);
    color: var(--acceso-texto);
    font-size: 15px;
    outline: none;
    transition:
        border-color var(--dur-rapida) var(--ease-estandar),
        background-color var(--dur-rapida) var(--ease-estandar),
        box-shadow var(--dur-media) var(--ease-salida);
}
.con-icono .entrada {
    padding-left: 46px;
}
.con-boton .entrada,
.valido .entrada {
    padding-right: 52px;
}
.entrada:hover {
    border-color: var(--acceso-borde-fuerte);
}
.entrada:focus {
    border-color: var(--acceso-acento);
    background: var(--acceso-campo-foco);
    box-shadow: 0 0 0 4px color-mix(in oklch, var(--acceso-acento) 16%, transparent);
}
.entrada[readonly] {
    opacity: 0.7;
}
.icono {
    position: absolute;
    left: 15px;
    top: 50%;
    transform: translateY(-50%);
    color: var(--acceso-tenue);
    pointer-events: none;
    transition: color var(--dur-rapida) var(--ease-estandar);
}
.caja:focus-within .icono {
    color: var(--acceso-acento);
}
.etiqueta {
    position: absolute;
    left: 14px;
    right: 52px;
    top: 50%;
    transform: translateY(-50%);
    transform-origin: left top;
    color: var(--acceso-tenue);
    font-size: 15px;
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
    pointer-events: none;
    transition:
        transform var(--dur-media) var(--ease-salida),
        top var(--dur-media) var(--ease-salida),
        color var(--dur-rapida) var(--ease-estandar);
}
.con-icono .etiqueta {
    left: 46px;
}
.entrada:focus ~ .etiqueta,
.entrada:not(:placeholder-shown) ~ .etiqueta {
    top: 9px;
    transform: scale(0.78);
}
.entrada:focus ~ .etiqueta {
    color: var(--acceso-acento);
}
.linea {
    pointer-events: none;
    position: absolute;
    left: 12px;
    right: 12px;
    bottom: -1px;
    height: 2px;
    border-radius: 2px;
    background: var(--acceso-acento);
    transform: scaleX(0);
    transform-origin: left;
    transition:
        transform var(--dur-lenta) var(--ease-salida),
        background-color var(--dur-rapida) var(--ease-estandar);
}
.entrada:focus ~ .linea,
.invalido .linea {
    transform: scaleX(1);
}
.invalido .linea {
    background: var(--acceso-error);
}
.invalido .entrada {
    border-color: color-mix(in oklch, var(--acceso-error) 70%, var(--acceso-borde));
}
.invalido .icono {
    color: var(--acceso-error);
}
.estado {
    position: absolute;
    right: 16px;
    top: 50%;
    transform: translateY(-50%);
    color: var(--acceso-exito);
}
.alternar {
    position: absolute;
    right: 6px;
    top: 50%;
    transform: translateY(-50%);
    display: grid;
    place-items: center;
    width: 44px;
    height: 44px;
    border-radius: 10px;
    color: var(--acceso-tenue);
    transition: color var(--dur-instant) var(--ease-estandar);
}
.alternar:hover {
    color: var(--acceso-texto);
}
.alternar:focus-visible {
    outline: 2px solid var(--acceso-acento);
}
.nota {
    margin-top: 6px;
    font-size: 12.5px;
}
.nota-enter-active {
    transition:
        opacity var(--dur-media) var(--ease-salida),
        transform var(--dur-media) var(--ease-salida);
}
.nota-leave-active {
    transition: opacity var(--dur-rapida) var(--ease-entrada);
}
.nota-enter-from {
    opacity: 0;
    transform: translateY(-4px);
}
.nota-leave-to {
    opacity: 0;
}
@media (prefers-reduced-motion: reduce) {
    .etiqueta,
    .linea {
        transition: none;
    }
}
</style>
