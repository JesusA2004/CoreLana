<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { Loader2, ShieldAlert } from '@lucide/vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';

/**
 * AccionSensible (docs/diseno-ui.md §4): resumen de impacto en el slot, motivo opcional u
 * obligatorio (mín. `motivoMinimo` caracteres), botón que pasa a "Procesando…" al primer clic.
 * El padre ejecuta la operación (con su Idempotency-Key de useAccionUnica) en `confirmar`.
 */
const props = withDefaults(
    defineProps<{
        abierto: boolean;
        titulo: string;
        descripcion?: string;
        textoConfirmar?: string;
        destructivo?: boolean;
        pedirMotivo?: boolean;
        motivoMinimo?: number;
        procesando?: boolean;
        mostrarEspera?: boolean;
        error?: unknown;
    }>(),
    {
        descripcion: undefined,
        textoConfirmar: 'Confirmar',
        destructivo: false,
        pedirMotivo: false,
        motivoMinimo: 5,
        procesando: false,
        mostrarEspera: false,
    },
);

const emit = defineEmits<{
    'update:abierto': [valor: boolean];
    confirmar: [motivo: string];
}>();

const motivo = ref('');

watch(
    () => props.abierto,
    (v) => v && (motivo.value = ''),
);

const motivoValido = computed(() => !props.pedirMotivo || motivo.value.trim().length >= props.motivoMinimo);

function confirmar(): void {
    if (props.procesando || !motivoValido.value) {
        return;
    }

    emit('confirmar', motivo.value.trim());
}

function cambiarApertura(v: boolean): void {
    if (!props.procesando) {
        emit('update:abierto', v);
    }
}
</script>

<template>
    <Dialog :open="abierto" @update:open="cambiarApertura">
        <DialogContent class="max-w-md shadow-e2" @keydown.ctrl.enter="confirmar" @keydown.meta.enter="confirmar">
            <DialogHeader>
                <DialogTitle class="flex items-center gap-2">
                    <ShieldAlert v-if="destructivo" class="size-5 text-negativo" aria-hidden="true" />
                    {{ titulo }}
                </DialogTitle>
                <DialogDescription v-if="descripcion">{{ descripcion }}</DialogDescription>
            </DialogHeader>

            <div class="space-y-4">
                <slot />

                <div v-if="pedirMotivo" class="space-y-1.5">
                    <label for="dialogo-motivo" class="text-sm font-medium">Motivo</label>
                    <textarea
                        id="dialogo-motivo"
                        v-model="motivo"
                        rows="3"
                        maxlength="500"
                        class="w-full rounded-md border border-input bg-card px-3 py-2 text-sm focus-visible:outline-2"
                        :aria-describedby="'dialogo-motivo-ayuda'"
                        :aria-invalid="!motivoValido && motivo.length > 0"
                    />
                    <p id="dialogo-motivo-ayuda" class="text-xs text-muted-foreground">
                        Mínimo {{ motivoMinimo }} caracteres. Queda en la bitácora de auditoría.
                    </p>
                </div>

                <EstadoError v-if="error" :error="error" compacto />
            </div>

            <DialogFooter>
                <Button variant="outline" :disabled="procesando" @click="cambiarApertura(false)">Cancelar</Button>
                <Button
                    :variant="destructivo ? 'destructive' : 'default'"
                    :disabled="procesando || !motivoValido"
                    :aria-busy="procesando"
                    class="min-w-32"
                    @click="confirmar"
                >
                    <Loader2 v-if="mostrarEspera" class="size-4 animate-spin" aria-hidden="true" />
                    {{ procesando ? 'Procesando…' : textoConfirmar }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
