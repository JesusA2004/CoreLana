<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { Ban, Check, CheckCheck, FileText, FileUp, HandCoins, Loader2, Send, Undo2, X } from '@lucide/vue';
import { toast } from 'vue-sonner';
import DialogoConfirmar from '@/components/nucleo/DialogoConfirmar.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import Monto from '@/components/nucleo/Monto.vue';
import { Button } from '@/components/ui/button';
import { useAccionUnica } from '@/composables/useAccionUnica';
import { useConsulta } from '@/composables/useConsulta';
import { usePermisos } from '@/composables/usePuede';
import { mensajeDeError } from '@/lib/api';
import { gastosApi } from '@/lib/api/gastos';
import type { Gasto, TipoComprobante } from '@/lib/api/gastos';
import { humanizar } from '@/lib/estados';
import { hoyIso } from '@/lib/formato';
import { PASOS, ROL_ESTADO, indicePaso } from './estados';

/** Ficha del gasto: datos, avance del flujo, acciones permitidas, comprobantes e historial. */
const props = defineProps<{ gasto: Gasto }>();
const emit = defineEmits<{ cambiado: [gasto: Gasto] }>();

const { puede } = usePermisos();
const actual = ref<Gasto>(props.gasto);
watch(
    () => props.gasto,
    (g) => (actual.value = g),
);

const extras = useConsulta(
    async (s) => {
        const [historial, comprobantes] = await Promise.all([
            gastosApi.historial(actual.value.uuid, s).then((r) => r.data),
            puede('gastos.comprobante.ver') ? gastosApi.comprobantes(actual.value.uuid, s).then((r) => r.data) : Promise.resolve([]),
        ]);

        return { historial, comprobantes };
    },
    { dependencias: [() => actual.value.uuid] },
);

const paso = computed(() => indicePaso(actual.value.estado));
const cerrado = computed(() => ['rechazado', 'cancelado', 'reversado'].includes(actual.value.estado));

function aplicar(g: Gasto, mensaje: string): void {
    actual.value = g;
    emit('cambiado', g);
    toast.success(mensaje);
    void extras.recargar();
}

// Acciones simples (sin efecto financiero)
const ocupado = ref<string | null>(null);

async function simple(nombre: string, llamada: () => Promise<{ data: Gasto }>, mensaje: string): Promise<void> {
    if (ocupado.value) {
        return;
    }

    ocupado.value = nombre;

    try {
        aplicar((await llamada()).data, mensaje);
    } catch (e) {
        toast.error(mensajeDeError(e));
    } finally {
        ocupado.value = null;
    }
}

// Acciones con motivo
type ConMotivo = 'rechazar' | 'cancelar' | 'reversar' | 'autorizar';
const dialogo = ref<ConMotivo | null>(null);
const errorDialogo = ref<unknown>(null);
const procesandoDialogo = ref(false);
const reverso = useAccionUnica((clave: string, motivo: string) => gastosApi.reversar(actual.value.uuid, motivo, clave));

const TEXTOS: Record<ConMotivo, { titulo: string; boton: string; destructivo: boolean; motivo: boolean; ok: string }> = {
    autorizar: { titulo: 'Autorizar gasto', boton: 'Autorizar', destructivo: false, motivo: false, ok: 'Gasto autorizado.' },
    rechazar: { titulo: 'Rechazar gasto', boton: 'Rechazar', destructivo: true, motivo: true, ok: 'Gasto rechazado.' },
    cancelar: { titulo: 'Cancelar gasto', boton: 'Cancelar gasto', destructivo: true, motivo: true, ok: 'Gasto cancelado.' },
    reversar: { titulo: 'Reversar gasto', boton: 'Reversar', destructivo: true, motivo: true, ok: 'Gasto reversado. El dinero regresó a su origen.' },
};

async function confirmar(motivo: string): Promise<void> {
    const tipo = dialogo.value;

    if (!tipo) {
        return;
    }

    errorDialogo.value = null;

    if (tipo === 'reversar') {
        const r = await reverso.ejecutar(motivo);

        if (r) {
            dialogo.value = null;
            reverso.reiniciar();
            aplicar(r.data, TEXTOS.reversar.ok);
        } else {
            errorDialogo.value = reverso.error.value;
        }

        return;
    }

    procesandoDialogo.value = true;

    try {
        const r =
            tipo === 'autorizar'
                ? await gastosApi.autorizar(actual.value.uuid, motivo)
                : tipo === 'rechazar'
                  ? await gastosApi.rechazar(actual.value.uuid, motivo)
                  : await gastosApi.cancelar(actual.value.uuid, motivo);
        dialogo.value = null;
        aplicar(r.data, TEXTOS[tipo].ok);
    } catch (e) {
        errorDialogo.value = e;
    } finally {
        procesandoDialogo.value = false;
    }
}

const comentario = ref('');
watch(dialogo, () => (comentario.value = ''));

// Pago (financiero, Idempotency-Key)
const pagando = ref(false);
const pago = ref({ cuenta_bancaria: '', referencia: '', fecha_pago: hoyIso() });
const cuentas = useConsulta((s) => gastosApi.cuentasBancarias(s).then((r) => r.data).catch(() => []), { inmediata: false });
const accionPago = useAccionUnica((clave: string) =>
    gastosApi.pagar(
        actual.value.uuid,
        actual.value.medio_pago === 'efectivo_caja'
            ? {}
            : { cuenta_bancaria: pago.value.cuenta_bancaria || undefined, referencia: pago.value.referencia || undefined, fecha_pago: pago.value.fecha_pago },
        clave,
    ),
);

watch(pagando, (v) => {
    if (v && actual.value.medio_pago !== 'efectivo_caja' && !cuentas.datos.value) {
        void cuentas.recargar();
    }
});

async function confirmarPago(): Promise<void> {
    const r = await accionPago.ejecutar();

    if (r) {
        pagando.value = false;
        accionPago.reiniciar();
        aplicar(r.data, actual.value.medio_pago === 'efectivo_caja' ? 'Gasto pagado con el efectivo de tu caja.' : 'Pago del gasto registrado.');
    }
}

// Comprobantes
const subiendo = ref(false);
const tipoComprobante = ref<TipoComprobante>('ticket');

async function subir(ev: Event): Promise<void> {
    const input = ev.target as HTMLInputElement;
    const f = input.files?.[0];
    input.value = '';

    if (!f) {
        return;
    }

    if (f.size > 10 * 1024 * 1024) {
        toast.error('El archivo pesa más de 10 MB. Sube uno más ligero.');

        return;
    }

    subiendo.value = true;

    try {
        await gastosApi.subirComprobante(actual.value.uuid, tipoComprobante.value, f);
        toast.success('Comprobante adjuntado.');
        void extras.recargar();
    } catch (e) {
        toast.error(mensajeDeError(e));
    } finally {
        subiendo.value = false;
    }
}

const ETIQUETA_MEDIO: Record<string, string> = {
    efectivo_caja: 'Efectivo de caja',
    transferencia: 'Transferencia',
    cheque: 'Cheque',
    tarjeta_empresa: 'Tarjeta de la empresa',
};
const ETIQUETA_DESTINO: Record<string, string> = { usuario: 'Colaborador', ruta: 'Ruta', sucursal: 'Sucursal' };

const e = computed(() => actual.value.estado);
</script>

<template>
    <div class="space-y-6">
        <header class="space-y-3">
            <div class="flex flex-wrap items-center gap-2">
                <span class="clave text-sm text-muted-foreground">{{ actual.folio }}</span>
                <InsigniaEstado :estado="actual.estado" :rol="ROL_ESTADO[actual.estado]" :etiqueta="humanizar(actual.estado)" />
            </div>
            <Monto :valor="actual.total" :moneda="actual.moneda" tamano="xl" />
            <p class="text-sm text-muted-foreground">
                {{ actual.categoria?.nombre }} · {{ actual.sucursal?.nombre }} · <Fecha :valor="actual.fecha_gasto" />
            </p>
        </header>

        <!-- Avance del flujo -->
        <ol class="flex items-center gap-1" aria-label="Avance del gasto">
            <li v-for="(p, i) in PASOS" :key="p.estado" class="flex min-w-0 flex-1 flex-col gap-1.5">
                <div class="h-1 overflow-hidden rounded-full bg-muted">
                    <div
                        :class="['h-full origin-left rounded-full transition-transform duration-(--dur-lenta) ease-(--ease-salida)', cerrado ? 'bg-revertido' : 'bg-primary']"
                        :style="{ transform: `scaleX(${i <= paso ? 1 : 0})`, transitionDelay: `${i * 60}ms` }"
                    />
                </div>
                <span :class="['truncate text-[11px]', i <= paso ? 'text-foreground' : 'text-muted-foreground']">{{ p.etiqueta }}</span>
            </li>
        </ol>
        <p v-if="actual.motivo_cierre" class="rounded-md bg-revertido-tenue p-3 text-sm">{{ actual.motivo_cierre }}</p>

        <dl class="grid grid-cols-2 gap-x-4 gap-y-3 text-sm">
            <div class="col-span-2">
                <dt class="text-xs text-muted-foreground">Concepto</dt>
                <dd>{{ actual.concepto }}</dd>
            </div>
            <div>
                <dt class="text-xs text-muted-foreground">Subtotal</dt>
                <dd><Monto :valor="actual.subtotal" :moneda="actual.moneda" /></dd>
            </div>
            <div>
                <dt class="text-xs text-muted-foreground">IVA</dt>
                <dd><Monto :valor="actual.iva" :moneda="actual.moneda" /></dd>
            </div>
            <div>
                <dt class="text-xs text-muted-foreground">A cargo de la empresa</dt>
                <dd><Monto :valor="actual.monto_empresa" :moneda="actual.moneda" /></dd>
            </div>
            <div>
                <dt class="text-xs text-muted-foreground">Pagó el empleado</dt>
                <dd><Monto :valor="actual.monto_empleado" :moneda="actual.moneda" /></dd>
            </div>
            <div>
                <dt class="text-xs text-muted-foreground">Se paga con</dt>
                <dd>{{ ETIQUETA_MEDIO[actual.medio_pago] ?? actual.medio_pago }}</dd>
            </div>
            <div>
                <dt class="text-xs text-muted-foreground">Solicitó</dt>
                <dd>{{ actual.solicitante?.nombre ?? '—' }}</dd>
            </div>
            <div v-if="actual.proveedor">
                <dt class="text-xs text-muted-foreground">Proveedor</dt>
                <dd>{{ actual.proveedor.nombre }}</dd>
            </div>
            <div v-if="actual.autorizado_por">
                <dt class="text-xs text-muted-foreground">Autorizó</dt>
                <dd>{{ actual.autorizado_por.nombre }}</dd>
            </div>
            <div v-if="actual.justificacion" class="col-span-2">
                <dt class="text-xs text-muted-foreground">Justificación</dt>
                <dd>{{ actual.justificacion }}</dd>
            </div>
        </dl>

        <section class="space-y-2">
            <h3 class="text-meta text-muted-foreground">Cargado a</h3>
            <ul v-if="actual.prorrateado && actual.prorrateo?.length" class="divide-y rounded-md border">
                <li v-for="(p, i) in actual.prorrateo" :key="i" class="flex items-center gap-3 px-3 py-2 text-sm">
                    <span class="w-24 text-xs text-muted-foreground">{{ ETIQUETA_DESTINO[p.destino_tipo] }}</span>
                    <span class="flex-1 truncate">{{ p.destino?.nombre ?? '—' }}</span>
                    <span class="cifra w-16 text-right text-muted-foreground">{{ Number(p.porcentaje).toLocaleString('es-MX', { maximumFractionDigits: 4 }) }} %</span>
                    <Monto :valor="p.monto" :moneda="actual.moneda" class="w-28 text-right" />
                </li>
            </ul>
            <p v-else class="text-sm">
                {{ humanizar(actual.alcance_atribucion) }}
                <template v-if="actual.atribuido_a.colaborador"> · {{ actual.atribuido_a.colaborador.nombre }}</template>
                <template v-if="actual.atribuido_a.ruta"> · {{ actual.atribuido_a.ruta.clave }} {{ actual.atribuido_a.ruta.nombre }}</template>
            </p>
        </section>

        <section v-if="puede('gastos.comprobante.ver')" class="space-y-2">
            <header class="flex items-center justify-between gap-2">
                <h3 class="text-meta text-muted-foreground">Comprobantes</h3>
                <div v-if="puede('gastos.comprobante.subir') && !cerrado" class="flex items-center gap-2">
                    <select v-model="tipoComprobante" class="h-8 rounded-md border border-input bg-card px-2 text-xs" aria-label="Tipo de comprobante">
                        <option value="ticket">Ticket</option>
                        <option value="foto">Foto</option>
                        <option value="cfdi_xml">Factura XML</option>
                        <option value="cfdi_pdf">Factura PDF</option>
                        <option value="otro">Otro</option>
                    </select>
                    <label class="inline-flex h-8 cursor-pointer items-center gap-1.5 rounded-md border px-2.5 text-xs hover:bg-muted">
                        <Loader2 v-if="subiendo" class="size-3.5 animate-spin" aria-hidden="true" />
                        <FileUp v-else class="size-3.5" aria-hidden="true" />
                        Adjuntar
                        <input type="file" class="sr-only" accept="image/*,.pdf,.xml" :disabled="subiendo" @change="subir" />
                    </label>
                </div>
            </header>
            <div v-if="extras.cargando.value && !extras.datos.value" class="h-12 animate-pulso rounded-md bg-muted" />
            <p v-else-if="(extras.datos.value?.comprobantes ?? []).length === 0" class="text-sm text-muted-foreground">Sin comprobantes.</p>
            <TransitionGroup v-else tag="ul" name="lista" class="relative space-y-1.5">
                <li v-for="c in extras.datos.value?.comprobantes" :key="c.uuid">
                    <a
                        :href="gastosApi.urlComprobante(actual.uuid, c.uuid)"
                        class="flex items-center gap-3 rounded-md border px-3 py-2 text-sm transition-colors hover:bg-muted"
                        target="_blank"
                        rel="noopener"
                    >
                        <FileText class="size-4 text-primary" aria-hidden="true" />
                        <span class="flex-1 truncate">{{ c.nombre_original ?? humanizar(c.tipo) }}</span>
                        <span v-if="c.cfdi" class="clave text-[11px] text-info">CFDI</span>
                        <Fecha :valor="c.subido_en" modo="relativo" class="text-xs text-muted-foreground" />
                    </a>
                </li>
            </TransitionGroup>
        </section>

        <section v-if="extras.datos.value?.historial.historial.length" class="space-y-2">
            <h3 class="text-meta text-muted-foreground">Historial</h3>
            <ol class="relative space-y-3 border-l pl-4">
                <li v-for="(h, i) in extras.datos.value.historial.historial" :key="i" class="relative animate-entrar text-sm" :style="{ animationDelay: `${i * 40}ms` }">
                    <span class="absolute top-1.5 -left-[21px] size-2.5 rounded-full border-2 border-card bg-primary" aria-hidden="true" />
                    <p class="font-medium">{{ humanizar(h.estado_nuevo) }}</p>
                    <p v-if="h.motivo" class="text-muted-foreground">{{ h.motivo }}</p>
                    <p class="text-xs text-muted-foreground"><Fecha :valor="h.registrado_en" modo="fecha_hora" /></p>
                </li>
            </ol>
        </section>
        <EstadoError v-if="extras.error.value" :error="extras.error.value" compacto @reintentar="extras.recargar" />

        <!-- Acciones del flujo -->
        <div class="sticky bottom-0 -mx-5 flex flex-wrap justify-end gap-2 border-t bg-card/95 px-5 py-3 backdrop-blur">
            <Button v-if="['borrador', 'solicitado', 'autorizado'].includes(e) && puede('gastos.gasto.cancelar')" variant="ghost" @click="dialogo = 'cancelar'">
                <Ban class="size-4" aria-hidden="true" />Cancelar
            </Button>
            <Button
                v-if="e === 'borrador' && puede('gastos.gasto.solicitar')"
                :disabled="ocupado !== null"
                @click="simple('solicitar', () => gastosApi.solicitar(actual.uuid), 'Gasto enviado a autorización.')"
            >
                <Send class="size-4" aria-hidden="true" />Enviar a autorización
            </Button>
            <template v-if="e === 'solicitado'">
                <Button v-if="puede('gastos.gasto.rechazar')" variant="outline" @click="dialogo = 'rechazar'"><X class="size-4" aria-hidden="true" />Rechazar</Button>
                <Button v-if="puede('gastos.gasto.autorizar')" @click="dialogo = 'autorizar'"><Check class="size-4" aria-hidden="true" />Autorizar</Button>
            </template>
            <Button v-if="e === 'autorizado' && puede('gastos.gasto.pagar')" @click="pagando = true"><HandCoins class="size-4" aria-hidden="true" />Pagar</Button>
            <template v-if="e === 'pagado' || e === 'comprobado'">
                <Button v-if="puede('gastos.gasto.reversar')" variant="outline" @click="dialogo = 'reversar'"><Undo2 class="size-4" aria-hidden="true" />Reversar</Button>
                <Button
                    v-if="e === 'pagado' && puede('gastos.gasto.comprobar')"
                    :disabled="ocupado !== null"
                    @click="simple('comprobar', () => gastosApi.comprobar(actual.uuid), 'Gasto comprobado.')"
                >
                    <CheckCheck class="size-4" aria-hidden="true" />Marcar comprobado
                </Button>
            </template>
        </div>
    </div>

    <DialogoConfirmar
        :abierto="dialogo !== null"
        :titulo="dialogo ? TEXTOS[dialogo].titulo : ''"
        :texto-confirmar="dialogo ? TEXTOS[dialogo].boton : ''"
        :destructivo="dialogo ? TEXTOS[dialogo].destructivo : false"
        :pedir-motivo="dialogo ? TEXTOS[dialogo].motivo : false"
        :procesando="procesandoDialogo || reverso.procesando.value"
        :mostrar-espera="reverso.mostrarEspera.value"
        :error="errorDialogo"
        @update:abierto="(v: boolean) => !v && (dialogo = null)"
        @confirmar="(m: string) => confirmar(dialogo === 'autorizar' ? comentario : m)"
    >
        <p class="flex items-baseline justify-between text-sm">
            <span class="text-muted-foreground">{{ actual.concepto }}</span>
            <Monto :valor="actual.total" :moneda="actual.moneda" class="font-semibold" />
        </p>
        <div v-if="dialogo === 'autorizar'" class="space-y-1.5">
            <label for="g-comentario" class="text-sm font-medium">Comentario</label>
            <textarea id="g-comentario" v-model="comentario" rows="2" maxlength="500" class="w-full rounded-md border border-input bg-card px-3 py-2 text-sm" />
        </div>
    </DialogoConfirmar>

    <DialogoConfirmar
        v-model:abierto="pagando"
        titulo="Pagar gasto"
        texto-confirmar="Pagar"
        :procesando="accionPago.procesando.value"
        :mostrar-espera="accionPago.mostrarEspera.value"
        :error="accionPago.error.value"
        @confirmar="confirmarPago"
    >
        <p class="flex items-baseline justify-between text-sm">
            <span class="text-muted-foreground">{{ ETIQUETA_MEDIO[actual.medio_pago] }}</span>
            <Monto :valor="actual.monto_empresa" :moneda="actual.moneda" tamano="lg" />
        </p>
        <div v-if="actual.medio_pago !== 'efectivo_caja'" class="grid gap-3 sm:grid-cols-2">
            <div class="space-y-1.5 sm:col-span-2">
                <label for="p-cuenta" class="text-sm font-medium">Cuenta bancaria</label>
                <select id="p-cuenta" v-model="pago.cuenta_bancaria" class="h-control w-full rounded-md border border-input bg-card px-2 text-sm">
                    <option value="">{{ cuentas.cargando.value ? 'Cargando…' : 'Elegir…' }}</option>
                    <option v-for="c in cuentas.datos.value ?? []" :key="c.uuid" :value="c.uuid">{{ c.alias }}</option>
                </select>
            </div>
            <div class="space-y-1.5">
                <label for="p-ref" class="text-sm font-medium">Referencia</label>
                <input id="p-ref" v-model.trim="pago.referencia" maxlength="100" class="clave h-control w-full rounded-md border border-input bg-card px-3 text-sm" />
            </div>
            <div class="space-y-1.5">
                <label for="p-fecha" class="text-sm font-medium">Fecha de pago</label>
                <input id="p-fecha" v-model="pago.fecha_pago" type="date" :max="hoyIso()" class="h-control w-full rounded-md border border-input bg-card px-3 text-sm" />
            </div>
        </div>
    </DialogoConfirmar>
</template>
