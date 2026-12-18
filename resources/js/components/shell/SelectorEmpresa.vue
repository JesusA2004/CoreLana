<script setup lang="ts">
import { router, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import { Building2, Check, ChevronsUpDown } from '@lucide/vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';

/**
 * Empresa activa (contexto siempre visible, §1.4). Cambiar de empresa hace POST /empresa-activa
 * (sesión web); el backend valida el acceso y recalcula permisos. Atajo Ctrl+Shift+E.
 */
const pagina = usePage();
const empresa = computed(() => pagina.props.auth?.empresa ?? null);
const empresas = computed(() => pagina.props.auth?.empresas ?? []);
const abierto = ref(false);
const cambiando = ref(false);

function cambiar(uuid: string): void {
    if (uuid === empresa.value?.uuid) {
        return;
    }

    cambiando.value = true;
    router.post(
        '/empresa-activa',
        { empresa: uuid },
        { preserveScroll: false, onFinish: () => (cambiando.value = false), onSuccess: () => router.visit('/inicio') },
    );
}

defineExpose({ abrir: () => (abierto.value = true) });
</script>

<template>
    <DropdownMenu v-model:open="abierto">
        <DropdownMenuTrigger
            class="flex h-8 max-w-64 items-center gap-2 rounded-md border bg-card px-2.5 text-sm transition-colors duration-(--dur-instant) hover:bg-muted disabled:opacity-60"
            :disabled="empresas.length <= 1 || cambiando"
            aria-label="Empresa activa"
            aria-keyshortcuts="Control+Shift+E"
        >
            <Building2 class="size-4 shrink-0 text-primary" :stroke-width="1.75" aria-hidden="true" />
            <span class="truncate font-medium">{{ empresa?.nombre ?? 'Sin empresa' }}</span>
            <span v-if="empresa" class="clave hidden text-xs text-muted-foreground lg:inline">{{ empresa.clave }}</span>
            <ChevronsUpDown v-if="empresas.length > 1" class="size-3.5 shrink-0 text-muted-foreground" aria-hidden="true" />
        </DropdownMenuTrigger>
        <DropdownMenuContent align="start" class="w-72">
            <DropdownMenuLabel class="text-meta text-muted-foreground">Cambiar de empresa</DropdownMenuLabel>
            <DropdownMenuSeparator />
            <DropdownMenuItem v-for="e in empresas" :key="e.uuid" class="gap-2" @select="cambiar(e.uuid)">
                <Check :class="['size-4', e.uuid === empresa?.uuid ? 'opacity-100' : 'opacity-0']" aria-hidden="true" />
                <span class="flex-1 truncate">{{ e.nombre }}</span>
                <span class="clave text-xs text-muted-foreground">{{ e.clave }}</span>
            </DropdownMenuItem>
        </DropdownMenuContent>
    </DropdownMenu>
</template>
