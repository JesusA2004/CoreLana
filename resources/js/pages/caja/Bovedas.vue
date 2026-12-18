<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { TriangleAlert, Vault } from '@lucide/vue';
import EncabezadoPagina from '@/components/nucleo/EncabezadoPagina.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import Monto from '@/components/nucleo/Monto.vue';
import { useConsulta } from '@/composables/useConsulta';
import { cajaApi } from '@/lib/api/servicios';

defineOptions({ layout: { breadcrumbs: [{ title: 'Caja y valores', href: '/caja' }, { title: 'Bóvedas', href: '/caja/bovedas' }] } });

const bovedas = useConsulta((s) => cajaApi.bovedas(s).then((r) => r.data));
</script>

<template>
    <Head title="Bóvedas" />

    <div class="flex flex-col gap-5 p-4 md:p-6">
        <EncabezadoPagina titulo="Bóvedas" />

        <EstadoError v-if="bovedas.error.value" :error="bovedas.error.value" @reintentar="bovedas.recargar" />
        <div v-else-if="!bovedas.datos.value" class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
            <div v-for="n in 3" :key="n" class="h-36 animate-pulso rounded-lg bg-muted" />
        </div>
        <EstadoVacio v-else-if="bovedas.datos.value.length === 0" titulo="Aún no hay bóvedas" :icono="Vault" />

        <ul v-else class="grid gap-4 sm:grid-cols-2 xl:grid-cols-3">
            <li
                v-for="(b, i) in bovedas.datos.value"
                :key="b.uuid"
                class="flex animate-entrar flex-col gap-3 rounded-lg border bg-card p-5"
                :class="b.excede_limite && 'border-vencido/50'"
                :style="{ animationDelay: `${i * 40}ms` }"
            >
                <div class="flex items-start justify-between gap-2">
                    <div class="min-w-0">
                        <p class="truncate font-semibold">{{ b.nombre }}</p>
                        <p class="clave text-xs text-muted-foreground">{{ b.codigo }}</p>
                    </div>
                    <InsigniaEstado :estado="b.estado" />
                </div>
                <div>
                    <p class="text-xs text-muted-foreground">Efectivo resguardado</p>
                    <Monto :valor="b.saldo_efectivo ?? '0'" :moneda="b.moneda" tamano="xl" />
                </div>
                <p v-if="b.limite_efectivo" class="text-xs text-muted-foreground">
                    Límite <Monto :valor="b.limite_efectivo" :moneda="b.moneda" />
                </p>
                <p v-if="b.excede_limite" class="flex items-center gap-1.5 text-sm text-vencido" role="status">
                    <TriangleAlert class="size-4" aria-hidden="true" />
                    Supera su límite. Programa un depósito al banco.
                </p>
            </li>
        </ul>
    </div>
</template>
