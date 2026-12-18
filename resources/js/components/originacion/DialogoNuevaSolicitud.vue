<script setup lang="ts">
import { useDebounceFn } from '@vueuse/core';
import { computed, reactive, ref, watch } from 'vue';
import { Check, Loader2, Search } from '@lucide/vue';
import CampoMonto from '@/components/nucleo/CampoMonto.vue';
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
import { useAccionUnica } from '@/composables/useAccionUnica';
import { ErrorApi } from '@/lib/api';
import { originacionApi } from '@/lib/api/originacion';
import type {
    ClienteBusqueda,
    ProductoResumen,
    Solicitud,
    SucursalResumen,
} from '@/lib/api/originacion';
import { hoyIso } from '@/lib/formato';
import { CLASE_CAMPO, CLASE_ETIQUETA } from './estilos';
import { CANALES, DESTINOS, FRECUENCIAS, etiquetaCatalogo } from './flujo';

const props = defineProps<{ abierto: boolean; prospecto?: string | null }>();
const emit = defineEmits<{
    'update:abierto': [v: boolean];
    creada: [s: Solicitud];
}>();

function enDias(n: number): string {
    const d = new Date(`${hoyIso()}T12:00:00`);
    d.setDate(d.getDate() + n);

    return d.toISOString().slice(0, 10);
}

const f = reactive({
    cliente: null as ClienteBusqueda | null,
    producto: '',
    sucursal: '',
    monto: '',
    plazo: '',
    frecuencia: 'semanal',
    destino: 'capital_trabajo',
    canal: 'sucursal',
    fecha: enDias(7),
});

const busqueda = ref('');
const resultados = ref<ClienteBusqueda[]>([]);
const buscando = ref(false);
const productos = ref<ProductoResumen[]>([]);
const sucursales = ref<SucursalResumen[]>([]);
const errorCatalogo = ref<unknown>(null);

const accion = useAccionUnica((clave: string) =>
    originacionApi.crearSolicitud(
        {
            cliente: f.cliente!.uuid,
            producto: f.producto,
            sucursal: f.sucursal,
            prospecto: props.prospecto ?? undefined,
            monto: f.monto,
            plazo: Number(f.plazo),
            frecuencia: f.frecuencia,
            destino: f.destino,
            canal: f.canal,
            fecha_desembolso_estimada: f.fecha,
        },
        clave,
    ),
);

const campos = computed(() =>
    accion.error.value instanceof ErrorApi ? accion.error.value.campos : {},
);

const faltante = computed<string | null>(() => {
    if (!f.cliente) {
        return 'Falta elegir al cliente.';
    }

    if (!f.producto) {
        return 'Falta el producto.';
    }

    if (!f.sucursal) {
        return 'Falta la sucursal.';
    }

    if (!f.monto || Number(f.monto) <= 0) {
        return 'El monto debe ser mayor a cero.';
    }

    if (!f.plazo || Number(f.plazo) < 1) {
        return 'Falta el plazo.';
    }

    return null;
});

watch(
    () => props.abierto,
    async (v) => {
        if (!v) {
            return;
        }

        accion.reiniciar();

        if (productos.value.length && sucursales.value.length) {
            return;
        }

        try {
            const [p, s] = await Promise.all([
                originacionApi.productos(),
                originacionApi.sucursales(),
            ]);
            productos.value = p.data;
            sucursales.value = s.data;
            f.producto ||=
                productos.value.length === 1 ? productos.value[0]!.uuid : '';
            f.sucursal ||=
                sucursales.value.length === 1 ? sucursales.value[0]!.uuid : '';
        } catch (e) {
            errorCatalogo.value = e;
        }
    },
);

const buscar = useDebounceFn(async (texto: string) => {
    if (texto.trim().length < 3) {
        resultados.value = [];

        return;
    }

    buscando.value = true;

    try {
        resultados.value = (
            await originacionApi.buscarClientes(texto.trim())
        ).data;
    } catch {
        resultados.value = [];
    } finally {
        buscando.value = false;
    }
}, 250);

watch(busqueda, (t) => void buscar(t));

function elegir(c: ClienteBusqueda): void {
    f.cliente = c;
    busqueda.value = '';
    resultados.value = [];
}

async function crear(): Promise<void> {
    if (faltante.value) {
        return;
    }

    const r = await accion.ejecutar();

    if (r) {
        emit('creada', r.data);
        emit('update:abierto', false);
    }
}
</script>

<template>
    <Dialog
        :open="abierto"
        @update:open="
            (v: boolean) =>
                !accion.procesando.value && emit('update:abierto', v)
        "
    >
        <DialogContent class="max-w-2xl shadow-e2">
            <DialogHeader>
                <DialogTitle>Nueva solicitud</DialogTitle>
                <DialogDescription class="sr-only"
                    >Captura de una solicitud de crédito</DialogDescription
                >
            </DialogHeader>

            <form class="grid gap-4 sm:grid-cols-2" @submit.prevent="crear">
                <div class="space-y-1.5 sm:col-span-2">
                    <label for="ns-cliente" :class="CLASE_ETIQUETA"
                        >Cliente</label
                    >
                    <div
                        v-if="f.cliente"
                        class="flex h-control items-center gap-2 rounded-md border border-primary/40 bg-primary/5 px-3 text-sm"
                    >
                        <Check class="size-4 text-primary" aria-hidden="true" />
                        <span class="font-medium">{{
                            f.cliente.nombre_completo
                        }}</span>
                        <span class="clave text-xs text-muted-foreground">{{
                            f.cliente.numero_cliente
                        }}</span>
                        <button
                            type="button"
                            class="ml-auto text-xs text-primary hover:underline"
                            @click="f.cliente = null"
                        >
                            Cambiar
                        </button>
                    </div>
                    <div v-else class="relative">
                        <Search
                            class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                            aria-hidden="true"
                        />
                        <input
                            id="ns-cliente"
                            v-model="busqueda"
                            type="search"
                            autocomplete="off"
                            placeholder="Nombre del cliente"
                            :class="[CLASE_CAMPO, 'pl-9']"
                            :aria-invalid="Boolean(campos.cliente) || undefined"
                        />
                        <Loader2
                            v-if="buscando"
                            class="absolute top-1/2 right-3 size-4 -translate-y-1/2 animate-spin text-muted-foreground"
                            aria-hidden="true"
                        />
                        <ul
                            v-if="resultados.length"
                            class="absolute inset-x-0 top-full z-10 mt-1 max-h-60 animate-aparecer overflow-y-auto rounded-md border bg-popover p-1 shadow-e2"
                            role="listbox"
                        >
                            <li v-for="c in resultados" :key="c.uuid">
                                <button
                                    type="button"
                                    class="flex w-full items-center gap-2 rounded-sm px-2 py-1.5 text-left text-sm hover:bg-muted"
                                    @click="elegir(c)"
                                >
                                    <span class="flex-1 truncate">{{
                                        c.nombre_completo
                                    }}</span>
                                    <span
                                        class="clave text-xs text-muted-foreground"
                                        >{{ c.numero_cliente }}</span
                                    >
                                </button>
                            </li>
                        </ul>
                        <p
                            v-else-if="busqueda.trim().length >= 3 && !buscando"
                            class="mt-1 text-xs text-muted-foreground"
                        >
                            No encontramos clientes con ese nombre.
                        </p>
                    </div>
                    <p v-if="campos.cliente" class="text-xs text-negativo">
                        {{ campos.cliente }}
                    </p>
                </div>

                <div class="space-y-1.5">
                    <label for="ns-producto" :class="CLASE_ETIQUETA"
                        >Producto</label
                    >
                    <select
                        id="ns-producto"
                        v-model="f.producto"
                        :class="CLASE_CAMPO"
                        :aria-invalid="Boolean(campos.producto) || undefined"
                    >
                        <option value="" disabled>Elige un producto</option>
                        <option
                            v-for="p in productos"
                            :key="p.uuid"
                            :value="p.uuid"
                        >
                            {{ p.nombre }}
                        </option>
                    </select>
                    <p v-if="campos.producto" class="text-xs text-negativo">
                        {{ campos.producto }}
                    </p>
                </div>
                <div class="space-y-1.5">
                    <label for="ns-sucursal" :class="CLASE_ETIQUETA"
                        >Sucursal</label
                    >
                    <select
                        id="ns-sucursal"
                        v-model="f.sucursal"
                        :class="CLASE_CAMPO"
                        :aria-invalid="Boolean(campos.sucursal) || undefined"
                    >
                        <option value="" disabled>Elige una sucursal</option>
                        <option
                            v-for="s in sucursales"
                            :key="s.uuid"
                            :value="s.uuid"
                        >
                            {{ s.nombre }}
                        </option>
                    </select>
                    <p v-if="campos.sucursal" class="text-xs text-negativo">
                        {{ campos.sucursal }}
                    </p>
                </div>

                <div class="space-y-1.5">
                    <label for="ns-monto" :class="CLASE_ETIQUETA"
                        >Monto solicitado</label
                    >
                    <CampoMonto
                        id="ns-monto"
                        v-model="f.monto"
                        :invalido="Boolean(campos.monto)"
                    />
                    <p v-if="campos.monto" class="text-xs text-negativo">
                        {{ campos.monto }}
                    </p>
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div class="space-y-1.5">
                        <label for="ns-plazo" :class="CLASE_ETIQUETA"
                            >Plazo</label
                        >
                        <input
                            id="ns-plazo"
                            v-model="f.plazo"
                            type="number"
                            min="1"
                            inputmode="numeric"
                            :class="['cifra', CLASE_CAMPO]"
                            :aria-invalid="Boolean(campos.plazo) || undefined"
                        />
                    </div>
                    <div class="space-y-1.5">
                        <label for="ns-frecuencia" :class="CLASE_ETIQUETA"
                            >Frecuencia</label
                        >
                        <select
                            id="ns-frecuencia"
                            v-model="f.frecuencia"
                            :class="CLASE_CAMPO"
                        >
                            <option
                                v-for="x in FRECUENCIAS"
                                :key="x"
                                :value="x"
                            >
                                {{ etiquetaCatalogo(x) }}
                            </option>
                        </select>
                    </div>
                    <p
                        v-if="campos.plazo || campos.frecuencia"
                        class="col-span-2 text-xs text-negativo"
                    >
                        {{ campos.plazo || campos.frecuencia }}
                    </p>
                </div>

                <div class="space-y-1.5">
                    <label for="ns-destino" :class="CLASE_ETIQUETA"
                        >Destino</label
                    >
                    <select
                        id="ns-destino"
                        v-model="f.destino"
                        :class="CLASE_CAMPO"
                    >
                        <option v-for="x in DESTINOS" :key="x" :value="x">
                            {{ etiquetaCatalogo(x) }}
                        </option>
                    </select>
                </div>
                <div class="grid grid-cols-2 gap-3">
                    <div class="space-y-1.5">
                        <label for="ns-canal" :class="CLASE_ETIQUETA"
                            >Canal</label
                        >
                        <select
                            id="ns-canal"
                            v-model="f.canal"
                            :class="CLASE_CAMPO"
                        >
                            <option v-for="x in CANALES" :key="x" :value="x">
                                {{ etiquetaCatalogo(x) }}
                            </option>
                        </select>
                    </div>
                    <div class="space-y-1.5">
                        <label for="ns-fecha" :class="CLASE_ETIQUETA"
                            >Desembolso</label
                        >
                        <input
                            id="ns-fecha"
                            v-model="f.fecha"
                            type="date"
                            :min="hoyIso()"
                            :class="CLASE_CAMPO"
                            :aria-invalid="
                                Boolean(campos.fecha_desembolso_estimada) ||
                                undefined
                            "
                        />
                    </div>
                    <p
                        v-if="campos.fecha_desembolso_estimada"
                        class="col-span-2 text-xs text-negativo"
                    >
                        {{ campos.fecha_desembolso_estimada }}
                    </p>
                </div>

                <EstadoError
                    v-if="errorCatalogo"
                    :error="errorCatalogo"
                    compacto
                    class="sm:col-span-2"
                />
                <EstadoError
                    v-if="accion.error.value && !Object.keys(campos).length"
                    :error="accion.error.value"
                    compacto
                    class="sm:col-span-2"
                />
                <button type="submit" class="hidden" />
            </form>

            <DialogFooter class="items-center gap-2">
                <p
                    v-if="faltante"
                    class="mr-auto text-xs text-muted-foreground"
                    aria-live="polite"
                >
                    {{ faltante }}
                </p>
                <Button
                    variant="outline"
                    :disabled="accion.procesando.value"
                    @click="emit('update:abierto', false)"
                    >Cancelar</Button
                >
                <Button
                    :disabled="accion.procesando.value || Boolean(faltante)"
                    class="min-w-36"
                    @click="crear"
                >
                    <Loader2
                        v-if="accion.mostrarEspera.value"
                        class="size-4 animate-spin"
                        aria-hidden="true"
                    />
                    {{
                        accion.procesando.value
                            ? 'Procesando…'
                            : 'Capturar solicitud'
                    }}
                </Button>
            </DialogFooter>
        </DialogContent>
    </Dialog>
</template>
