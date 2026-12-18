<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { motion, MotionConfig } from 'motion-v';
import { computed, ref, watch } from 'vue';
import {
    Ban,
    Building2,
    ChevronLeft,
    Download,
    FileText,
    Landmark,
    MapPin,
    Pencil,
    Phone,
    ShieldAlert,
    UserRound,
    XCircle,
} from '@lucide/vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import Monto from '@/components/nucleo/Monto.vue';
import PermisoGate from '@/components/nucleo/PermisoGate.vue';
import FormularioPersona from '@/components/personas/FormularioPersona.vue';
import PanelBloqueos from '@/components/personas/PanelBloqueos.vue';
import { Button } from '@/components/ui/button';
import { useConsulta } from '@/composables/useConsulta';
import { usePermisos } from '@/composables/usePuede';
import { bloqueoVigente, clientesApi, personasApi } from '@/lib/api/personas';
import type { Persona } from '@/lib/api/personas';
import { creditosApi } from '@/lib/api/servicios';
import type { Credito } from '@/lib/api/tipos';
import { humanizar, rolPorDiasAtraso } from '@/lib/estados';
import { formatearEntero, iniciales } from '@/lib/formato';

/**
 * Ficha integral de la persona (vista 360): datos, roles, bloqueos, documentos, créditos del
 * cliente y rechazos de originación. Cada sección se carga solo con su permiso.
 */
const props = defineProps<{ persona: string }>();

defineOptions({
    layout: {
        breadcrumbs: [
            { title: 'Personas', href: '/personas' },
            { title: 'Ficha', href: '' },
        ],
    },
});

const { puede } = usePermisos();

const ficha = useConsulta((senal) =>
    personasApi.mostrar(props.persona, senal).then((r) => r.data),
);
const p = computed<Persona | null>(() => ficha.datos.value);
const cliente = computed(() => p.value?.roles.cliente ?? null);

const bloqueos = useConsulta(
    (senal) => personasApi.bloqueos(props.persona, senal).then((r) => r.data),
    {
        inmediata: puede('personas.bloqueo.ver'),
    },
);
const vigentes = computed(() =>
    (bloqueos.datos.value ?? []).filter((b) => bloqueoVigente(b)),
);

type Pestana = 'resumen' | 'bloqueos' | 'documentos' | 'creditos' | 'rechazos';
const pestana = ref<Pestana>('resumen');
const pestanas = computed(() =>
    (
        [
            { clave: 'resumen', titulo: 'Resumen', visible: true },
            {
                clave: 'bloqueos',
                titulo: 'Bloqueos',
                visible: puede('personas.bloqueo.ver'),
            },
            {
                clave: 'documentos',
                titulo: 'Documentos',
                visible: puede('personas.documento.ver'),
            },
            {
                clave: 'creditos',
                titulo: 'Créditos',
                visible: !!cliente.value && puede('creditos.credito.ver'),
            },
            {
                clave: 'rechazos',
                titulo: 'Rechazos',
                visible: puede('originacion.historial_rechazos.ver'),
            },
        ] as { clave: Pestana; titulo: string; visible: boolean }[]
    ).filter((x) => x.visible),
);

// Secciones bajo demanda: se piden la primera vez que se abre su pestaña.
const domicilios = useConsulta(
    (s) => personasApi.domicilios(props.persona, s).then((r) => r.data),
    { inmediata: false },
);
const contactos = useConsulta(
    (s) => personasApi.contactos(props.persona, s).then((r) => r.data),
    { inmediata: false },
);
const documentos = useConsulta(
    (s) => personasApi.documentos(props.persona, s).then((r) => r.data),
    { inmediata: false },
);
const rechazos = useConsulta(
    (s) => personasApi.rechazos(props.persona, s).then((r) => r.data),
    { inmediata: false },
);
const creditos = useConsulta<Credito[]>(
    (s) =>
        creditosApi
            .listar({ cliente: cliente.value!.uuid, por_pagina: 50 }, s)
            .then((r) => r.data),
    { inmediata: false },
);
const integral = useConsulta(
    (s) =>
        clientesApi.vistaIntegral(cliente.value!.uuid, s).then((r) => r.data),
    { inmediata: false },
);

const cargadas = new Set<string>();

function cargarUnaVez(clave: string, accion: () => Promise<void>): void {
    if (!cargadas.has(clave)) {
        cargadas.add(clave);
        void accion();
    }
}

watch(
    [pestana, p],
    ([t, persona]) => {
        if (!persona) {
            return;
        }

        if (t === 'resumen') {
            if (puede('personas.domicilio.ver')) {
                cargarUnaVez('domicilios', domicilios.recargar);
            }

            if (puede('personas.contacto.ver')) {
                cargarUnaVez('contactos', contactos.recargar);
            }

            if (
                persona.roles.cliente &&
                puede('personas.cliente.vista_integral')
            ) {
                cargarUnaVez('integral', integral.recargar);
            }
        } else if (t === 'documentos') {
            cargarUnaVez('documentos', documentos.recargar);
        } else if (t === 'rechazos') {
            cargarUnaVez('rechazos', rechazos.recargar);
        } else if (t === 'creditos' && persona.roles.cliente) {
            cargarUnaVez('creditos', creditos.recargar);
        }
    },
    { immediate: true },
);

const editar = ref(false);

function guardada(nueva: Persona): void {
    ficha.datos.value = nueva;
}

const datosGenerales = computed(() => {
    const x = p.value;

    if (!x) {
        return [];
    }

    if (x.fisica) {
        const f = x.fisica;

        return [
            { etiqueta: 'CURP', valor: f.curp, clave: true },
            { etiqueta: 'RFC', valor: f.rfc, clave: true },
            {
                etiqueta: 'Fecha de nacimiento',
                valor: f.fecha_nacimiento,
                fecha: true,
            },
            {
                etiqueta: 'Sexo',
                valor:
                    f.sexo === 'H'
                        ? 'Hombre'
                        : f.sexo === 'M'
                          ? 'Mujer'
                          : f.sexo === 'X'
                            ? 'No binario'
                            : null,
            },
            { etiqueta: 'Nacionalidad', valor: f.nacionalidad },
            {
                etiqueta: 'Estado civil',
                valor: f.estado_civil ? humanizar(f.estado_civil) : null,
            },
            { etiqueta: 'Ocupación', valor: f.ocupacion },
            { etiqueta: 'Actividad económica', valor: f.actividad_economica },
        ];
    }

    const m = x.moral!;

    return [
        { etiqueta: 'RFC', valor: m.rfc, clave: true },
        { etiqueta: 'Nombre comercial', valor: m.nombre_comercial },
        {
            etiqueta: 'Fecha de constitución',
            valor: m.fecha_constitucion,
            fecha: true,
        },
    ];
});

function tamano(bytes: number): string {
    return bytes >= 1048576
        ? `${(bytes / 1048576).toFixed(1)} MB`
        : `${formatearEntero(Math.max(1, Math.round(bytes / 1024)))} KB`;
}

const resorte = { type: 'spring', stiffness: 380, damping: 32 } as const;
</script>

<template>
    <Head :title="p?.nombre_completo ?? 'Persona'" />

    <MotionConfig reduced-motion="user">
        <div class="flex flex-col gap-5 p-4 md:p-6">
            <Link
                href="/personas"
                class="inline-flex w-fit items-center gap-1 text-sm text-muted-foreground hover:text-foreground"
            >
                <ChevronLeft class="size-4" aria-hidden="true" />
                Personas
            </Link>

            <EstadoError
                v-if="ficha.error.value"
                :error="ficha.error.value"
                @reintentar="ficha.recargar"
            />

            <div v-else-if="!p" class="space-y-4">
                <div class="h-24 animate-pulso rounded-xl bg-muted" />
                <div class="h-64 animate-pulso rounded-xl bg-muted" />
            </div>

            <template v-else>
                <!-- Encabezado de identidad -->
                <motion.header
                    class="relative overflow-hidden rounded-xl border bg-card p-5 shadow-e1"
                    :initial="{ opacity: 0, y: 8 }"
                    :animate="{ opacity: 1, y: 0 }"
                    :transition="{ duration: 0.22, ease: [0.16, 1, 0.3, 1] }"
                >
                    <div
                        class="ficha-trama pointer-events-none absolute inset-0"
                        aria-hidden="true"
                    />
                    <div class="relative flex flex-wrap items-center gap-4">
                        <span
                            class="flex size-14 shrink-0 items-center justify-center rounded-2xl bg-primary text-lg font-semibold text-primary-foreground shadow-e1"
                            aria-hidden="true"
                        >
                            <Building2
                                v-if="p.tipo === 'moral'"
                                class="size-6"
                            />
                            <template v-else>{{
                                iniciales(p.nombre_completo)
                            }}</template>
                        </span>
                        <div class="min-w-0 flex-1 space-y-1">
                            <h1 class="truncate text-titulo">
                                {{ p.nombre_completo }}
                            </h1>
                            <div
                                class="flex flex-wrap items-center gap-1.5 text-sm text-muted-foreground"
                            >
                                <span class="inline-flex items-center gap-1">
                                    <component
                                        :is="
                                            p.tipo === 'moral'
                                                ? Building2
                                                : UserRound
                                        "
                                        class="size-3.5"
                                        aria-hidden="true"
                                    />
                                    {{
                                        p.tipo === 'moral'
                                            ? 'Persona moral'
                                            : 'Persona física'
                                    }}
                                </span>
                                <InsigniaEstado :estado="p.estado" />
                                <InsigniaEstado
                                    v-if="p.roles.cliente"
                                    estado="cliente"
                                    rol="info"
                                    :etiqueta="`Cliente ${p.roles.cliente.numero_cliente} · ${humanizar(p.roles.cliente.estado)}`"
                                />
                                <InsigniaEstado
                                    v-if="p.roles.colaborador"
                                    estado="colaborador"
                                    :rol="
                                        p.roles.colaborador.estado === 'activo'
                                            ? 'positivo'
                                            : 'neutro'
                                    "
                                    :etiqueta="`Colaborador ${p.roles.colaborador.numero_empleado} · ${humanizar(p.roles.colaborador.estado)}`"
                                />
                            </div>
                        </div>
                        <PermisoGate permiso="personas.persona.editar">
                            <Button variant="outline" @click="editar = true">
                                <Pencil class="size-4" aria-hidden="true" />
                                Editar datos
                            </Button>
                        </PermisoGate>
                    </div>

                    <Transition name="deslizar">
                        <div
                            v-if="vigentes.length"
                            class="relative mt-4 flex items-center gap-2 rounded-lg border border-negativo/40 bg-negativo-tenue px-3 py-2 text-sm text-negativo"
                            role="alert"
                        >
                            <Ban class="size-4 shrink-0" aria-hidden="true" />
                            <span class="flex-1">
                                {{
                                    vigentes.length === 1
                                        ? 'Tiene un bloqueo vigente.'
                                        : `Tiene ${vigentes.length} bloqueos vigentes.`
                                }}
                            </span>
                            <button
                                type="button"
                                class="font-medium underline-offset-2 hover:underline"
                                @click="pestana = 'bloqueos'"
                            >
                                Ver bloqueos
                            </button>
                        </div>
                    </Transition>
                </motion.header>

                <!-- Pestañas -->
                <nav
                    class="flex gap-1 overflow-x-auto border-b"
                    aria-label="Secciones de la ficha"
                    role="tablist"
                >
                    <button
                        v-for="t in pestanas"
                        :key="t.clave"
                        type="button"
                        role="tab"
                        :aria-selected="pestana === t.clave"
                        :class="[
                            'relative h-10 shrink-0 px-3 text-sm transition-colors duration-(--dur-instant)',
                            pestana === t.clave
                                ? 'font-medium text-foreground'
                                : 'text-muted-foreground hover:text-foreground',
                        ]"
                        @click="pestana = t.clave"
                    >
                        {{ t.titulo }}
                        <span
                            v-if="t.clave === 'bloqueos' && vigentes.length"
                            class="ml-1 inline-flex size-4 items-center justify-center rounded-full bg-negativo text-[10px] text-white"
                        >
                            {{ vigentes.length }}
                        </span>
                        <motion.span
                            v-if="pestana === t.clave"
                            layout-id="ficha-pestana"
                            class="absolute inset-x-1 -bottom-px h-0.5 rounded-full bg-primary"
                            :transition="resorte"
                        />
                    </button>
                </nav>

                <Transition name="desvanecer" mode="out-in">
                    <!-- Resumen -->
                    <div
                        v-if="pestana === 'resumen'"
                        key="resumen"
                        class="grid gap-4 xl:grid-cols-12"
                    >
                        <section
                            class="space-y-3 rounded-xl border bg-card p-5 xl:col-span-7"
                            aria-labelledby="t-datos"
                        >
                            <h2 id="t-datos" class="text-subtitulo">
                                Datos generales
                            </h2>
                            <dl class="grid gap-x-6 gap-y-3 sm:grid-cols-2">
                                <div
                                    v-for="d in datosGenerales"
                                    :key="d.etiqueta"
                                    class="min-w-0"
                                >
                                    <dt class="text-meta text-muted-foreground">
                                        {{ d.etiqueta }}
                                    </dt>
                                    <dd
                                        :class="[
                                            'truncate',
                                            d.clave ? 'clave' : '',
                                        ]"
                                    >
                                        <Fecha
                                            v-if="d.fecha && d.valor"
                                            :valor="d.valor"
                                        />
                                        <template v-else>{{
                                            d.valor || '—'
                                        }}</template>
                                    </dd>
                                </div>
                                <template v-if="p.fisica">
                                    <div>
                                        <dt
                                            class="text-meta text-muted-foreground"
                                        >
                                            Ingresos mensuales
                                        </dt>
                                        <dd>
                                            <Monto
                                                v-if="
                                                    p.fisica.ingresos_mensuales
                                                "
                                                :valor="
                                                    p.fisica.ingresos_mensuales
                                                "
                                            /><template v-else>—</template>
                                        </dd>
                                    </div>
                                    <div>
                                        <dt
                                            class="text-meta text-muted-foreground"
                                        >
                                            Egresos mensuales
                                        </dt>
                                        <dd>
                                            <Monto
                                                v-if="
                                                    p.fisica.egresos_mensuales
                                                "
                                                :valor="
                                                    p.fisica.egresos_mensuales
                                                "
                                            /><template v-else>—</template>
                                        </dd>
                                    </div>
                                </template>
                            </dl>
                        </section>

                        <div class="space-y-4 xl:col-span-5">
                            <section
                                v-if="
                                    integral.datos.value?.conflictos_interes
                                        .length
                                "
                                class="flex gap-3 rounded-xl border border-pendiente/40 bg-pendiente-tenue p-4 text-sm"
                                role="note"
                            >
                                <ShieldAlert
                                    class="size-5 shrink-0 text-pendiente"
                                    aria-hidden="true"
                                />
                                <div>
                                    <p class="font-medium">
                                        Posible conflicto de interés
                                    </p>
                                    <p class="text-muted-foreground">
                                        Relacionada con
                                        {{
                                            integral.datos.value
                                                .conflictos_interes.length === 1
                                                ? 'un colaborador'
                                                : `${integral.datos.value.conflictos_interes.length} colaboradores`
                                        }}
                                        ({{
                                            integral.datos.value.conflictos_interes
                                                .map((c) => humanizar(c.tipo))
                                                .join(', ')
                                        }}).
                                    </p>
                                </div>
                            </section>

                            <section
                                v-if="puede('personas.domicilio.ver')"
                                class="space-y-2 rounded-xl border bg-card p-5"
                                aria-labelledby="t-dom"
                            >
                                <h2
                                    id="t-dom"
                                    class="flex items-center gap-2 text-subtitulo"
                                >
                                    <MapPin
                                        class="size-4 text-muted-foreground"
                                        aria-hidden="true"
                                    />Domicilios
                                </h2>
                                <EstadoError
                                    v-if="domicilios.error.value"
                                    :error="domicilios.error.value"
                                    compacto
                                    @reintentar="domicilios.recargar"
                                />
                                <div
                                    v-else-if="
                                        domicilios.cargando.value &&
                                        !domicilios.datos.value
                                    "
                                    class="h-12 animate-pulso rounded bg-muted"
                                />
                                <p
                                    v-else-if="!domicilios.datos.value?.length"
                                    class="text-sm text-muted-foreground"
                                >
                                    Sin domicilios registrados.
                                </p>
                                <ul v-else class="divide-y text-sm">
                                    <li
                                        v-for="d in domicilios.datos.value"
                                        :key="d.uuid"
                                        class="py-2"
                                    >
                                        <span
                                            class="text-meta text-muted-foreground"
                                            >{{ humanizar(d.tipo) }}</span
                                        >
                                        <p>
                                            {{
                                                [
                                                    d.calle,
                                                    d.numero_exterior,
                                                    d.numero_interior,
                                                ]
                                                    .filter(Boolean)
                                                    .join(' ')
                                            }}
                                            {{
                                                [
                                                    d.colonia,
                                                    d.codigo_postal,
                                                    d.municipio,
                                                    d.estado,
                                                ]
                                                    .filter(Boolean)
                                                    .join(', ')
                                            }}
                                        </p>
                                    </li>
                                </ul>
                            </section>

                            <section
                                v-if="puede('personas.contacto.ver')"
                                class="space-y-2 rounded-xl border bg-card p-5"
                                aria-labelledby="t-con"
                            >
                                <h2
                                    id="t-con"
                                    class="flex items-center gap-2 text-subtitulo"
                                >
                                    <Phone
                                        class="size-4 text-muted-foreground"
                                        aria-hidden="true"
                                    />Contacto
                                </h2>
                                <EstadoError
                                    v-if="contactos.error.value"
                                    :error="contactos.error.value"
                                    compacto
                                    @reintentar="contactos.recargar"
                                />
                                <div
                                    v-else-if="
                                        contactos.cargando.value &&
                                        !contactos.datos.value
                                    "
                                    class="h-12 animate-pulso rounded bg-muted"
                                />
                                <p
                                    v-else-if="!contactos.datos.value?.length"
                                    class="text-sm text-muted-foreground"
                                >
                                    Sin datos de contacto.
                                </p>
                                <ul v-else class="divide-y text-sm">
                                    <li
                                        v-for="c in contactos.datos.value"
                                        :key="c.uuid"
                                        class="flex items-center gap-2 py-2"
                                    >
                                        <span
                                            class="w-20 text-meta text-muted-foreground"
                                            >{{ humanizar(c.tipo) }}</span
                                        >
                                        <span class="flex-1 truncate clave">{{
                                            c.valor
                                        }}</span>
                                        <InsigniaEstado
                                            v-if="c.principal"
                                            estado="principal"
                                            rol="info"
                                            etiqueta="Principal"
                                        />
                                    </li>
                                </ul>
                            </section>
                        </div>
                    </div>

                    <!-- Bloqueos -->
                    <PanelBloqueos
                        v-else-if="pestana === 'bloqueos'"
                        key="bloqueos"
                        :persona="p.uuid"
                        :bloqueos="bloqueos.datos.value ?? []"
                        :cargando="bloqueos.cargando.value"
                        :error="bloqueos.error.value"
                        class="rounded-xl border bg-card p-5"
                        @cambio="bloqueos.recargar"
                        @reintentar="bloqueos.recargar"
                    />

                    <!-- Documentos -->
                    <section
                        v-else-if="pestana === 'documentos'"
                        key="documentos"
                        class="rounded-xl border bg-card p-5"
                    >
                        <EstadoError
                            v-if="documentos.error.value"
                            :error="documentos.error.value"
                            compacto
                            @reintentar="documentos.recargar"
                        />
                        <div
                            v-else-if="
                                documentos.cargando.value &&
                                !documentos.datos.value
                            "
                            class="space-y-2"
                        >
                            <div
                                v-for="n in 3"
                                :key="n"
                                class="h-12 animate-pulso rounded bg-muted"
                            />
                        </div>
                        <EstadoVacio
                            v-else-if="!documentos.datos.value?.length"
                            titulo="Sin documentos"
                            :icono="FileText"
                        />
                        <TransitionGroup
                            v-else
                            tag="ul"
                            name="lista"
                            class="divide-y"
                        >
                            <li
                                v-for="d in documentos.datos.value"
                                :key="d.uuid"
                                class="flex items-center gap-3 py-3"
                            >
                                <span
                                    class="flex size-9 items-center justify-center rounded-md bg-muted text-muted-foreground"
                                >
                                    <FileText
                                        class="size-4"
                                        aria-hidden="true"
                                    />
                                </span>
                                <div class="min-w-0 flex-1">
                                    <p class="truncate font-medium">
                                        {{ humanizar(d.tipo) }}
                                    </p>
                                    <p
                                        class="truncate text-xs text-muted-foreground"
                                    >
                                        {{ d.nombre_original }} ·
                                        {{ tamano(d.tamano_bytes) }}
                                    </p>
                                </div>
                                <InsigniaEstado :estado="d.estado" />
                                <Button
                                    as="a"
                                    :href="
                                        personasApi.urlDescargaDocumento(d.uuid)
                                    "
                                    variant="ghost"
                                    size="icon-sm"
                                    :aria-label="`Descargar ${d.nombre_original}`"
                                >
                                    <Download
                                        class="size-4"
                                        aria-hidden="true"
                                    />
                                </Button>
                            </li>
                        </TransitionGroup>
                    </section>

                    <!-- Créditos -->
                    <section
                        v-else-if="pestana === 'creditos'"
                        key="creditos"
                        class="rounded-xl border bg-card p-5"
                    >
                        <EstadoError
                            v-if="creditos.error.value"
                            :error="creditos.error.value"
                            compacto
                            @reintentar="creditos.recargar"
                        />
                        <div
                            v-else-if="
                                creditos.cargando.value && !creditos.datos.value
                            "
                            class="space-y-2"
                        >
                            <div
                                v-for="n in 3"
                                :key="n"
                                class="h-14 animate-pulso rounded bg-muted"
                            />
                        </div>
                        <EstadoVacio
                            v-else-if="!creditos.datos.value?.length"
                            titulo="Sin créditos"
                            :icono="Landmark"
                        />
                        <TransitionGroup
                            v-else
                            tag="ul"
                            name="lista"
                            class="grid gap-3 md:grid-cols-2"
                        >
                            <li v-for="c in creditos.datos.value" :key="c.uuid">
                                <button
                                    type="button"
                                    class="group w-full rounded-lg border p-4 text-left transition-[border-color,transform] duration-(--dur-rapida) hover:-translate-y-0.5 hover:border-primary/50"
                                    @click="router.visit(`/creditos/${c.uuid}`)"
                                >
                                    <div
                                        class="flex items-center justify-between gap-2"
                                    >
                                        <span class="clave font-medium">{{
                                            c.numero_contrato
                                        }}</span>
                                        <InsigniaEstado :estado="c.estado" />
                                    </div>
                                    <p
                                        class="mt-1 text-xs text-muted-foreground"
                                    >
                                        {{ c.producto?.nombre ?? '—' }} ·
                                        {{ c.sucursal?.nombre ?? '—' }}
                                    </p>
                                    <div
                                        class="mt-3 flex items-end justify-between gap-2"
                                    >
                                        <div>
                                            <p
                                                class="text-meta text-muted-foreground"
                                            >
                                                Saldo
                                            </p>
                                            <Monto
                                                :valor="
                                                    c.saldo?.saldo_total ?? null
                                                "
                                                tamano="lg"
                                            />
                                        </div>
                                        <InsigniaEstado
                                            v-if="c.saldo"
                                            :estado="
                                                String(c.saldo.dias_atraso)
                                            "
                                            :rol="
                                                rolPorDiasAtraso(
                                                    c.saldo.dias_atraso,
                                                )
                                            "
                                            :etiqueta="
                                                c.saldo.dias_atraso > 0
                                                    ? `${c.saldo.dias_atraso} días de atraso`
                                                    : 'Al día'
                                            "
                                        />
                                    </div>
                                </button>
                            </li>
                        </TransitionGroup>
                    </section>

                    <!-- Rechazos -->
                    <section
                        v-else
                        key="rechazos"
                        class="rounded-xl border bg-card p-5"
                    >
                        <EstadoError
                            v-if="rechazos.error.value"
                            :error="rechazos.error.value"
                            compacto
                            @reintentar="rechazos.recargar"
                        />
                        <div
                            v-else-if="
                                rechazos.cargando.value && !rechazos.datos.value
                            "
                            class="h-20 animate-pulso rounded bg-muted"
                        />
                        <EstadoVacio
                            v-else-if="!rechazos.datos.value?.length"
                            titulo="Sin solicitudes rechazadas"
                            :icono="XCircle"
                        />
                        <ol v-else class="relative space-y-4 border-l pl-5">
                            <li
                                v-for="r in rechazos.datos.value"
                                :key="r.rechazo_uuid"
                                class="relative"
                            >
                                <span
                                    class="absolute top-1.5 -left-[25px] size-2.5 rounded-full bg-negativo ring-4 ring-card"
                                    aria-hidden="true"
                                />
                                <p
                                    class="flex flex-wrap items-center gap-2 font-medium"
                                >
                                    <span class="clave">{{
                                        r.folio ?? 'Solicitud'
                                    }}</span>
                                    <span
                                        class="text-sm font-normal text-muted-foreground"
                                        ><Fecha
                                            :valor="r.rechazado_en"
                                            modo="fecha_hora"
                                    /></span>
                                </p>
                                <p class="text-sm">
                                    {{
                                        r.motivo
                                            ? humanizar(r.motivo)
                                            : 'Sin motivo'
                                    }}<template v-if="r.categoria">
                                        · {{ humanizar(r.categoria) }}</template
                                    >
                                </p>
                                <p
                                    v-if="r.comentario"
                                    class="text-sm text-muted-foreground"
                                >
                                    {{ r.comentario }}
                                </p>
                                <p
                                    v-if="r.instancia"
                                    class="text-xs text-muted-foreground"
                                >
                                    Rechazada en {{ humanizar(r.instancia) }}
                                </p>
                            </li>
                        </ol>
                    </section>
                </Transition>
            </template>

            <FormularioPersona
                v-model:abierto="editar"
                :persona="p"
                @guardada="guardada"
            />
        </div>
    </MotionConfig>
</template>

<style scoped>
.ficha-trama {
    background:
        radial-gradient(
            120% 140% at 100% 0%,
            color-mix(in oklch, var(--primary) 10%, transparent),
            transparent 55%
        ),
        radial-gradient(
            80% 120% at 0% 100%,
            color-mix(in oklch, var(--marca) 12%, transparent),
            transparent 60%
        );
}
</style>
