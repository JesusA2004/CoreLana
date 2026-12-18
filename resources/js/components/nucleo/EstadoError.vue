<script setup lang="ts">
import { computed, ref } from 'vue';
import { Copy, RotateCw, ShieldAlert, TriangleAlert, WifiOff } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { ErrorApi, mensajeDeError } from '@/lib/api';

const props = defineProps<{
    error: unknown;
    compacto?: boolean;
}>();

const emit = defineEmits<{ reintentar: [] }>();

const api = computed(() => (props.error instanceof ErrorApi ? props.error : null));
const titulo = computed(() => {
    switch (api.value?.tipo) {
        case 'prohibido':
            return 'Sin permiso';
        case 'red':
            return 'Sin internet';
        case 'no_encontrado':
            return 'No lo encontramos';
        case 'conflicto':
            return 'La información cambió';
        case 'validacion':
            return 'Faltan datos';
        case 'limite':
            return 'Espera un momento';
        case 'no_autenticado':
            return 'Tu sesión terminó';
        default:
            return 'No pudimos mostrar esto';
    }
});
const icono = computed(() =>
    api.value?.tipo === 'prohibido' ? ShieldAlert : api.value?.tipo === 'red' ? WifiOff : TriangleAlert,
);
const copiado = ref(false);

async function copiar(): Promise<void> {
    if (api.value?.idCorrelacion) {
        await navigator.clipboard?.writeText(api.value.idCorrelacion);
        copiado.value = true;
        setTimeout(() => (copiado.value = false), 1500);
    }
}
</script>

<template>
    <div
        role="alert"
        :class="[
            'flex animate-aparecer gap-3 rounded-md border border-negativo/30 bg-negativo-tenue/50 text-foreground',
            compacto ? 'items-center px-3 py-2' : 'flex-col items-center px-6 py-10 text-center',
        ]"
    >
        <component :is="icono" class="size-5 shrink-0 text-negativo" :stroke-width="1.75" aria-hidden="true" />
        <div :class="compacto ? 'flex-1' : 'max-w-md space-y-1'">
            <p class="font-semibold">{{ titulo }}</p>
            <p class="text-muted-foreground">{{ mensajeDeError(error) }}</p>
            <button
                v-if="api?.idCorrelacion"
                type="button"
                class="clave mt-1 inline-flex items-center gap-1 text-xs text-muted-foreground hover:text-foreground"
                @click="copiar"
            >
                <Copy class="size-3" aria-hidden="true" />
                {{ copiado ? 'Folio copiado' : 'Copiar folio' }}
            </button>
        </div>
        <Button v-if="api?.tipo !== 'prohibido' && api?.tipo !== 'validacion'" variant="outline" size="sm" @click="emit('reintentar')">
            <RotateCw class="size-4" aria-hidden="true" />
            Intentar de nuevo
        </Button>
    </div>
</template>
