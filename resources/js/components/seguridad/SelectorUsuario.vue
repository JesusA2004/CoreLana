<script setup lang="ts">
import { computed, ref } from 'vue';
import { Check, Search, X } from '@lucide/vue';
import { normalizar } from '@/lib/api/seguridad';
import { iniciales } from '@/lib/formato';
import { useUsuariosConocidos } from './usuariosConocidos';

/** Elige un usuario de la empresa (por nombre). `v-model` = uuid del usuario. */
const props = defineProps<{
    id: string;
    invalido?: boolean;
    excluir?: string | null;
}>();
const modelo = defineModel<string>({ default: '' });

const { usuarios, cargando, nombre } = useUsuariosConocidos();
const texto = ref('');
const coincidencias = computed(() => {
    const q = normalizar(texto.value);

    return usuarios.value
        .filter(
            (u) =>
                u.uuid !== props.excluir &&
                (!q || normalizar(u.nombre).includes(q)),
        )
        .slice(0, 8);
});
</script>

<template>
    <div class="space-y-2">
        <Transition name="desvanecer" mode="out-in">
            <div
                v-if="modelo"
                key="elegido"
                class="flex items-center gap-2 rounded-md border border-primary/40 bg-primary/5 px-3 py-1.5 text-sm"
            >
                <span
                    class="flex size-6 items-center justify-center rounded-full bg-primary text-[10px] font-semibold text-primary-foreground"
                >
                    {{ iniciales(nombre(modelo)) }}
                </span>
                <span class="min-w-0 flex-1 truncate font-medium">{{
                    nombre(modelo)
                }}</span>
                <button
                    type="button"
                    class="rounded p-0.5 text-muted-foreground hover:bg-muted"
                    aria-label="Elegir otro usuario"
                    @click="modelo = ''"
                >
                    <X class="size-4" aria-hidden="true" />
                </button>
            </div>
            <div v-else key="buscar" class="space-y-2">
                <div class="relative">
                    <Search
                        class="pointer-events-none absolute top-1/2 left-2.5 size-4 -translate-y-1/2 text-muted-foreground"
                        aria-hidden="true"
                    />
                    <input
                        :id="props.id"
                        v-model="texto"
                        type="search"
                        autocomplete="off"
                        :placeholder="
                            cargando
                                ? 'Cargando usuarios…'
                                : 'Nombre del usuario'
                        "
                        :aria-invalid="invalido"
                        class="h-9 w-full rounded-md border border-input bg-card pr-3 pl-8 text-sm aria-invalid:border-destructive"
                    />
                </div>
                <ul
                    v-if="coincidencias.length"
                    class="max-h-48 divide-y overflow-y-auto rounded-md border bg-card"
                    role="listbox"
                >
                    <li
                        v-for="u in coincidencias"
                        :key="u.uuid"
                        role="option"
                        :aria-selected="false"
                    >
                        <button
                            type="button"
                            class="flex w-full items-center gap-2 px-3 py-2 text-left text-sm hover:bg-muted"
                            @click="((modelo = u.uuid), (texto = ''))"
                        >
                            <span
                                class="flex size-6 items-center justify-center rounded-full bg-muted text-[10px] font-semibold"
                                >{{ iniciales(u.nombre) }}</span
                            >
                            <span class="min-w-0 flex-1 truncate">{{
                                u.nombre
                            }}</span>
                            <Check
                                v-if="u.uuid === modelo"
                                class="size-4 text-primary"
                                aria-hidden="true"
                            />
                        </button>
                    </li>
                </ul>
                <p v-else-if="!cargando" class="text-xs text-muted-foreground">
                    No encontramos usuarios con ese nombre.
                </p>
            </div>
        </Transition>
    </div>
</template>
