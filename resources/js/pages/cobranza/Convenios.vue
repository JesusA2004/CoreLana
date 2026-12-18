<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { CircleCheck, FileText, Handshake, XCircle } from '@lucide/vue';
import { toast } from 'vue-sonner';
import Paginador from '@/components/cobranza/Paginador.vue';
import { useContratos } from '@/components/cobranza/useContratos';
import DialogoConfirmar from '@/components/nucleo/DialogoConfirmar.vue';
import EncabezadoPagina from '@/components/nucleo/EncabezadoPagina.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import Monto from '@/components/nucleo/Monto.vue';
import PanelDetalle from '@/components/nucleo/PanelDetalle.vue';
import Segmentos from '@/components/rutas/Segmentos.vue';
import { Button } from '@/components/ui/button';
import { useConsulta } from '@/composables/useConsulta';
import { usePermisos } from '@/composables/usePuede';
import { cobranzaApi } from '@/lib/api/cobranza';
import type { Convenio, EstadoConvenio, PaginaNumerada } from '@/lib/api/cobranza';
import type { RolEstado } from '@/lib/estados';

defineOptions({ layout: { breadcrumbs: [{ title: 'Cobranza y campo', href: '/cobranza/cola' }, { title: 'Convenios de pago', href: '/cobranza/convenios' }] } });

const { puede } = usePermisos();
const puedeAutorizar = puede('cobranza.convenio.autorizar');
const puedeCancelar = puede('cobranza.convenio.cancelar');
const puedePdf = puede('cobranza.convenio.pdf');
const estado = ref<'todos' | EstadoConvenio>('pendiente_autorizacion');
const pagina = ref(1);
const POR_PAGINA = 25;
const { contratos, resolver } = useContratos();

const consulta = useConsulta<PaginaNumerada<Convenio>>(
    (senal) => cobranzaApi.convenios({ estado: estado.value === 'todos' ? undefined : estado.value, page: pagina.value, por_pagina: POR_PAGINA }, senal),
    { dependencias: [estado, pagina] },
);

watch(estado, () => (pagina.value = 1));
watch(
    () => consulta.datos.value,
    (d) => d && void resolver(d.data.map((c) => c.credito_uuid)),
);

const convenios = computed(() => consulta.datos.value?.data ?? []);
const opciones = [
    { valor: 'pendiente_autorizacion' as const, etiqueta: 'Por autorizar' },
    { valor: 'vigente' as const, etiqueta: 'Vigentes' },
    { valor: 'roto' as const, etiqueta: 'Rotos' },
    { valor: 'cumplido' as const, etiqueta: 'Cumplidos' },
    { valor: 'todos' as const, etiqueta: 'Todos' },
];

const ESTADOS: Record<EstadoConvenio, { rol: RolEstado; etiqueta: string }> = {
    pendiente_autorizacion: { rol: 'pendiente', etiqueta: 'Por autorizar' },
    vigente: { rol: 'info', etiqueta: 'Vigente' },
    cumplido: { rol: 'positivo', etiqueta: 'Cumplido' },
    roto: { rol: 'vencido', etiqueta: 'Roto' },
    cancelado: { rol: 'revertido', etiqueta: 'Cancelado' },
    escalado: { rol: 'revertido', etiqueta: 'Escalado a reestructura' },
};

const seleccionado = ref<Convenio | null>(null);
const abierto = computed({
    get: () => seleccionado.value !== null,
    set: (v: boolean) => !v && (seleccionado.value = null),
});

const procesando = ref(false);
const confirmarAutorizar = ref(false);
const confirmarCancelar = ref(false);
const errorAccion = ref<unknown>(null);

async function ejecutar(accion: () => Promise<{ data: Convenio }>, mensaje: string): Promise<void> {
    procesando.value = true;
    errorAccion.value = null;

    try {
        seleccionado.value = (await accion()).data;
        toast.success(mensaje);
        confirmarAutorizar.value = false;
        confirmarCancelar.value = false;
        await consulta.recargar();
    } catch (e) {
        errorAccion.value = e;
    } finally {
        procesando.value = false;
    }
}

function cubierto(c: Convenio): number {
    return c.pagos.filter((p) => p.estado === 'cubierto' || p.estado === 'pagado').length;
}
</script>

<template>
    <Head title="Convenios de pago" />

    <div class="flex flex-col gap-5 p-4 md:p-6">
        <EncabezadoPagina titulo="Convenios de pago">
            <template #acciones>
                <Segmentos v-model="estado" :opciones="opciones" etiqueta="Estado del convenio" />
            </template>
        </EncabezadoPagina>

        <EstadoError v-if="consulta.error.value" :error="consulta.error.value" @reintentar="consulta.recargar" />
        <div v-else-if="consulta.cargando.value && !consulta.datos.value" class="space-y-2">
            <div v-for="n in 5" :key="n" class="h-16 animate-pulso rounded-lg bg-muted" />
        </div>
        <EstadoVacio v-else-if="convenios.length === 0" titulo="Sin convenios en este estado" :icono="Handshake" />

        <div v-else class="overflow-hidden rounded-lg border bg-card">
            <table class="w-full text-tabla">
                <thead class="border-b bg-muted/40 text-left text-meta text-muted-foreground">
                    <tr>
                        <th class="px-3 py-2 font-medium">Folio</th>
                        <th class="px-3 py-2 font-medium">Contrato</th>
                        <th class="px-3 py-2 text-right font-medium">Monto</th>
                        <th class="px-3 py-2 text-right font-medium">Pagos</th>
                        <th class="px-3 py-2 font-medium">Inicio</th>
                        <th class="px-3 py-2 font-medium">Estado</th>
                    </tr>
                </thead>
                <TransitionGroup tag="tbody" name="lista">
                    <tr
                        v-for="c in convenios"
                        :key="c.uuid"
                        class="h-fila cursor-pointer border-b last:border-0 transition-colors duration-(--dur-instant) hover:bg-muted/50"
                        :class="seleccionado?.uuid === c.uuid ? 'bg-muted' : ''"
                        tabindex="0"
                        @click="seleccionado = c"
                        @keydown.enter="seleccionado = c"
                    >
                        <td class="clave px-3">{{ c.folio }}</td>
                        <td class="px-3">
                            <span class="clave">{{ c.credito_uuid ? contratos[c.credito_uuid]?.numero ?? '…' : '—' }}</span>
                            <span class="block truncate text-xs text-muted-foreground">{{ c.credito_uuid ? contratos[c.credito_uuid]?.cliente ?? '' : '' }}</span>
                        </td>
                        <td class="px-3 text-right"><Monto :valor="c.monto_total" /></td>
                        <td class="cifra px-3 text-right">{{ cubierto(c) }} / {{ c.numero_pagos }}</td>
                        <td class="px-3"><Fecha :valor="c.fecha_inicio" /></td>
                        <td class="px-3"><InsigniaEstado :estado="c.estado" :rol="ESTADOS[c.estado].rol" :etiqueta="ESTADOS[c.estado].etiqueta" /></td>
                    </tr>
                </TransitionGroup>
            </table>
        </div>

        <Paginador
            v-if="consulta.datos.value"
            :pagina="pagina"
            :por-pagina="POR_PAGINA"
            :total="consulta.datos.value.meta.total"
            @cambiar="(n) => (pagina = n)"
        />

        <PanelDetalle v-model:abierto="abierto" :titulo="seleccionado ? `Convenio ${seleccionado.folio}` : 'Convenio'">
            <template v-if="seleccionado" #antes>
                <InsigniaEstado class="self-start" :estado="seleccionado.estado" :rol="ESTADOS[seleccionado.estado].rol" :etiqueta="ESTADOS[seleccionado.estado].etiqueta" />
            </template>
            <template v-if="seleccionado">
                <dl class="grid grid-cols-2 gap-3 text-sm">
                    <div>
                        <dt class="text-meta text-muted-foreground">Monto total</dt>
                        <dd><Monto :valor="seleccionado.monto_total" tamano="lg" /></dd>
                    </div>
                    <div>
                        <dt class="text-meta text-muted-foreground">Crédito</dt>
                        <dd>
                            <Link v-if="seleccionado.credito_uuid" :href="`/creditos/${seleccionado.credito_uuid}`" class="clave text-primary hover:underline">
                                {{ contratos[seleccionado.credito_uuid]?.numero ?? 'Ver crédito' }}
                            </Link>
                        </dd>
                    </div>
                    <div>
                        <dt class="text-meta text-muted-foreground">Inicio</dt>
                        <dd><Fecha :valor="seleccionado.fecha_inicio" /></dd>
                    </div>
                    <div>
                        <dt class="text-meta text-muted-foreground">Tolerancia</dt>
                        <dd class="cifra">{{ seleccionado.dias_tolerancia }} días</dd>
                    </div>
                    <div v-if="seleccionado.motivo" class="col-span-2">
                        <dt class="text-meta text-muted-foreground">Motivo</dt>
                        <dd>{{ seleccionado.motivo }}</dd>
                    </div>
                    <div v-if="seleccionado.motivo_cancelacion" class="col-span-2">
                        <dt class="text-meta text-muted-foreground">Motivo de cancelación</dt>
                        <dd>{{ seleccionado.motivo_cancelacion }}</dd>
                    </div>
                </dl>

                <section aria-labelledby="t-pagos-conv" class="space-y-2">
                    <h3 id="t-pagos-conv" class="text-subtitulo">Calendario del convenio</h3>
                    <ol class="relative space-y-1.5 border-l pl-4">
                        <li v-for="p in seleccionado.pagos" :key="p.numero" class="relative flex items-center gap-3 text-sm">
                            <span
                                class="absolute -left-[21px] size-2.5 rounded-full ring-2 ring-card"
                                :class="p.estado === 'cubierto' || p.estado === 'pagado' ? 'bg-positivo' : p.estado === 'vencido' ? 'bg-vencido' : 'bg-muted-foreground/40'"
                                aria-hidden="true"
                            />
                            <span class="cifra w-6 text-muted-foreground">{{ p.numero }}</span>
                            <Fecha :valor="p.fecha" class="w-24" />
                            <InsigniaEstado :estado="p.estado" />
                            <span class="ml-auto text-right"><Monto :valor="p.monto_cubierto" /> / <Monto :valor="p.monto" /></span>
                        </li>
                    </ol>
                </section>
            </template>
            <template v-if="seleccionado" #acciones>
                <Button v-if="puedePdf && seleccionado.estado !== 'pendiente_autorizacion'" variant="outline" as-child>
                    <a :href="cobranzaApi.urlPdfConvenio(seleccionado.uuid)" target="_blank" rel="noopener"><FileText class="size-4" aria-hidden="true" /> Convenio PDF</a>
                </Button>
                <Button
                    v-if="puedeCancelar && ['pendiente_autorizacion', 'vigente'].includes(seleccionado.estado)"
                    variant="ghost"
                    class="text-negativo"
                    @click="confirmarCancelar = true"
                >
                    <XCircle class="size-4" aria-hidden="true" /> Cancelar
                </Button>
                <Button v-if="puedeAutorizar && seleccionado.estado === 'pendiente_autorizacion'" @click="confirmarAutorizar = true">
                    <CircleCheck class="size-4" aria-hidden="true" /> Autorizar
                </Button>
            </template>
        </PanelDetalle>

        <DialogoConfirmar
            v-model:abierto="confirmarAutorizar"
            titulo="Autorizar convenio"
            texto-confirmar="Autorizar"
            :procesando="procesando"
            :error="errorAccion"
            @confirmar="seleccionado && ejecutar(() => cobranzaApi.autorizarConvenio(seleccionado!.uuid), 'Convenio autorizado.')"
        >
            <p v-if="seleccionado" class="text-sm">
                {{ seleccionado.numero_pagos }} pagos por <Monto :valor="seleccionado.monto_total" /> desde el <Fecha :valor="seleccionado.fecha_inicio" />.
            </p>
        </DialogoConfirmar>
        <DialogoConfirmar
            v-model:abierto="confirmarCancelar"
            titulo="Cancelar convenio"
            texto-confirmar="Cancelar convenio"
            destructivo
            pedir-motivo
            :motivo-minimo="3"
            :procesando="procesando"
            :error="errorAccion"
            @confirmar="(m) => seleccionado && ejecutar(() => cobranzaApi.cancelarConvenio(seleccionado!.uuid, m), 'Convenio cancelado.')"
        />
    </div>
</template>
