<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed, ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import { Calculator, DoorClosed, DoorOpen, HandCoins, PauseCircle, PlayCircle, Send, Store, TriangleAlert } from '@lucide/vue';
import ConteoDenominaciones from '@/components/caja/ConteoDenominaciones.vue';
import SelectorCoordinadora from '@/components/caja/SelectorCoordinadora.vue';
import DialogoConfirmar from '@/components/nucleo/DialogoConfirmar.vue';
import EncabezadoPagina from '@/components/nucleo/EncabezadoPagina.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import Monto from '@/components/nucleo/Monto.vue';
import PermisoGate from '@/components/nucleo/PermisoGate.vue';
import TablaDatos from '@/components/nucleo/tabla/TablaDatos.vue';
import type { Columna } from '@/components/nucleo/tabla/tipos';
import { Button } from '@/components/ui/button';
import { useAccionUnica } from '@/composables/useAccionUnica';
import { useConsulta } from '@/composables/useConsulta';
import { consultaDeTabla, useTablaCursor } from '@/composables/useTablaCursor';
import { cajaApi } from '@/lib/api/servicios';
import type { Caja, Denominacion, MovimientoCaja, Sesion } from '@/lib/api/tipos';
import { conteoParaApi, esContinuidad } from '@/lib/caja';
import { humanizar } from '@/lib/estados';

defineOptions({ layout: { breadcrumbs: [{ title: 'Caja y valores', href: '/caja' }, { title: 'Mi caja', href: '/caja' }] } });

/**
 * Mi caja: ciclo apertura → (arqueos) → corte → cierre → entrega a coordinadora.
 * Todos los totales vienen del backend; el conteo local es solo una vista previa "estimada".
 */
const caja = ref<Caja | null>(null);
const sesion = ref<Sesion | null>(null);
const denominaciones = ref<Denominacion[]>([]);

const { cargando, error, recargar } = useConsulta(async (senal) => {
    const r = await cajaApi.miCaja(senal);
    caja.value = r.data;
    sesion.value = null;

    if (r.data) {
        const [den, ses] = await Promise.all([
            cajaApi.denominaciones(r.data.moneda, r.data.uuid, senal),
            r.data.sesion_vigente_uuid ? cajaApi.sesion(r.data.sesion_vigente_uuid, senal) : Promise.resolve(null),
        ]);
        denominaciones.value = den.data;
        sesion.value = ses?.data ?? null;
    }

    return true;
});

const estado = computed(() => sesion.value?.estado ?? 'cerrada');
const operando = computed(() => sesion.value !== null && ['abierta', 'en_corte', 'pendiente_entrega'].includes(estado.value));
const moneda = computed(() => caja.value?.moneda ?? 'MXN');

// ── Movimientos de la sesión ─────────────────────────────────────────────
const tabla = useTablaCursor<MovimientoCaja>(
    ({ cursor, filtros, limite, senal }) =>
        sesion.value ? cajaApi.movimientos(sesion.value.uuid, consultaDeTabla({ cursor, filtros, limite }), senal) : Promise.resolve({ data: [] }),
    { limite: 50, inmediata: false },
);
watch(
    () => sesion.value?.uuid,
    (v) => v && void tabla.recargar(),
);

const columnasMovimientos: Columna<MovimientoCaja>[] = [
    { clave: 'registrado_en', etiqueta: 'Hora', tipo: 'fecha_hora' },
    { clave: 'tipo', etiqueta: 'Tipo', valor: (m) => humanizar(m.tipo) },
    { clave: 'medio', etiqueta: 'Medio', valor: (m) => humanizar(m.medio) },
    { clave: 'concepto', etiqueta: 'Concepto' },
    { clave: 'monto', etiqueta: 'Monto', tipo: 'monto' },
];

// ── Acciones (cada una con su Idempotency-Key) ───────────────────────────
type Dialogo = 'abrir' | 'arqueo' | 'cerrar' | 'entregar' | 'corte' | null;
const dialogo = ref<Dialogo>(null);
const cantidades = ref<Record<string, number>>({});
const observaciones = ref('');
const coordinadora = ref('');

function abrirDialogo(d: Dialogo): void {
    cantidades.value = {};
    observaciones.value = '';
    dialogo.value = d;
}

const conteo = computed(() => conteoParaApi(denominaciones.value, cantidades.value));

const accionAbrir = useAccionUnica((clave) =>
    cajaApi.abrir(caja.value!.uuid, { conteo: conteo.value, observaciones: observaciones.value || undefined }, clave),
);
const accionArqueo = useAccionUnica((clave) =>
    cajaApi.arqueo(sesion.value!.uuid, { conteo: conteo.value, observaciones: observaciones.value || undefined }, clave),
);
const accionCerrar = useAccionUnica((clave) =>
    cajaApi.cerrar(
        sesion.value!.uuid,
        { conteo: conteo.value, coordinadora_uuid: coordinadora.value || undefined, observaciones: observaciones.value || undefined },
        clave,
    ),
);
const accionEntregar = useAccionUnica((clave) =>
    cajaApi.entregar(sesion.value!.uuid, { coordinadora_uuid: coordinadora.value, conteo: conteo.value }, clave),
);
const accionCorte = useAccionUnica(() =>
    estado.value === 'en_corte' ? cajaApi.reanudar(sesion.value!.uuid) : cajaApi.iniciarCorte(sesion.value!.uuid),
);

const accionActual = computed(() => {
    switch (dialogo.value) {
        case 'abrir':
            return accionAbrir;
        case 'arqueo':
            return accionArqueo;
        case 'cerrar':
            return accionCerrar;
        case 'entregar':
            return accionEntregar;
        case 'corte':
            return accionCorte;
    }

    return null;
});

const MENSAJES: Record<Exclude<Dialogo, null>, string> = {
    abrir: 'Caja abierta',
    arqueo: 'Arqueo registrado',
    cerrar: 'Caja cerrada',
    entregar: 'Entrega registrada; queda pendiente de recepción',
    corte: 'Estado de corte actualizado',
};

async function confirmar(): Promise<void> {
    const accion = accionActual.value;
    const d = dialogo.value;

    if (!accion || !d) {
        return;
    }

    const r = await accion.ejecutar();

    if (r !== undefined) {
        toast.success(MENSAJES[d]);
        accion.reiniciar();
        dialogo.value = null;
        await recargar();
    }
}

const titulos: Record<Exclude<Dialogo, null>, string> = {
    abrir: 'Abrir caja',
    arqueo: 'Registrar arqueo',
    cerrar: 'Cerrar caja',
    entregar: 'Entregar efectivo a coordinadora',
    corte: 'Corte de caja',
};
</script>

<template>
    <Head title="Mi caja" />

    <div class="flex flex-col gap-6 p-4 md:p-6">
        <EncabezadoPagina
            titulo="Mi caja"
            :descripcion="caja ? `${caja.nombre} · ${caja.codigo}` : 'Tu caja asignada y su sesión vigente'"
        >
            <template #acciones>
                <template v-if="caja">
                    <PermisoGate v-if="!operando" permiso="caja.sesion.abrir">
                        <Button @click="abrirDialogo('abrir')"><DoorOpen class="size-4" aria-hidden="true" />Abrir caja</Button>
                    </PermisoGate>
                    <template v-else>
                        <PermisoGate v-if="estado === 'abierta'" permiso="caja.arqueo.registrar">
                            <Button variant="outline" @click="abrirDialogo('arqueo')">
                                <Calculator class="size-4" aria-hidden="true" />Arqueo
                            </Button>
                        </PermisoGate>
                        <PermisoGate v-if="estado === 'abierta' || estado === 'en_corte'" permiso="caja.sesion.iniciar_corte">
                            <Button variant="outline" @click="abrirDialogo('corte')">
                                <component :is="estado === 'en_corte' ? PlayCircle : PauseCircle" class="size-4" aria-hidden="true" />
                                {{ estado === 'en_corte' ? 'Reanudar' : 'Iniciar corte' }}
                            </Button>
                        </PermisoGate>
                        <PermisoGate v-if="estado === 'pendiente_entrega'" permiso="caja.entrega.registrar">
                            <Button @click="abrirDialogo('entregar')"><Send class="size-4" aria-hidden="true" />Entregar efectivo</Button>
                        </PermisoGate>
                        <PermisoGate v-if="estado === 'abierta' || estado === 'en_corte'" permiso="caja.sesion.cerrar">
                            <Button @click="abrirDialogo('cerrar')"><DoorClosed class="size-4" aria-hidden="true" />Cerrar caja</Button>
                        </PermisoGate>
                    </template>
                </template>
            </template>
        </EncabezadoPagina>

        <EstadoError v-if="error" :error="error" @reintentar="recargar" />

        <div v-else-if="cargando && !caja" class="grid gap-4 md:grid-cols-4">
            <div v-for="n in 4" :key="n" class="h-24 animate-pulso rounded-lg bg-muted" />
        </div>

        <EstadoVacio
            v-else-if="!caja"
            titulo="No tienes una caja asignada"
            descripcion="Solo quien maneja efectivo tiene caja. Si deberías tener una, pide a tu gerente que te asigne como encargado."
            :icono="Store"
        />

        <template v-else>
            <div
                v-if="sesion && esContinuidad(sesion)"
                class="flex animate-entrar items-start gap-3 rounded-md border border-pendiente/40 bg-pendiente-tenue px-4 py-3"
                role="status"
            >
                <TriangleAlert class="mt-0.5 size-5 shrink-0 text-pendiente" aria-hidden="true" />
                <div>
                    <p class="font-semibold">Sesión de continuidad</p>
                    <p class="text-muted-foreground">
                        Se registraron cobros con la caja cerrada o pendiente de entrega. Nunca se rechaza un cobro: este
                        efectivo se entrega completo a tu coordinadora con el flujo normal.
                    </p>
                </div>
            </div>

            <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4" aria-label="Resumen de la sesión">
                <article class="rounded-lg border bg-card p-4">
                    <h2 class="text-meta text-muted-foreground">Estado</h2>
                    <div class="mt-2 flex items-center gap-2">
                        <InsigniaEstado :estado="sesion?.estado ?? 'cerrada'" />
                        <span v-if="sesion" class="clave text-xs text-muted-foreground">{{ sesion.folio }}</span>
                    </div>
                    <p class="mt-2 text-xs text-muted-foreground">
                        <template v-if="sesion?.abierta_en">Abierta <Fecha :valor="sesion.abierta_en" modo="relativo" /></template>
                        <template v-else>Ciclo {{ caja.ultimo_numero_ciclo ?? '—' }} · {{ humanizar(caja.ultimo_evento_ciclo ?? 'sin_operaciones') }}</template>
                    </p>
                </article>
                <article class="rounded-lg border bg-card p-4">
                    <h2 class="text-meta text-muted-foreground">Efectivo esperado</h2>
                    <p class="mt-1"><Monto :valor="sesion?.saldos?.efectivo_esperado ?? '0'" :moneda="moneda" tamano="xl" /></p>
                    <p class="mt-1 text-xs text-muted-foreground">Calculado por el servidor</p>
                </article>
                <article class="rounded-lg border bg-card p-4">
                    <h2 class="text-meta text-muted-foreground">Fondo de apertura</h2>
                    <p class="mt-1"><Monto :valor="sesion?.fondo_contado ?? caja.fondo_fijo ?? '0'" :moneda="moneda" tamano="lg" /></p>
                    <p class="mt-1 text-xs text-muted-foreground">
                        Límite de efectivo:
                        <Monto v-if="caja.limite_efectivo" :valor="caja.limite_efectivo" :moneda="moneda" />
                        <span v-else>sin límite</span>
                    </p>
                </article>
                <article class="rounded-lg border bg-card p-4">
                    <h2 class="text-meta text-muted-foreground">Por medio de pago</h2>
                    <ul v-if="sesion?.saldos && Object.keys(sesion.saldos.por_medio).length" class="mt-2 space-y-1">
                        <li v-for="(v, medio) in sesion.saldos.por_medio" :key="medio" class="flex justify-between gap-2">
                            <span class="text-muted-foreground">{{ humanizar(String(medio)) }}</span>
                            <Monto :valor="v.neto" :moneda="moneda" />
                        </li>
                    </ul>
                    <p v-else class="mt-2 text-muted-foreground">Sin movimientos</p>
                </article>
            </section>

            <section v-if="sesion?.estado === 'pendiente_entrega'" class="flex items-center gap-3 rounded-md border bg-info-tenue px-4 py-3">
                <HandCoins class="size-5 text-info" aria-hidden="true" />
                <p class="flex-1">
                    Tu caja quedó con efectivo por entregar. Ninguna caja queda con efectivo al cerrar: entrégalo a tu coordinadora.
                </p>
            </section>

            <section v-if="sesion" class="space-y-3">
                <h2 class="text-subtitulo">Movimientos de la sesión</h2>
                <TablaDatos
                    id-tabla="caja-movimientos"
                    :columnas="columnasMovimientos"
                    :filas="tabla.filas.value"
                    :cargando="tabla.cargando.value"
                    :error="tabla.error.value"
                    :filtro-contrato="null"
                    :pagina="tabla.pagina.value"
                    :hay-siguiente="tabla.haySiguiente.value"
                    :hay-anterior="tabla.hayAnterior.value"
                    :seleccionable="false"
                    titulo-vacio="Aún no hay movimientos en esta sesión"
                    @siguiente="tabla.siguiente"
                    @anterior="tabla.anterior"
                    @reintentar="tabla.recargar"
                >
                    <template #celda-monto="{ fila }">
                        <Monto
                            :valor="fila.monto"
                            :moneda="fila.moneda"
                            :sentido="fila.naturaleza === 'entrada' ? 'abono' : 'cargo'"
                            :revertido="fila.revierte_uuid !== null"
                        />
                    </template>
                </TablaDatos>
            </section>
        </template>
    </div>

    <DialogoConfirmar
        :abierto="dialogo !== null"
        :titulo="dialogo ? titulos[dialogo] : ''"
        :descripcion="
            dialogo === 'corte'
                ? estado === 'en_corte'
                    ? 'La caja vuelve a recibir operaciones.'
                    : 'La caja deja de recibir operaciones normales mientras haces el conteo.'
                : 'Captura el conteo físico por denominación.'
        "
        :texto-confirmar="dialogo ? titulos[dialogo] : 'Confirmar'"
        :procesando="accionActual?.procesando.value"
        :mostrar-espera="accionActual?.mostrarEspera.value"
        :error="accionActual?.error.value ?? null"
        @update:abierto="(v) => !v && (dialogo = null)"
        @confirmar="confirmar"
    >
        <div v-if="dialogo && dialogo !== 'corte'" class="max-h-[50vh] space-y-4 overflow-y-auto pr-1">
            <ConteoDenominaciones v-model="cantidades" :denominaciones="denominaciones" :moneda="moneda" />
            <SelectorCoordinadora v-if="dialogo === 'entregar' || dialogo === 'cerrar'" v-model="coordinadora" />
            <p v-if="dialogo === 'cerrar'" class="text-xs text-muted-foreground">
                Si queda efectivo, indica la coordinadora: el servidor registra la entrega en el mismo cierre.
            </p>
            <div v-if="dialogo !== 'entregar'" class="space-y-1.5">
                <label for="obs" class="text-sm font-medium">Observaciones (opcional)</label>
                <input id="obs" v-model="observaciones" maxlength="1000" class="h-control w-full rounded-md border border-input bg-card px-3" />
            </div>
        </div>
    </DialogoConfirmar>
</template>
