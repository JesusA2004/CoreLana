<script setup lang="ts">
import { onMounted, ref } from 'vue';
import { usePuede } from '@/composables/usePuede';
import { api } from '@/lib/api';

/**
 * Elige a la coordinadora de caja y valores que recibirá el efectivo.
 * PENDIENTE DE BACKEND: no existe un endpoint "coordinadoras disponibles para esta caja".
 * Si el usuario puede ver asignaciones, se listan las vigentes con rol `coordinador_caja`;
 * si no, se captura el identificador (uuid) que le comparte su coordinadora.
 */
const modelo = defineModel<string>({ default: '' });

type Asignacion = { usuario_uuid: string; usuario_nombre: string; rol: string | null };

const puedeListar = usePuede('seguridad.asignacion.ver');
const opciones = ref<{ uuid: string; nombre: string }[]>([]);

onMounted(async () => {
    if (!puedeListar.value) {
        return;
    }

    try {
        const r = await api.get<{ data: Asignacion[] }>('seguridad/asignaciones', { solo_vigentes: true, por_pagina: 100 });
        const vistos = new Map<string, string>();

        for (const a of r.data) {
            if (a.rol === 'coordinador_caja') {
                vistos.set(a.usuario_uuid, a.usuario_nombre);
            }
        }

        opciones.value = [...vistos].map(([uuid, nombre]) => ({ uuid, nombre }));
    } catch {
        opciones.value = [];
    }
});
</script>

<template>
    <div class="space-y-1.5">
        <label for="coordinadora" class="text-sm font-medium">Coordinadora que recibe</label>
        <select
            v-if="opciones.length > 0"
            id="coordinadora"
            v-model="modelo"
            class="h-control w-full rounded-md border border-input bg-card px-2 text-sm"
        >
            <option value="" disabled>Selecciona…</option>
            <option v-for="o in opciones" :key="o.uuid" :value="o.uuid">{{ o.nombre }}</option>
        </select>
        <template v-else>
            <input
                id="coordinadora"
                v-model.trim="modelo"
                class="clave h-control w-full rounded-md border border-input bg-card px-3 text-sm"
                placeholder="Identificador de la coordinadora (uuid)"
                autocomplete="off"
            />
            <p class="text-xs text-muted-foreground">
                Pide a tu coordinadora su identificador. (Pendiente de backend: lista de coordinadoras por caja.)
            </p>
        </template>
    </div>
</template>
