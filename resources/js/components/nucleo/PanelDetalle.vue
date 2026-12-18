<script setup lang="ts">
import { Sheet, SheetContent, SheetDescription, SheetHeader, SheetTitle } from '@/components/ui/sheet';

/**
 * Panel lateral de detalle (docs/diseno-ui.md §1.7 "una sola gramática": ver detalle = panel
 * lateral). Encabezado fijo, cuerpo con desplazamiento propio y pie de acciones.
 */
withDefaults(
    defineProps<{
        abierto: boolean;
        titulo: string;
        descripcion?: string;
        ancho?: 'md' | 'lg' | 'xl';
    }>(),
    { descripcion: undefined, ancho: 'lg' },
);

const emit = defineEmits<{ 'update:abierto': [valor: boolean] }>();

const ANCHOS = { md: 'sm:max-w-md', lg: 'sm:max-w-xl', xl: 'sm:max-w-3xl' } as const;
</script>

<template>
    <Sheet :open="abierto" @update:open="(v: boolean) => emit('update:abierto', v)">
        <SheetContent side="right" :class="['w-full gap-0 p-0 shadow-e2', ANCHOS[ancho]]">
            <SheetHeader class="border-b px-5 py-4 text-left">
                <slot name="antes" />
                <SheetTitle class="text-subtitulo pr-8">{{ titulo }}</SheetTitle>
                <SheetDescription v-if="descripcion">{{ descripcion }}</SheetDescription>
                <SheetDescription v-else class="sr-only">Detalle de {{ titulo }}</SheetDescription>
            </SheetHeader>
            <div class="min-h-0 flex-1 space-y-5 overflow-y-auto px-5 py-4">
                <slot />
            </div>
            <footer v-if="$slots.acciones" class="flex flex-wrap items-center justify-end gap-2 border-t bg-muted/30 px-5 py-3">
                <slot name="acciones" />
            </footer>
        </SheetContent>
    </Sheet>
</template>
