<script setup lang="ts">
import { computed, ref } from 'vue';
import { Search, X } from '@lucide/vue';
import { Checkbox } from '@/components/ui/checkbox';
import { agruparPermisos, etiquetaDominio } from '@/lib/api/seguridad';
import type { PermisoCatalogo } from '@/lib/api/seguridad';

/** Elige varios permisos del catálogo (búsqueda + agrupado por dominio). `v-model` = nombres. */
const props = defineProps<{
    id: string;
    permisos: PermisoCatalogo[];
    invalido?: boolean;
}>();
const modelo = defineModel<string[]>({ default: () => [] });

const busqueda = ref('');
const grupos = computed(() => agruparPermisos(props.permisos, busqueda.value));

function alternar(nombre: string, valor: boolean): void {
    modelo.value = valor
        ? [...new Set([...modelo.value, nombre])]
        : modelo.value.filter((p) => p !== nombre);
}
</script>

<template>
    <div class="space-y-2">
        <TransitionGroup
            v-if="modelo.length"
            tag="ul"
            name="lista"
            class="flex flex-wrap gap-1"
        >
            <li
                v-for="p in modelo"
                :key="p"
                class="inline-flex items-center gap-1 rounded-full bg-primary/10 py-0.5 pr-1 pl-2 clave text-[11px] text-primary"
            >
                {{ p }}
                <button
                    type="button"
                    class="rounded-full p-0.5 hover:bg-primary/20"
                    :aria-label="`Quitar ${p}`"
                    @click="alternar(p, false)"
                >
                    <X class="size-3" aria-hidden="true" />
                </button>
            </li>
        </TransitionGroup>
        <div class="relative">
            <Search
                class="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground"
                aria-hidden="true"
            />
            <input
                :id="props.id"
                v-model="busqueda"
                type="search"
                placeholder="Buscar permiso"
                :aria-invalid="invalido"
                class="h-9 w-full rounded-md border border-input bg-card pr-3 pl-8 text-sm aria-invalid:border-destructive"
            />
        </div>
        <div class="max-h-64 overflow-y-auto rounded-md border">
            <div v-for="g in grupos" :key="g.dominio">
                <p
                    class="sticky top-0 bg-muted/90 px-3 py-1 text-meta text-muted-foreground backdrop-blur"
                >
                    {{ etiquetaDominio(g.dominio) }}
                </p>
                <label
                    v-for="p in g.permisos"
                    :key="p.nombre"
                    class="flex cursor-pointer items-start gap-2 px-3 py-1.5 hover:bg-muted/50"
                >
                    <Checkbox
                        :model-value="modelo.includes(p.nombre)"
                        class="mt-0.5"
                        @update:model-value="
                            (v) => alternar(p.nombre, v === true)
                        "
                    />
                    <span class="min-w-0">
                        <span class="block text-sm">{{
                            p.descripcion ?? p.nombre
                        }}</span>
                        <span
                            class="block truncate clave text-[11px] text-muted-foreground"
                            >{{ p.nombre }}</span
                        >
                    </span>
                </label>
            </div>
            <p
                v-if="!grupos.length"
                class="px-3 py-4 text-center text-sm text-muted-foreground"
            >
                Ningún permiso coincide.
            </p>
        </div>
    </div>
</template>
