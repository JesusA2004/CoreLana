<script setup lang="ts">
import { Plus, X } from '@lucide/vue';
import type { Condicion } from '@/lib/ticket';
import { cambiarOperador, OPERADORES } from './estudio';
import type { OperadorCondicion } from './estudio';

defineOptions({ name: 'EditorCondicion' });

/** Constructor de `visible_si`: operador, variable y valor; `y`/`o`/`no` anidan hasta 4 niveles. */
const props = withDefaults(
    defineProps<{
        modelValue: Condicion;
        variables: string[];
        profundidad?: number;
        maximo?: number;
    }>(),
    { profundidad: 0, maximo: 4 },
);

const emit = defineEmits<{
    'update:modelValue': [valor: Condicion];
    quitar: [];
}>();

const operadores = OPERADORES.filter(
    (o) =>
        props.profundidad < props.maximo - 1 ||
        !['y', 'o', 'no'].includes(o.op),
);

function operador(op: string): void {
    emit(
        'update:modelValue',
        cambiarOperador(
            props.modelValue,
            op as OperadorCondicion,
            props.variables[0] ?? 'pago.monto',
        ),
    );
}

function variable(nombre: string): void {
    const c = props.modelValue;

    if ('var' in c) {
        emit('update:modelValue', { ...c, var: nombre } as Condicion);
    }
}

function valor(texto: string): void {
    const c = props.modelValue;

    if (c.op === 'igual' || c.op === 'distinto') {
        emit('update:modelValue', {
            ...c,
            valor: texto === 'true' ? true : texto === 'false' ? false : texto,
        });
    } else if (c.op === 'mayor_que') {
        emit('update:modelValue', { ...c, valor: texto });
    }
}

function hija(i: number, nueva: Condicion): void {
    const c = props.modelValue;

    if (c.op === 'no') {
        emit('update:modelValue', { op: 'no', condicion: nueva });
    } else if (c.op === 'y' || c.op === 'o') {
        emit('update:modelValue', {
            op: c.op,
            condiciones: c.condiciones.map((x, j) => (j === i ? nueva : x)),
        });
    }
}

function quitarHija(i: number): void {
    const c = props.modelValue;

    if ((c.op === 'y' || c.op === 'o') && c.condiciones.length > 1) {
        emit('update:modelValue', {
            op: c.op,
            condiciones: c.condiciones.filter((_, j) => j !== i),
        });
    }
}

function agregarHija(): void {
    const c = props.modelValue;

    if ((c.op === 'y' || c.op === 'o') && c.condiciones.length < 8) {
        emit('update:modelValue', {
            op: c.op,
            condiciones: [
                ...c.condiciones,
                { op: 'existe', var: props.variables[0] ?? 'pago.monto' },
            ],
        });
    }
}

const clase =
    'h-8 rounded-md border border-input bg-card px-2 text-sm focus-visible:outline-2 focus-visible:outline-ring';
</script>

<template>
    <div
        class="space-y-2"
        :class="profundidad > 0 ? 'border-l-2 border-primary/25 pl-3' : ''"
    >
        <div class="flex flex-wrap items-center gap-1.5">
            <select
                :class="clase"
                :value="modelValue.op"
                aria-label="Condición"
                @change="operador(($event.target as HTMLSelectElement).value)"
            >
                <option v-for="o in operadores" :key="o.op" :value="o.op">
                    {{ o.etiqueta }}
                </option>
            </select>
            <select
                v-if="'var' in modelValue"
                :class="[clase, 'min-w-0 flex-1']"
                :value="modelValue.var"
                aria-label="Variable"
                @change="variable(($event.target as HTMLSelectElement).value)"
            >
                <option v-for="v in variables" :key="v" :value="v">
                    {{ v }}
                </option>
            </select>
            <input
                v-if="'valor' in modelValue"
                :class="[clase, 'w-24']"
                :value="String(modelValue.valor)"
                aria-label="Valor"
                maxlength="120"
                @input="valor(($event.target as HTMLInputElement).value)"
            />
            <button
                v-if="profundidad > 0"
                type="button"
                class="flex size-7 items-center justify-center rounded-md text-muted-foreground hover:bg-muted hover:text-foreground"
                aria-label="Quitar condición"
                @click="emit('quitar')"
            >
                <X class="size-3.5" aria-hidden="true" />
            </button>
        </div>

        <EditorCondicion
            v-if="modelValue.op === 'no'"
            :model-value="modelValue.condicion"
            :variables="variables"
            :profundidad="profundidad + 1"
            :maximo="maximo"
            @update:model-value="(c) => hija(0, c)"
            @quitar="
                emit(
                    'update:modelValue',
                    modelValue.op === 'no' ? modelValue.condicion : modelValue,
                )
            "
        />
        <template v-else-if="modelValue.op === 'y' || modelValue.op === 'o'">
            <EditorCondicion
                v-for="(c, i) in modelValue.condiciones"
                :key="i"
                :model-value="c"
                :variables="variables"
                :profundidad="profundidad + 1"
                :maximo="maximo"
                @update:model-value="(n) => hija(i, n)"
                @quitar="quitarHija(i)"
            />
            <button
                v-if="modelValue.condiciones.length < 8"
                type="button"
                class="inline-flex items-center gap-1 rounded-md px-2 py-1 text-xs text-primary hover:bg-primary/10"
                @click="agregarHija"
            >
                <Plus class="size-3.5" aria-hidden="true" /> Agregar condición
            </button>
        </template>
    </div>
</template>
