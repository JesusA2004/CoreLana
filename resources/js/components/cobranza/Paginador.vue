<script setup lang="ts">
import { ChevronLeft, ChevronRight } from '@lucide/vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import { formatearEntero } from '@/lib/formato';

const props = defineProps<{ pagina: number; porPagina: number; total: number }>();
const emit = defineEmits<{ cambiar: [pagina: number] }>();
const paginas = computed(() => Math.max(1, Math.ceil(props.total / props.porPagina)));
</script>

<template>
    <nav v-if="total > 0" class="flex items-center justify-end gap-2 text-sm text-muted-foreground" aria-label="Paginación">
        <span class="cifra">{{ formatearEntero(total) }} en total · página {{ pagina }} de {{ paginas }}</span>
        <Button variant="outline" size="icon" class="size-8" :disabled="pagina <= 1" aria-label="Página anterior" @click="emit('cambiar', pagina - 1)">
            <ChevronLeft class="size-4" aria-hidden="true" />
        </Button>
        <Button variant="outline" size="icon" class="size-8" :disabled="pagina >= paginas" aria-label="Página siguiente" @click="emit('cambiar', pagina + 1)">
            <ChevronRight class="size-4" aria-hidden="true" />
        </Button>
    </nav>
</template>
