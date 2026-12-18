<script setup lang="ts">
import { computed, ref, shallowRef, watch } from 'vue';
import { ImageUp, Loader2 } from '@lucide/vue';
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
import { impresionApi } from '@/lib/api/impresion';
import type { RecursoTicket } from '@/lib/api/impresion';
import { mapaBitsDesdePbmBase64 } from '@/lib/ticket';
import type { MapaBits } from '@/lib/ticket';
import MiniaturaRaster from './MiniaturaRaster.vue';

/** Subir logotipo o fondo: el backend lo rasteriza a 1 bit y aquí se muestra el resultado. */
const props = defineProps<{ abierto: boolean; anchoPapel: 58 | 80 }>();
const emit = defineEmits<{
    'update:abierto': [v: boolean];
    subido: [recurso: RecursoTicket, mapa: MapaBits | null];
}>();

const archivo = shallowRef<File | null>(null);
const nombre = ref('');
const tipo = ref<'logo' | 'fondo'>('logo');
const intensidad = ref(100);
const enviando = ref(false);
const error = shallowRef<unknown>(null);
const resultado = shallowRef<{
    recurso: RecursoTicket;
    mapa: MapaBits | null;
} | null>(null);
const vistaOriginal = ref<string | null>(null);
const faltantes = computed(() => {
    const f: string[] = [];

    if (!archivo.value) {
        f.push('Elige una imagen PNG, JPG o WebP.');
    }

    if (!nombre.value.trim()) {
        f.push('Falta el nombre de la imagen.');
    }

    return f;
});

watch(
    () => props.abierto,
    (v) => {
        if (v) {
            archivo.value = null;
            nombre.value = '';
            tipo.value = 'logo';
            intensidad.value = 100;
            error.value = null;
            resultado.value = null;
            vistaOriginal.value = null;
        }
    },
);

watch(tipo, (t) => {
    intensidad.value = t === 'fondo' ? 20 : 100;
});

function elegir(evento: Event): void {
    const f = (evento.target as HTMLInputElement).files?.[0] ?? null;
    archivo.value = f;

    if (vistaOriginal.value) {
        URL.revokeObjectURL(vistaOriginal.value);
    }

    vistaOriginal.value = f ? URL.createObjectURL(f) : null;

    if (f && !nombre.value) {
        nombre.value = f.name.replace(/\.[^.]+$/, '').slice(0, 120);
    }
}

async function subir(): Promise<void> {
    if (enviando.value || faltantes.value.length || !archivo.value) {
        return;
    }

    enviando.value = true;
    error.value = null;

    try {
        const r = (
            await impresionApi.subirRecurso({
                archivo: archivo.value,
                nombre: nombre.value.trim(),
                tipo: tipo.value,
                ancho_papel: props.anchoPapel,
                intensidad: intensidad.value,
            })
        ).data;
        const detalle = (await impresionApi.recurso(r.uuid)).data;
        const mapa = detalle.pbm_base64
            ? mapaBitsDesdePbmBase64(detalle.pbm_base64)
            : null;
        resultado.value = { recurso: r, mapa };
        emit('subido', r, mapa);
    } catch (e) {
        error.value = e;
    } finally {
        enviando.value = false;
    }
}
</script>

<template>
    <Dialog
        :open="abierto"
        @update:open="(v: boolean) => !enviando && emit('update:abierto', v)"
    >
        <DialogContent class="max-w-lg shadow-e2">
            <DialogHeader>
                <DialogTitle>Subir imagen</DialogTitle>
                <DialogDescription
                    >Ticket de {{ anchoPapel }} mm</DialogDescription
                >
            </DialogHeader>

            <div v-if="resultado" class="space-y-3">
                <div class="grid grid-cols-2 gap-3">
                    <figure class="space-y-1">
                        <div
                            class="flex h-40 items-center justify-center rounded-md border bg-muted/40 p-2"
                        >
                            <img
                                v-if="vistaOriginal"
                                :src="vistaOriginal"
                                alt=""
                                class="max-h-full max-w-full object-contain"
                            />
                        </div>
                        <figcaption class="text-xs text-muted-foreground">
                            Original
                        </figcaption>
                    </figure>
                    <figure class="space-y-1">
                        <div
                            class="flex h-40 animate-entrar items-center justify-center rounded-md border bg-[#fdfdfb] p-2"
                        >
                            <MiniaturaRaster
                                :mapa="resultado.mapa"
                                :etiqueta="`Así se imprime ${resultado.recurso.nombre}`"
                            />
                        </div>
                        <figcaption class="cifra text-xs text-muted-foreground">
                            Así se imprime ·
                            {{ resultado.recurso.raster.ancho }}×{{
                                resultado.recurso.raster.alto
                            }}
                            px
                        </figcaption>
                    </figure>
                </div>
            </div>

            <form v-else class="space-y-4" @submit.prevent="subir">
                <label
                    class="flex cursor-pointer flex-col items-center justify-center gap-2 rounded-lg border-2 border-dashed px-4 py-6 text-center transition-colors duration-(--dur-instant) hover:border-primary/50 hover:bg-primary/5"
                >
                    <img
                        v-if="vistaOriginal"
                        :src="vistaOriginal"
                        alt=""
                        class="max-h-28 object-contain"
                    />
                    <ImageUp
                        v-else
                        class="size-7 text-primary"
                        aria-hidden="true"
                    />
                    <span class="text-sm">{{
                        archivo ? archivo.name : 'Elige una imagen'
                    }}</span>
                    <span class="text-xs text-muted-foreground"
                        >PNG, JPG o WebP · hasta 2 MB</span
                    >
                    <input
                        type="file"
                        accept="image/png,image/jpeg,image/webp"
                        class="sr-only"
                        @change="elegir"
                    />
                </label>
                <div class="space-y-1.5">
                    <label for="recurso-nombre" class="text-sm font-medium"
                        >Nombre</label
                    >
                    <input
                        id="recurso-nombre"
                        v-model="nombre"
                        maxlength="120"
                        class="h-control w-full rounded-md border border-input bg-card px-3"
                    />
                </div>
                <div
                    class="grid grid-cols-2 gap-1 rounded-md border p-0.5"
                    role="radiogroup"
                    aria-label="Uso"
                >
                    <button
                        v-for="t in ['logo', 'fondo'] as const"
                        :key="t"
                        type="button"
                        role="radio"
                        :aria-checked="tipo === t"
                        class="h-8 rounded-sm text-sm transition-colors duration-(--dur-instant)"
                        :class="
                            tipo === t
                                ? 'bg-primary text-primary-foreground'
                                : 'hover:bg-muted'
                        "
                        @click="tipo = t"
                    >
                        {{ t === 'logo' ? 'Logotipo' : 'Fondo' }}
                    </button>
                </div>
                <div class="space-y-1.5">
                    <label
                        for="recurso-intensidad"
                        class="flex justify-between text-sm font-medium"
                    >
                        Intensidad
                        <span class="cifra text-muted-foreground"
                            >{{ intensidad }} %</span
                        >
                    </label>
                    <input
                        id="recurso-intensidad"
                        v-model.number="intensidad"
                        type="range"
                        min="1"
                        max="100"
                        class="w-full accent-(--primary)"
                    />
                </div>
                <EstadoError v-if="error" :error="error" compacto />
            </form>

            <DialogFooter>
                <template v-if="resultado">
                    <Button @click="emit('update:abierto', false)"
                        >Listo</Button
                    >
                </template>
                <template v-else>
                    <Button
                        variant="outline"
                        :disabled="enviando"
                        @click="emit('update:abierto', false)"
                        >Cancelar</Button
                    >
                    <Button
                        :disabled="enviando || faltantes.length > 0"
                        :title="faltantes[0]"
                        class="min-w-28"
                        @click="subir"
                    >
                        <Loader2
                            v-if="enviando"
                            class="size-4 animate-spin"
                            aria-hidden="true"
                        />
                        {{ enviando ? 'Subiendo…' : 'Subir' }}
                    </Button>
                </template>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
