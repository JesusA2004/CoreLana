<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { FileUp, Loader2, Paperclip, Send, X } from '@lucide/vue';
import CampoMonto from '@/components/nucleo/CampoMonto.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import Monto from '@/components/nucleo/Monto.vue';
import { Button } from '@/components/ui/button';
import { useConsulta } from '@/composables/useConsulta';
import { usePuede } from '@/composables/usePuede';
import { ErrorApi } from '@/lib/api';
import { gastosApi } from '@/lib/api/gastos';
import type { AlcanceGasto, CuerpoGasto, Gasto, MedioPagoGasto, TipoComprobante } from '@/lib/api/gastos';
import { organizacionApi } from '@/lib/api/reportes';
import { esMontoValido } from '@/lib/decimalVista';
import { hoyIso } from '@/lib/formato';
import EditorProrrateo from './EditorProrrateo.vue';
import { aCuerpo, evaluar, montoEmpresaEstimado } from './prorrateo';
import type { ModoProrrateo, RenglonProrrateo } from './prorrateo';

/** Alta de gasto: datos, atribución (directa o prorrateada) y comprobante. */
const props = defineProps<{ medioInicial?: MedioPagoGasto }>();
const emit = defineEmits<{ creado: [gasto: Gasto] }>();

const pagina = usePage();
const usuario = computed(() => {
    const u = pagina.props.auth?.usuario;

    return u ? { uuid: String(u.uuid), nombre: String(u.name) } : null;
});
const puedeSolicitar = usePuede('gastos.gasto.solicitar');
const puedeSubir = usePuede('gastos.comprobante.subir');

const catalogos = useConsulta(async (s) => {
    const [categorias, sucursales, rutas] = await Promise.all([
        gastosApi.categorias(s).then((r) => r.data),
        organizacionApi.sucursales(s).then((r) => r.data),
        gastosApi.rutas(s).then((r) => r.data).catch(() => []),
    ]);

    return { categorias, sucursales, rutas };
});

const datos = ref({
    sucursal: '',
    categoria: '',
    concepto: '',
    fecha_gasto: hoyIso(),
    subtotal: '',
    iva: '',
    monto_empleado: '',
    medio_pago: (props.medioInicial ?? 'efectivo_caja') as MedioPagoGasto,
    justificacion: '',
    alcance: 'sucursal' as AlcanceGasto,
    atribuido_ruta: '',
});
const repartir = ref(false);
const modo = ref<ModoProrrateo>('porcentaje');
const renglones = ref<RenglonProrrateo[]>([]);
const archivo = ref<File | null>(null);
const tipoComprobante = ref<TipoComprobante>('ticket');
const errores = ref<Record<string, string>>({});
const enviando = ref<'borrador' | 'solicitar' | null>(null);
const errorEnvio = ref<unknown>(null);

const categoria = computed(() => catalogos.datos.value?.categorias.find((c) => c.uuid === datos.value.categoria) ?? null);
const rutasSucursal = computed(() =>
    (catalogos.datos.value?.rutas ?? []).filter((r) => !datos.value.sucursal || !r.sucursal_uuid || r.sucursal_uuid === datos.value.sucursal),
);
const montoEmpresa = computed(() => montoEmpresaEstimado(datos.value.subtotal, datos.value.iva, datos.value.monto_empleado));

watch(categoria, (c) => {
    if (c?.alcance_por_omision && !repartir.value) {
        datos.value.alcance = c.alcance_por_omision;
    }
});

watch(
    () => catalogos.datos.value?.sucursales,
    (s) => {
        if (s?.length === 1 && !datos.value.sucursal) {
            datos.value.sucursal = s[0]!.uuid;
        }
    },
);

const MEDIOS: { valor: MedioPagoGasto; etiqueta: string }[] = [
    { valor: 'efectivo_caja', etiqueta: 'Efectivo de mi caja' },
    { valor: 'transferencia', etiqueta: 'Transferencia' },
    { valor: 'cheque', etiqueta: 'Cheque' },
    { valor: 'tarjeta_empresa', etiqueta: 'Tarjeta de la empresa' },
];
const ALCANCES: { valor: AlcanceGasto; etiqueta: string }[] = [
    { valor: 'individual', etiqueta: 'A mí' },
    { valor: 'ruta', etiqueta: 'A una ruta' },
    { valor: 'sucursal', etiqueta: 'A la sucursal' },
    { valor: 'zona', etiqueta: 'A la zona' },
    { valor: 'region', etiqueta: 'A la región' },
    { valor: 'empresa', etiqueta: 'A toda la empresa' },
];
const TIPOS_COMPROBANTE: { valor: TipoComprobante; etiqueta: string }[] = [
    { valor: 'ticket', etiqueta: 'Ticket' },
    { valor: 'foto', etiqueta: 'Foto' },
    { valor: 'cfdi_xml', etiqueta: 'Factura XML' },
    { valor: 'cfdi_pdf', etiqueta: 'Factura PDF' },
    { valor: 'otro', etiqueta: 'Otro' },
];

function validar(): boolean {
    const e: Record<string, string> = {};
    const d = datos.value;

    if (!d.sucursal) e.sucursal = 'Falta la sucursal.';
    if (!d.categoria) e.categoria = 'Falta la categoría.';
    if (d.concepto.trim().length < 3) e.concepto = 'Escribe el concepto del gasto.';
    if (!d.fecha_gasto) e.fecha_gasto = 'Falta la fecha del gasto.';
    else if (d.fecha_gasto > hoyIso()) e.fecha_gasto = 'La fecha no puede ser futura.';
    if (!esMontoValido(d.subtotal)) e.subtotal = 'El monto debe ser mayor a cero.';
    if (montoEmpresa.value === null && esMontoValido(d.subtotal)) e.monto_empleado = 'Lo que paga el empleado no puede ser mayor al total.';
    if (!repartir.value && d.alcance === 'ruta' && !d.atribuido_ruta) e.atribuido_ruta = 'Elige la ruta.';
    if (repartir.value) {
        if (renglones.value.length < 2) e.prorrateo = 'Agrega al menos dos destinos para repartir.';
        else if (!evaluar(modo.value, renglones.value, montoEmpresa.value ?? '0').cuadra) e.prorrateo = 'El reparto debe cuadrar exacto antes de guardar.';
    }
    if (categoria.value?.requiere_comprobante && !archivo.value) e.archivo = 'Esta categoría pide comprobante: adjúntalo.';

    errores.value = e;

    return Object.keys(e).length === 0;
}

function cuerpo(): CuerpoGasto {
    const d = datos.value;
    const base: CuerpoGasto = {
        sucursal: d.sucursal,
        categoria: d.categoria,
        concepto: d.concepto.trim(),
        subtotal: d.subtotal,
        iva: d.iva || undefined,
        monto_empleado: d.monto_empleado || undefined,
        fecha_gasto: d.fecha_gasto,
        medio_pago: d.medio_pago,
        justificacion: d.justificacion.trim() || undefined,
    };

    if (repartir.value) {
        return { ...base, prorrateo: aCuerpo(modo.value, renglones.value) };
    }

    return {
        ...base,
        alcance_atribucion: d.alcance,
        atribuido_usuario: d.alcance === 'individual' ? usuario.value?.uuid : undefined,
        atribuido_ruta: d.alcance === 'ruta' ? d.atribuido_ruta : undefined,
    };
}

async function guardar(accion: 'borrador' | 'solicitar'): Promise<void> {
    if (enviando.value || !validar()) {
        return;
    }

    enviando.value = accion;
    errorEnvio.value = null;

    try {
        let gasto = (await gastosApi.crear(cuerpo())).data;

        if (archivo.value && puedeSubir.value) {
            await gastosApi.subirComprobante(gasto.uuid, tipoComprobante.value, archivo.value);
        }

        if (accion === 'solicitar') {
            gasto = (await gastosApi.solicitar(gasto.uuid)).data;
        }

        emit('creado', gasto);
    } catch (e) {
        if (e instanceof ErrorApi) {
            errores.value = { ...errores.value, ...e.campos };
        }

        errorEnvio.value = e;
    } finally {
        enviando.value = null;
    }
}

function elegirArchivo(ev: Event): void {
    const f = (ev.target as HTMLInputElement).files?.[0] ?? null;

    if (f && f.size > 10 * 1024 * 1024) {
        errores.value = { ...errores.value, archivo: 'El archivo pesa más de 10 MB. Sube uno más ligero.' };
        archivo.value = null;

        return;
    }

    archivo.value = f;

    if (f) {
        tipoComprobante.value = f.name.toLowerCase().endsWith('.xml') ? 'cfdi_xml' : f.type === 'application/pdf' ? 'cfdi_pdf' : f.type.startsWith('image/') ? 'foto' : 'otro';
        const { archivo: _quitado, ...resto } = errores.value;
        errores.value = resto;
    }
}

const arrastrando = ref(false);

function soltar(ev: DragEvent): void {
    arrastrando.value = false;
    const f = ev.dataTransfer?.files?.[0];

    if (f) {
        elegirArchivo({ target: { files: [f] } } as unknown as Event);
    }
}

const CONTROL = 'h-control w-full rounded-md border border-input bg-card px-3 text-sm focus-visible:ring-2 focus-visible:ring-ring/40 focus-visible:outline-none aria-invalid:border-negativo';
</script>

<template>
    <EstadoError v-if="catalogos.error.value" :error="catalogos.error.value" compacto @reintentar="catalogos.recargar" />
    <div v-else-if="!catalogos.datos.value" class="space-y-3">
        <div v-for="n in 6" :key="n" class="h-12 animate-pulso rounded-md bg-muted" />
    </div>

    <form v-else class="space-y-6" novalidate @submit.prevent="guardar('solicitar')">
        <section class="grid gap-4 sm:grid-cols-2">
            <div class="space-y-1.5 sm:col-span-2">
                <label for="g-concepto" class="text-sm font-medium">Concepto</label>
                <input id="g-concepto" v-model="datos.concepto" v-focus maxlength="300" :class="CONTROL" :aria-invalid="Boolean(errores.concepto)" />
                <p v-if="errores.concepto" class="text-xs text-negativo">{{ errores.concepto }}</p>
            </div>
            <div class="space-y-1.5">
                <label for="g-categoria" class="text-sm font-medium">Categoría</label>
                <select id="g-categoria" v-model="datos.categoria" :class="CONTROL" :aria-invalid="Boolean(errores.categoria)">
                    <option value="">Elegir…</option>
                    <option v-for="c in catalogos.datos.value.categorias" :key="c.uuid" :value="c.uuid">{{ c.nombre }}</option>
                </select>
                <p v-if="errores.categoria" class="text-xs text-negativo">{{ errores.categoria }}</p>
            </div>
            <div class="space-y-1.5">
                <label for="g-sucursal" class="text-sm font-medium">Sucursal</label>
                <select id="g-sucursal" v-model="datos.sucursal" :class="CONTROL" :aria-invalid="Boolean(errores.sucursal)">
                    <option value="">Elegir…</option>
                    <option v-for="s in catalogos.datos.value.sucursales" :key="s.uuid" :value="s.uuid">{{ s.nombre }}</option>
                </select>
                <p v-if="errores.sucursal" class="text-xs text-negativo">{{ errores.sucursal }}</p>
            </div>
            <div class="space-y-1.5">
                <label for="g-fecha" class="text-sm font-medium">Fecha del gasto</label>
                <input id="g-fecha" v-model="datos.fecha_gasto" type="date" :max="hoyIso()" :class="CONTROL" :aria-invalid="Boolean(errores.fecha_gasto)" />
                <p v-if="errores.fecha_gasto" class="text-xs text-negativo">{{ errores.fecha_gasto }}</p>
            </div>
            <div class="space-y-1.5">
                <label for="g-medio" class="text-sm font-medium">Se paga con</label>
                <select id="g-medio" v-model="datos.medio_pago" :class="CONTROL">
                    <option v-for="m in MEDIOS" :key="m.valor" :value="m.valor">{{ m.etiqueta }}</option>
                </select>
            </div>
        </section>

        <section class="grid gap-4 rounded-lg border bg-muted/20 p-4 sm:grid-cols-3">
            <div class="space-y-1.5">
                <label for="g-subtotal" class="text-sm font-medium">Subtotal</label>
                <CampoMonto id="g-subtotal" v-model="datos.subtotal" :invalido="Boolean(errores.subtotal)" />
                <p v-if="errores.subtotal" class="text-xs text-negativo">{{ errores.subtotal }}</p>
            </div>
            <div class="space-y-1.5">
                <label for="g-iva" class="text-sm font-medium">IVA</label>
                <CampoMonto id="g-iva" v-model="datos.iva" />
            </div>
            <div class="space-y-1.5">
                <label for="g-empleado" class="text-sm font-medium">Paga el empleado</label>
                <CampoMonto id="g-empleado" v-model="datos.monto_empleado" :invalido="Boolean(errores.monto_empleado)" />
                <p v-if="errores.monto_empleado" class="text-xs text-negativo">{{ errores.monto_empleado }}</p>
            </div>
            <p v-if="montoEmpresa && esMontoValido(datos.subtotal)" class="flex items-baseline justify-between text-sm sm:col-span-3">
                <span class="text-muted-foreground">A cargo de la empresa (estimado)</span>
                <Monto :valor="montoEmpresa" tamano="lg" />
            </p>
        </section>

        <section class="space-y-3">
            <div class="flex items-center justify-between gap-2">
                <h3 class="text-sm font-medium">¿A quién se le carga?</h3>
                <label class="flex cursor-pointer items-center gap-2 text-sm">
                    <input v-model="repartir" type="checkbox" class="size-4 accent-(--primary)" />
                    Repartir entre varios
                </label>
            </div>

            <Transition name="desvanecer" mode="out-in">
                <EditorProrrateo
                    v-if="repartir"
                    key="reparto"
                    v-model="renglones"
                    v-model:modo="modo"
                    :monto-empresa="montoEmpresa"
                    :sucursales="catalogos.datos.value.sucursales"
                    :rutas="rutasSucursal"
                    :usuario="usuario"
                />
                <div v-else key="directo" class="space-y-3">
                    <div class="flex flex-wrap gap-1.5" role="radiogroup" aria-label="Atribución">
                        <button
                            v-for="a in ALCANCES"
                            :key="a.valor"
                            type="button"
                            role="radio"
                            :aria-checked="datos.alcance === a.valor"
                            :class="[
                                'h-8 rounded-full border px-3 text-sm transition-[background-color,color,transform] duration-(--dur-rapida) active:scale-[0.97]',
                                datos.alcance === a.valor ? 'border-primary bg-primary text-primary-foreground' : 'bg-card hover:bg-muted',
                            ]"
                            @click="datos.alcance = a.valor"
                        >
                            {{ a.etiqueta }}
                        </button>
                    </div>
                    <div v-if="datos.alcance === 'ruta'" class="animate-entrar space-y-1.5">
                        <label for="g-ruta" class="text-sm font-medium">Ruta</label>
                        <select id="g-ruta" v-model="datos.atribuido_ruta" :class="CONTROL" :aria-invalid="Boolean(errores.atribuido_ruta)">
                            <option value="">Elegir…</option>
                            <option v-for="r in rutasSucursal" :key="r.uuid" :value="r.uuid">{{ r.clave }} · {{ r.nombre }}</option>
                        </select>
                        <p v-if="errores.atribuido_ruta" class="text-xs text-negativo">{{ errores.atribuido_ruta }}</p>
                    </div>
                </div>
            </Transition>
            <p v-if="errores.prorrateo" class="text-sm text-negativo" role="alert">{{ errores.prorrateo }}</p>
        </section>

        <section v-if="puedeSubir" class="space-y-2">
            <h3 class="text-sm font-medium">Comprobante</h3>
            <label
                :class="[
                    'flex cursor-pointer flex-col items-center justify-center gap-2 rounded-lg border-2 border-dashed p-5 text-center text-sm transition-[border-color,background-color] duration-(--dur-rapida)',
                    arrastrando ? 'border-primary bg-accent' : errores.archivo ? 'border-negativo/60' : 'hover:border-primary/50 hover:bg-muted/40',
                ]"
                @dragover.prevent="arrastrando = true"
                @dragleave="arrastrando = false"
                @drop.prevent="soltar"
            >
                <input type="file" class="sr-only" accept="image/*,.pdf,.xml" @change="elegirArchivo" />
                <template v-if="archivo">
                    <Paperclip class="size-5 text-primary" aria-hidden="true" />
                    <span class="font-medium">{{ archivo.name }}</span>
                </template>
                <template v-else>
                    <FileUp class="size-5 text-muted-foreground" aria-hidden="true" />
                    <span>Arrastra el archivo o haz clic para elegirlo</span>
                </template>
            </label>
            <div v-if="archivo" class="flex items-center gap-2">
                <select v-model="tipoComprobante" class="h-8 rounded-md border border-input bg-card px-2 text-sm" aria-label="Tipo de comprobante">
                    <option v-for="t in TIPOS_COMPROBANTE" :key="t.valor" :value="t.valor">{{ t.etiqueta }}</option>
                </select>
                <Button type="button" variant="ghost" size="sm" @click="archivo = null"><X class="size-4" aria-hidden="true" />Quitar</Button>
            </div>
            <p v-if="errores.archivo" class="text-xs text-negativo">{{ errores.archivo }}</p>
        </section>

        <div class="space-y-1.5">
            <label for="g-justificacion" class="text-sm font-medium">Justificación</label>
            <textarea id="g-justificacion" v-model="datos.justificacion" rows="2" maxlength="1000" class="w-full rounded-md border border-input bg-card px-3 py-2 text-sm" />
        </div>

        <EstadoError v-if="errorEnvio" :error="errorEnvio" compacto />

        <div class="flex flex-wrap justify-end gap-2 border-t pt-4">
            <Button type="button" variant="outline" :disabled="enviando !== null" @click="guardar('borrador')">
                <Loader2 v-if="enviando === 'borrador'" class="size-4 animate-spin" aria-hidden="true" />
                Guardar borrador
            </Button>
            <Button v-if="puedeSolicitar" type="submit" :disabled="enviando !== null" class="min-w-44">
                <Loader2 v-if="enviando === 'solicitar'" class="size-4 animate-spin" aria-hidden="true" />
                <Send v-else class="size-4" aria-hidden="true" />
                Enviar a autorización
            </Button>
        </div>
    </form>
</template>
