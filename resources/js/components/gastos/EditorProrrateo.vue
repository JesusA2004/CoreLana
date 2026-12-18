<script setup lang="ts">
import { computed } from 'vue';
import { Equal, Plus, Trash2 } from '@lucide/vue';
import Monto from '@/components/nucleo/Monto.vue';
import { Button } from '@/components/ui/button';
import { uuidv7 } from '@/lib/api';
import type { RutaResumen } from '@/lib/api/gastos';
import type { SucursalResumen } from '@/lib/api/reportes';
import { aCentavos } from '@/lib/decimalVista';
import { aMicros, evaluar, repartirIgual } from './prorrateo';
import type { DestinoProrrateo, ModoProrrateo, RenglonProrrateo } from './prorrateo';

/**
 * Reparto de un gasto entre colaboradores, rutas y sucursales. Valida al instante que la suma
 * cuadre (100 % o el monto a cargo de la empresa) con aritmética exacta; el backend decide.
 */
const props = defineProps<{
    montoEmpresa: string | null;
    sucursales: SucursalResumen[];
    rutas: RutaResumen[];
    usuario: { uuid: string; nombre: string } | null;
}>();

const renglones = defineModel<RenglonProrrateo[]>({ required: true });
const modo = defineModel<ModoProrrateo>('modo', { required: true });

const estado = computed(() => evaluar(modo.value, renglones.value, props.montoEmpresa ?? '0'));

/** Avance de la barra (solo presentación): fracción entre 0 y 1 calculada con enteros. */
const avance = computed(() => {
    try {
        const total = modo.value === 'porcentaje' ? 100_000_000n : aCentavos(props.montoEmpresa ?? '0');
        const suma = modo.value === 'porcentaje' ? aMicros(estado.value.suma) : aCentavos(estado.value.suma);

        return total === 0n ? 0 : Math.min(1, Number((suma * 1000n) / total) / 1000);
    } catch {
        return 0;
    }
});

const sobra = computed(() => estado.value.diferencia.startsWith('-'));

function agregar(tipo: DestinoProrrateo = 'sucursal'): void {
    renglones.value = [...renglones.value, { id: uuidv7(), destino_tipo: tipo, destino: tipo === 'usuario' ? (props.usuario?.uuid ?? '') : '', valor: '' }];
}

function quitar(id: string): void {
    renglones.value = renglones.value.filter((r) => r.id !== id);
}

function actualizar(id: string, cambios: Partial<RenglonProrrateo>): void {
    renglones.value = renglones.value.map((r) => (r.id === id ? { ...r, ...cambios, ...(cambios.destino_tipo ? { destino: '' } : {}) } : r));
}

function igualar(): void {
    const partes = repartirIgual(modo.value, renglones.value.length, props.montoEmpresa ?? '0');
    renglones.value = renglones.value.map((r, i) => ({ ...r, valor: partes[i] ?? '' }));
}

function cambiarModo(m: ModoProrrateo): void {
    if (m !== modo.value) {
        modo.value = m;
        renglones.value = renglones.value.map((r) => ({ ...r, valor: '' }));
    }
}

const TIPOS: { valor: DestinoProrrateo; etiqueta: string }[] = [
    { valor: 'sucursal', etiqueta: 'Sucursal' },
    { valor: 'ruta', etiqueta: 'Ruta' },
    { valor: 'usuario', etiqueta: 'Colaborador' },
];

const CONTROL = 'h-control w-full rounded-md border border-input bg-card px-2 text-sm aria-invalid:border-negativo';
</script>

<template>
    <div class="space-y-3">
        <div class="flex flex-wrap items-center justify-between gap-2">
            <div class="inline-flex rounded-md border bg-muted/50 p-0.5" role="radiogroup" aria-label="Repartir por">
                <button
                    v-for="m in [
                        { v: 'porcentaje', t: 'Porcentaje' },
                        { v: 'monto', t: 'Monto' },
                    ] as const"
                    :key="m.v"
                    type="button"
                    role="radio"
                    :aria-checked="modo === m.v"
                    :class="['h-7 rounded px-3 text-xs transition-colors', modo === m.v ? 'bg-card shadow-sm' : 'text-muted-foreground hover:text-foreground']"
                    @click="cambiarModo(m.v)"
                >
                    {{ m.t }}
                </button>
            </div>
            <Button v-if="renglones.length > 1" type="button" variant="ghost" size="sm" @click="igualar">
                <Equal class="size-4" aria-hidden="true" />Partes iguales
            </Button>
        </div>

        <TransitionGroup tag="ul" name="lista" class="relative space-y-2">
            <li v-for="r in renglones" :key="r.id" class="space-y-1">
                <div class="grid grid-cols-[7.5rem_1fr_7rem_auto] items-center gap-2">
                    <select
                        :value="r.destino_tipo"
                        :class="CONTROL"
                        aria-label="Tipo de destino"
                        @change="actualizar(r.id, { destino_tipo: ($event.target as HTMLSelectElement).value as DestinoProrrateo })"
                    >
                        <option v-for="t in TIPOS" :key="t.valor" :value="t.valor">{{ t.etiqueta }}</option>
                    </select>
                    <select
                        :value="r.destino"
                        :class="CONTROL"
                        aria-label="Destino"
                        :aria-invalid="Boolean(estado.errores[r.id]) && !r.destino"
                        @change="actualizar(r.id, { destino: ($event.target as HTMLSelectElement).value })"
                    >
                        <option value="">Elegir…</option>
                        <template v-if="r.destino_tipo === 'sucursal'">
                            <option v-for="s in sucursales" :key="s.uuid" :value="s.uuid">{{ s.nombre }}</option>
                        </template>
                        <template v-else-if="r.destino_tipo === 'ruta'">
                            <option v-for="ru in rutas" :key="ru.uuid" :value="ru.uuid">{{ ru.clave }} · {{ ru.nombre }}</option>
                        </template>
                        <template v-else-if="usuario">
                            <option :value="usuario.uuid">{{ usuario.nombre }}</option>
                        </template>
                    </select>
                    <div class="relative">
                        <input
                            :value="r.valor"
                            inputmode="decimal"
                            :class="['cifra pr-6 text-right', CONTROL]"
                            :aria-label="modo === 'porcentaje' ? 'Porcentaje' : 'Monto'"
                            :aria-invalid="Boolean(estado.errores[r.id]) && Boolean(r.destino)"
                            @input="actualizar(r.id, { valor: ($event.target as HTMLInputElement).value.replace(/[^\d.]/g, '') })"
                        />
                        <span class="pointer-events-none absolute top-1/2 right-2 -translate-y-1/2 text-xs text-muted-foreground">{{
                            modo === 'porcentaje' ? '%' : '$'
                        }}</span>
                    </div>
                    <Button type="button" variant="ghost" size="icon-sm" aria-label="Quitar renglón" @click="quitar(r.id)">
                        <Trash2 class="size-4" aria-hidden="true" />
                    </Button>
                </div>
                <p v-if="estado.errores[r.id]" class="animate-aparecer text-xs text-negativo">{{ estado.errores[r.id] }}</p>
            </li>
        </TransitionGroup>

        <div class="flex flex-wrap gap-2">
            <Button type="button" variant="outline" size="sm" @click="agregar('sucursal')"><Plus class="size-4" aria-hidden="true" />Sucursal</Button>
            <Button type="button" variant="outline" size="sm" @click="agregar('ruta')"><Plus class="size-4" aria-hidden="true" />Ruta</Button>
            <Button v-if="usuario" type="button" variant="outline" size="sm" @click="agregar('usuario')">
                <Plus class="size-4" aria-hidden="true" />Colaborador
            </Button>
        </div>

        <div v-if="renglones.length" class="space-y-1.5 rounded-md border bg-muted/30 p-3" aria-live="polite">
            <div class="h-1.5 overflow-hidden rounded-full bg-muted">
                <div
                    :class="[
                        'h-full origin-left rounded-full transition-[transform,background-color] duration-(--dur-media) ease-(--ease-estandar)',
                        estado.cuadra ? 'bg-positivo' : sobra ? 'bg-negativo' : 'bg-primary',
                    ]"
                    :style="{ transform: `scaleX(${avance})` }"
                />
            </div>
            <p class="flex flex-wrap items-center justify-between gap-2 text-sm">
                <span class="text-muted-foreground">
                    Repartido:
                    <span v-if="modo === 'porcentaje'" class="cifra font-medium text-foreground">{{ estado.suma }} %</span>
                    <Monto v-else :valor="estado.suma" class="font-medium" />
                </span>
                <span v-if="estado.cuadra" class="font-medium text-positivo">Cuadra</span>
                <span v-else-if="sobra" class="text-negativo">
                    Sobran
                    <template v-if="modo === 'porcentaje'">{{ estado.diferencia.slice(1) }} %</template>
                    <Monto v-else :valor="estado.diferencia.slice(1)" />
                </span>
                <span v-else class="text-pendiente">
                    Faltan
                    <template v-if="modo === 'porcentaje'">{{ estado.diferencia }} %</template>
                    <Monto v-else :valor="estado.diferencia" />
                </span>
            </p>
        </div>
    </div>
</template>
