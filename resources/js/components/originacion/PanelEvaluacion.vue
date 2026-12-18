<script setup lang="ts">
import { computed } from 'vue';
import { CircleAlert, CircleCheck, CircleX, ShieldCheck } from '@lucide/vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import Monto from '@/components/nucleo/Monto.vue';
import type { Evaluacion } from '@/lib/api/originacion';
import type { RolEstado } from '@/lib/estados';
import { formatearTasa } from '@/lib/formato';
import { etiquetaCatalogo } from './flujo';

/** Evaluación de riesgo: decisión sugerida, capacidad de pago, motivos de Riesgos y reglas. */
const props = defineProps<{ evaluacion: Evaluacion }>();

const DECISION: Record<
    string,
    { etiqueta: string; rol: RolEstado; icono: typeof CircleCheck }
> = {
    aprobar: {
        etiqueta: 'Sugiere aprobar',
        rol: 'positivo',
        icono: CircleCheck,
    },
    revisar: {
        etiqueta: 'Sugiere revisar',
        rol: 'pendiente',
        icono: CircleAlert,
    },
    rechazar: { etiqueta: 'Sugiere rechazar', rol: 'negativo', icono: CircleX },
};

const decision = computed(
    () => DECISION[props.evaluacion.decision_sugerida] ?? DECISION.revisar!,
);
const motivos = computed(() => props.evaluacion.riesgo.motivos ?? []);

/** Proporción cuota/ingreso vs máximo permitido, para la barra (solo presentación). */
const uso = computed(() => {
    const r = Number(props.evaluacion.ratio_cuota_ingreso ?? 0);
    const max = Number(props.evaluacion.ratio_maximo_cuota_ingreso ?? 0);

    return max > 0 ? Math.min(1, r / max) : 0;
});

const TONO: Record<RolEstado, string> = {
    positivo: 'border-positivo/30 bg-positivo-tenue text-positivo',
    pendiente: 'border-pendiente/30 bg-pendiente-tenue text-pendiente',
    negativo: 'border-negativo/30 bg-negativo-tenue text-negativo',
    vencido: 'border-vencido/30 bg-vencido-tenue text-vencido',
    revertido: '',
    info: '',
    neutro: '',
};
</script>

<template>
    <div class="grid gap-4 xl:grid-cols-3">
        <section
            :class="[
                'flex flex-col gap-3 rounded-lg border p-4',
                TONO[decision.rol],
            ]"
            aria-labelledby="t-decision"
        >
            <div class="flex items-center gap-2">
                <component
                    :is="decision.icono"
                    class="size-5"
                    aria-hidden="true"
                />
                <h3 id="t-decision" class="text-subtitulo">
                    {{ decision.etiqueta }}
                </h3>
            </div>
            <dl class="grid grid-cols-2 gap-y-1.5 text-sm text-foreground">
                <dt class="text-muted-foreground">Evaluación</dt>
                <dd class="text-right cifra">#{{ evaluacion.numero }}</dd>
                <dt class="text-muted-foreground">Puntaje</dt>
                <dd class="text-right cifra">
                    {{ evaluacion.puntaje_total ?? '—' }}
                    <span
                        v-if="
                            evaluacion.puntaje_minimo_sugerir_aprobar !== null
                        "
                        class="text-muted-foreground"
                        >/ mín.
                        {{ evaluacion.puntaje_minimo_sugerir_aprobar }}</span
                    >
                </dd>
                <dt class="text-muted-foreground">Política de riesgo</dt>
                <dd class="text-right">
                    {{ evaluacion.riesgo.politica.clave ?? '—'
                    }}<span
                        v-if="evaluacion.riesgo.politica.version"
                        class="text-muted-foreground"
                    >
                        v{{ evaluacion.riesgo.politica.version }}</span
                    >
                </dd>
                <dt class="text-muted-foreground">Resultado de riesgo</dt>
                <dd class="text-right">
                    <InsigniaEstado
                        :estado="evaluacion.riesgo.resultado"
                        :etiqueta="
                            etiquetaCatalogo(evaluacion.riesgo.resultado)
                        "
                        :rol="DECISION[evaluacion.riesgo.resultado]?.rol"
                    />
                </dd>
                <dt class="text-muted-foreground">Score de buró</dt>
                <dd class="text-right cifra">
                    {{ evaluacion.riesgo.score_buro ?? 'Sin consulta' }}
                </dd>
                <dt class="text-muted-foreground">Evaluada</dt>
                <dd class="text-right">
                    <Fecha :valor="evaluacion.evaluado_en" modo="fecha_hora" />
                </dd>
            </dl>
        </section>

        <section
            class="space-y-3 rounded-lg border bg-card p-4 xl:col-span-2"
            aria-labelledby="t-capacidad"
        >
            <header class="flex items-center gap-2">
                <h3 id="t-capacidad" class="text-subtitulo">
                    Capacidad de pago
                </h3>
                <InsigniaEstado
                    class="ml-auto"
                    :estado="
                        evaluacion.cumple_capacidad ? 'cumple' : 'no_cumple'
                    "
                    :etiqueta="
                        evaluacion.cumple_capacidad ? 'Cumple' : 'No cumple'
                    "
                    :rol="evaluacion.cumple_capacidad ? 'positivo' : 'negativo'"
                />
            </header>
            <dl class="grid grid-cols-2 gap-x-6 gap-y-2 text-sm sm:grid-cols-4">
                <div>
                    <dt class="text-meta text-muted-foreground">
                        Ingreso mensual
                    </dt>
                    <dd><Monto :valor="evaluacion.ingreso_total_mensual" /></dd>
                </div>
                <div>
                    <dt class="text-meta text-muted-foreground">
                        Egreso mensual
                    </dt>
                    <dd><Monto :valor="evaluacion.egreso_total_mensual" /></dd>
                </div>
                <div>
                    <dt class="text-meta text-muted-foreground">Disponible</dt>
                    <dd>
                        <Monto :valor="evaluacion.ingreso_disponible_mensual" />
                    </dd>
                </div>
                <div>
                    <dt class="text-meta text-muted-foreground">
                        Cuota mensual
                    </dt>
                    <dd>
                        <Monto :valor="evaluacion.cuota_mensual_equivalente" />
                    </dd>
                </div>
            </dl>
            <div class="space-y-1.5">
                <div
                    class="flex items-baseline justify-between text-xs text-muted-foreground"
                >
                    <span>Cuota sobre ingreso</span>
                    <span class="cifra"
                        >{{ formatearTasa(evaluacion.ratio_cuota_ingreso) }} de
                        {{
                            formatearTasa(evaluacion.ratio_maximo_cuota_ingreso)
                        }}
                        permitido</span
                    >
                </div>
                <div class="h-2 overflow-hidden rounded-full bg-muted">
                    <div
                        :class="[
                            'h-full origin-left animate-entrar rounded-full',
                            evaluacion.cumple_capacidad
                                ? 'bg-positivo'
                                : 'bg-negativo',
                        ]"
                        :style="{ transform: `scaleX(${uso})` }"
                    />
                </div>
            </div>
        </section>

        <section
            class="space-y-3 rounded-lg border bg-card p-4 xl:col-span-3"
            aria-labelledby="t-motivos"
        >
            <h3 id="t-motivos" class="flex items-center gap-2 text-subtitulo">
                <ShieldCheck
                    class="size-4 text-muted-foreground"
                    aria-hidden="true"
                />Motivos de riesgo
            </h3>
            <p v-if="!motivos.length" class="text-sm text-muted-foreground">
                La política de riesgo no encontró observaciones.
            </p>
            <ul v-else class="divide-y">
                <li
                    v-for="(m, i) in motivos"
                    :key="m.clave"
                    class="flex animate-entrar items-start gap-3 py-2.5"
                    :style="{ animationDelay: `${i * 35}ms` }"
                >
                    <InsigniaEstado
                        :estado="m.resultado"
                        :etiqueta="etiquetaCatalogo(m.resultado)"
                        :rol="DECISION[m.resultado]?.rol ?? 'neutro'"
                    />
                    <div class="min-w-0 flex-1">
                        <p class="text-sm">{{ m.explicacion }}</p>
                        <p class="cifra text-xs text-muted-foreground">
                            {{ etiquetaCatalogo(m.variable) }}: observado
                            {{ m.observado ?? '—' }} · umbral {{ m.operador }}
                            {{ m.umbral }}
                        </p>
                    </div>
                </li>
            </ul>
        </section>

        <section
            v-if="evaluacion.reglas?.length"
            class="rounded-lg border bg-card p-4 xl:col-span-3"
            aria-labelledby="t-reglas"
        >
            <h3 id="t-reglas" class="mb-2 text-subtitulo">
                Reglas de evaluación
            </h3>
            <table class="w-full text-tabla">
                <thead>
                    <tr class="border-b">
                        <th
                            scope="col"
                            class="h-8 text-left text-meta text-muted-foreground"
                        >
                            Regla
                        </th>
                        <th
                            scope="col"
                            class="h-8 text-right text-meta text-muted-foreground"
                        >
                            Observado
                        </th>
                        <th
                            scope="col"
                            class="h-8 text-right text-meta text-muted-foreground"
                        >
                            Puntaje
                        </th>
                        <th
                            scope="col"
                            class="h-8 text-right text-meta text-muted-foreground"
                        >
                            Resultado
                        </th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="r in evaluacion.reglas"
                        :key="r.clave"
                        class="h-9 border-b last:border-0"
                    >
                        <th scope="row" class="text-left font-normal">
                            {{ etiquetaCatalogo(r.clave) }}
                            <span class="text-xs text-muted-foreground"
                                >v{{ r.version }}</span
                            >
                        </th>
                        <td class="text-right cifra">
                            {{ r.valor_observado ?? '—' }}
                        </td>
                        <td class="text-right cifra">
                            {{ r.puntaje_aplicado ?? '—' }}
                        </td>
                        <td class="text-right">
                            <InsigniaEstado
                                :estado="r.cumplida ? 'cumple' : 'no_cumple'"
                                :etiqueta="r.cumplida ? 'Cumple' : 'No cumple'"
                                :rol="r.cumplida ? 'positivo' : 'pendiente'"
                            />
                        </td>
                    </tr>
                </tbody>
            </table>
        </section>
    </div>
</template>
