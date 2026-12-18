<script setup lang="ts">
import { computed, watch } from 'vue';
import { useConsulta } from '@/composables/useConsulta';
import { organizacionApi, reportesApi } from '@/lib/api/reportes';
import type { Corte } from '@/lib/api/reportes';
import { humanizar } from '@/lib/estados';
import { formatearFecha } from '@/lib/formato';
import { ESTADOS_GASTO } from './parametros';
import type { CampoParametro, ValoresParametros } from './parametros';

/** Captura de parámetros de un reporte, generada a partir de las reglas del backend. */
const props = defineProps<{
    campos: CampoParametro[];
    errores?: Record<string, string>;
    prefijo?: string;
}>();

const valores = defineModel<ValoresParametros>({ required: true });

const necesita = (t: CampoParametro['tipo']) => computed(() => props.campos.some((c) => c.tipo === t));
const conSucursales = necesita('sucursales');
const conCalendario = computed(() => props.campos.some((c) => c.tipo === 'calendario' || c.tipo === 'periodo'));
const conCorte = necesita('corte');

const sucursales = useConsulta((s) => organizacionApi.sucursales(s).then((r) => r.data), { inmediata: conSucursales.value });
const calendarios = useConsulta((s) => reportesApi.calendarios(s).then((r) => r.data), { inmediata: conCalendario.value });
const cortes = useConsulta(
    (s) => reportesApi.cortes({ estado: 'cerrado' }, s).then((r) => r.data.filter((c: Corte) => c.tipo === 'cartera')),
    { inmediata: conCorte.value },
);

const calendarioElegido = computed(() => {
    const v = valores.value.calendario;

    return typeof v === 'string' && v ? v : (calendarios.datos.value?.find((c) => c.es_principal)?.uuid ?? '');
});

const periodos = useConsulta(
    (s) => (calendarioElegido.value ? reportesApi.periodos(calendarioElegido.value, s).then((r) => r.data) : Promise.resolve([])),
    { inmediata: false },
);

watch(
    [calendarioElegido, () => props.campos.some((c) => c.tipo === 'periodo')],
    ([cal, hay]) => {
        if (cal && hay) {
            void periodos.recargar();
        }
    },
    { immediate: true },
);

const id = (clave: string) => `${props.prefijo ?? 'param'}-${clave}`;

function alternar(clave: string, valor: string): void {
    const actual = Array.isArray(valores.value[clave]) ? (valores.value[clave] as string[]) : [];
    valores.value = {
        ...valores.value,
        [clave]: actual.includes(valor) ? actual.filter((v) => v !== valor) : [...actual, valor],
    };
}

function asignar(clave: string, valor: string | boolean): void {
    valores.value = { ...valores.value, [clave]: valor };
}

const lista = (clave: string): string[] => (Array.isArray(valores.value[clave]) ? (valores.value[clave] as string[]) : []);
const texto = (clave: string): string => (typeof valores.value[clave] === 'string' ? (valores.value[clave] as string) : '');

const CONTROL = 'h-control w-full rounded-md border border-input bg-card px-3 text-sm transition-shadow duration-(--dur-instant) focus-visible:ring-2 focus-visible:ring-ring/40 focus-visible:outline-none aria-invalid:border-negativo';
</script>

<template>
    <div class="grid gap-4 sm:grid-cols-2">
        <template v-for="c in campos" :key="c.clave">
            <div
                :class="['space-y-1.5', ['sucursales', 'estados', 'corte'].includes(c.tipo) ? 'sm:col-span-2' : '']"
                :style="{ animationDelay: `${campos.indexOf(c) * 30}ms` }"
                class="animate-entrar"
            >
                <label v-if="c.tipo !== 'booleano'" :for="id(c.clave)" class="text-sm font-medium">
                    {{ c.etiqueta }}
                    <span v-if="c.obligatorio" class="text-negativo" aria-hidden="true">*</span>
                </label>

                <input
                    v-if="c.tipo === 'fecha'"
                    :id="id(c.clave)"
                    type="date"
                    :value="texto(c.clave)"
                    :class="CONTROL"
                    :aria-invalid="Boolean(errores?.[c.clave])"
                    @input="asignar(c.clave, ($event.target as HTMLInputElement).value)"
                />

                <input
                    v-else-if="c.tipo === 'entero'"
                    :id="id(c.clave)"
                    type="number"
                    inputmode="numeric"
                    :min="c.minimo"
                    :max="c.maximo"
                    :value="texto(c.clave)"
                    :class="['cifra', CONTROL]"
                    :aria-invalid="Boolean(errores?.[c.clave])"
                    @input="asignar(c.clave, ($event.target as HTMLInputElement).value)"
                />

                <select
                    v-else-if="c.tipo === 'calendario'"
                    :id="id(c.clave)"
                    :value="texto(c.clave)"
                    :class="CONTROL"
                    @change="asignar(c.clave, ($event.target as HTMLSelectElement).value)"
                >
                    <option value="">Calendario principal</option>
                    <option v-for="cal in calendarios.datos.value ?? []" :key="cal.uuid" :value="cal.uuid">{{ cal.nombre }}</option>
                </select>

                <select
                    v-else-if="c.tipo === 'periodo'"
                    :id="id(c.clave)"
                    :value="texto(c.clave)"
                    :class="CONTROL"
                    @change="asignar(c.clave, ($event.target as HTMLSelectElement).value)"
                >
                    <option value="">Usar fechas</option>
                    <option v-for="p in periodos.datos.value ?? []" :key="p.clave" :value="p.clave">
                        {{ p.clave }}{{ p.nombre ? ` · ${p.nombre}` : '' }} ({{ formatearFecha(p.desde) }} – {{ formatearFecha(p.hasta) }})
                    </option>
                </select>

                <select
                    v-else-if="c.tipo === 'corte'"
                    :id="id(c.clave)"
                    :value="texto(c.clave)"
                    :class="CONTROL"
                    :aria-invalid="Boolean(errores?.[c.clave])"
                    @change="asignar(c.clave, ($event.target as HTMLSelectElement).value)"
                >
                    <option value="">{{ cortes.cargando.value ? 'Cargando cortes…' : 'Elige un corte cerrado' }}</option>
                    <option v-for="k in cortes.datos.value ?? []" :key="k.uuid" :value="k.uuid">
                        Cartera #{{ k.secuencia }} · {{ formatearFecha(k.fecha_corte) }}
                    </option>
                </select>

                <div v-else-if="c.tipo === 'sucursales'" :id="id(c.clave)" class="flex flex-wrap gap-1.5" role="group" :aria-label="c.etiqueta">
                    <span v-if="sucursales.cargando.value" class="text-sm text-muted-foreground">Cargando sucursales…</span>
                    <button
                        v-for="s in sucursales.datos.value ?? []"
                        :key="s.uuid"
                        type="button"
                        :aria-pressed="lista(c.clave).includes(s.uuid)"
                        :class="[
                            'h-7 rounded-full border px-3 text-xs transition-[background-color,color,transform] duration-(--dur-rapida) active:scale-[0.97]',
                            lista(c.clave).includes(s.uuid) ? 'border-primary bg-primary text-primary-foreground' : 'bg-card hover:bg-muted',
                        ]"
                        @click="alternar(c.clave, s.uuid)"
                    >
                        {{ s.nombre }}
                    </button>
                    <span v-if="sucursales.datos.value && lista(c.clave).length === 0" class="self-center text-xs text-muted-foreground">
                        Todas las de tu ámbito
                    </span>
                </div>

                <div v-else-if="c.tipo === 'estados'" :id="id(c.clave)" class="flex flex-wrap gap-1.5" role="group" :aria-label="c.etiqueta">
                    <button
                        v-for="e in ESTADOS_GASTO"
                        :key="e"
                        type="button"
                        :aria-pressed="lista(c.clave).includes(e)"
                        :class="[
                            'h-7 rounded-full border px-3 text-xs transition-colors duration-(--dur-rapida)',
                            lista(c.clave).includes(e) ? 'border-primary bg-primary text-primary-foreground' : 'bg-card hover:bg-muted',
                        ]"
                        @click="alternar(c.clave, e)"
                    >
                        {{ humanizar(e) }}
                    </button>
                </div>

                <label v-else-if="c.tipo === 'booleano'" class="flex h-control cursor-pointer items-center gap-2 text-sm">
                    <input
                        :id="id(c.clave)"
                        type="checkbox"
                        class="size-4 accent-(--primary)"
                        :checked="valores[c.clave] === true"
                        @change="asignar(c.clave, ($event.target as HTMLInputElement).checked)"
                    />
                    {{ c.etiqueta }}
                </label>

                <input
                    v-else
                    :id="id(c.clave)"
                    :value="texto(c.clave)"
                    :class="CONTROL"
                    :aria-invalid="Boolean(errores?.[c.clave])"
                    maxlength="60"
                    @input="asignar(c.clave, ($event.target as HTMLInputElement).value)"
                />

                <p v-if="errores?.[c.clave]" class="animate-aparecer text-xs text-negativo" role="alert">{{ errores[c.clave] }}</p>
            </div>
        </template>
    </div>
</template>
