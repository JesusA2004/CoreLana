<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { ref } from 'vue';
import { toast } from 'vue-sonner';
import { LogOut, Monitor, Smartphone, Trash2 } from '@lucide/vue';
import DialogoConfirmar from '@/components/nucleo/DialogoConfirmar.vue';
import EncabezadoPagina from '@/components/nucleo/EncabezadoPagina.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import PermisoGate from '@/components/nucleo/PermisoGate.vue';
import { Button } from '@/components/ui/button';
import { useTablaCursor } from '@/composables/useTablaCursor';
import { mensajeDeError } from '@/lib/api';
import { sesionesApi } from '@/lib/api/servicios';
import type { SesionUsuario } from '@/lib/api/tipos';

defineOptions({ layout: { breadcrumbs: [{ title: 'Mi cuenta', href: '/cuenta/sesiones' }, { title: 'Mis sesiones', href: '/cuenta/sesiones' }] } });

const filtro = ref<'activas' | 'cerradas'>('activas');
const lista = useTablaCursor<SesionUsuario>(
    ({ cursor, limite, senal }) => sesionesApi.listar({ estado: filtro.value, cursor: cursor ?? undefined, por_pagina: limite }, senal),
    { limite: 25 },
);

function cambiarFiltro(v: 'activas' | 'cerradas'): void {
    filtro.value = v;
    void lista.recargar();
}

type Confirmacion = { tipo: 'cerrar' | 'eliminar'; sesion: SesionUsuario } | { tipo: 'cerrar_todas' | 'eliminar_cerradas' } | null;
const confirmacion = ref<Confirmacion>(null);
const procesando = ref(false);
const error = ref<unknown>(null);

const TEXTOS = {
    cerrar: { titulo: 'Cerrar esta sesión', boton: 'Cerrar sesión', ok: 'Sesión cerrada' },
    eliminar: { titulo: 'Quitar del historial', boton: 'Quitar', ok: 'Sesión quitada del historial' },
    cerrar_todas: { titulo: 'Cerrar las demás sesiones', boton: 'Cerrar todas', ok: 'Se cerraron tus otras sesiones' },
    eliminar_cerradas: { titulo: 'Limpiar historial', boton: 'Limpiar', ok: 'Historial limpio' },
} as const;

async function confirmar(): Promise<void> {
    const c = confirmacion.value;

    if (!c) {
        return;
    }

    procesando.value = true;
    error.value = null;

    try {
        if (c.tipo === 'cerrar') {
            await sesionesApi.cerrar(c.sesion.uuid);
        } else if (c.tipo === 'eliminar') {
            await sesionesApi.eliminar(c.sesion.uuid);
        } else if (c.tipo === 'cerrar_todas') {
            await sesionesApi.cerrarTodas();
        } else {
            await sesionesApi.eliminarCerradas();
        }

        toast.success(TEXTOS[c.tipo].ok);
        confirmacion.value = null;
        await lista.recargar();
    } catch (e) {
        error.value = e;
        toast.error(mensajeDeError(e));
    } finally {
        procesando.value = false;
    }
}

function descripcion(s: SesionUsuario): string {
    return [s.navegador, s.sistema_operativo].filter(Boolean).join(' en ') || s.dispositivo || (s.tipo === 'app' ? 'App móvil' : 'Navegador');
}

const FILTROS = ['activas', 'cerradas'] as const;
</script>

<template>
    <Head title="Mis sesiones" />

    <div class="mx-auto flex w-full max-w-4xl flex-col gap-5 p-4 md:p-6">
        <EncabezadoPagina titulo="Mis sesiones" descripcion="Dispositivos y navegadores donde tu cuenta está o estuvo abierta.">
            <template #acciones>
                <PermisoGate permiso="seguridad.sesion.cerrar_propias">
                    <Button v-if="filtro === 'activas'" variant="outline" @click="confirmacion = { tipo: 'cerrar_todas' }">
                        <LogOut class="size-4" aria-hidden="true" />Cerrar las demás
                    </Button>
                </PermisoGate>
                <PermisoGate permiso="seguridad.sesion.eliminar_propias">
                    <Button v-if="filtro === 'cerradas'" variant="outline" @click="confirmacion = { tipo: 'eliminar_cerradas' }">
                        <Trash2 class="size-4" aria-hidden="true" />Limpiar historial
                    </Button>
                </PermisoGate>
            </template>
        </EncabezadoPagina>

        <div class="inline-flex self-start rounded-md border bg-card p-0.5" role="tablist" aria-label="Filtrar sesiones">
            <button
                v-for="f in FILTROS"
                :key="f"
                role="tab"
                :aria-selected="filtro === f"
                :class="[
                    'rounded-[5px] px-3 py-1 text-sm transition-colors duration-(--dur-instant)',
                    filtro === f ? 'bg-primary text-primary-foreground' : 'text-muted-foreground hover:text-foreground',
                ]"
                @click="cambiarFiltro(f)"
            >
                {{ f === 'activas' ? 'Activas' : 'Cerradas' }}
            </button>
        </div>

        <EstadoError v-if="lista.error.value" :error="lista.error.value" @reintentar="lista.recargar" />
        <div v-else-if="lista.cargando.value && lista.filas.value.length === 0" class="space-y-2">
            <div v-for="n in 3" :key="n" class="h-20 animate-pulso rounded-lg bg-muted" />
        </div>
        <EstadoVacio
            v-else-if="lista.filas.value.length === 0"
            :titulo="filtro === 'activas' ? 'Sin sesiones activas' : 'Sin sesiones cerradas'"
            :icono="Monitor"
        />

        <TransitionGroup v-else tag="ul" name="lista" class="relative flex flex-col gap-2">
            <li
                v-for="s in lista.filas.value"
                :key="s.uuid"
                :class="['flex items-center gap-4 rounded-lg border bg-card p-4', s.es_actual && 'border-primary/50']"
            >
                <span class="flex size-10 shrink-0 items-center justify-center rounded-md bg-muted text-muted-foreground">
                    <component :is="s.tipo === 'app' ? Smartphone : Monitor" class="size-5" :stroke-width="1.75" aria-hidden="true" />
                </span>
                <div class="min-w-0 flex-1">
                    <p class="flex flex-wrap items-center gap-2 font-medium">
                        {{ descripcion(s) }}
                        <span v-if="s.es_actual" class="rounded-sm bg-primary/10 px-1.5 text-xs text-primary">Esta sesión</span>
                        <InsigniaEstado :estado="s.estado" />
                    </p>
                    <p class="text-sm text-muted-foreground">
                        <span v-if="s.ip" class="clave">{{ s.ip }}</span>
                        <template v-if="s.empresa"> en {{ s.empresa }}</template>. Inició
                        <Fecha :valor="s.iniciada_en" modo="relativo" />,
                        <template v-if="s.cerrada_en">cerró <Fecha :valor="s.cerrada_en" modo="relativo" /></template>
                        <template v-else>última actividad <Fecha :valor="s.ultima_actividad_en" modo="relativo" /></template>
                    </p>
                </div>
                <PermisoGate v-if="s.estado === 'activa' && !s.es_actual" permiso="seguridad.sesion.cerrar_propias">
                    <Button variant="ghost" size="sm" @click="confirmacion = { tipo: 'cerrar', sesion: s }">Cerrar</Button>
                </PermisoGate>
                <PermisoGate v-if="s.estado !== 'activa'" permiso="seguridad.sesion.eliminar_propias">
                    <Button variant="ghost" size="icon" aria-label="Quitar del historial" @click="confirmacion = { tipo: 'eliminar', sesion: s }">
                        <Trash2 class="size-4" aria-hidden="true" />
                    </Button>
                </PermisoGate>
            </li>
        </TransitionGroup>

        <nav v-if="lista.hayAnterior.value || lista.haySiguiente.value" class="flex justify-end gap-2" aria-label="Paginación">
            <Button variant="outline" size="sm" :disabled="!lista.hayAnterior.value" @click="lista.anterior">Anterior</Button>
            <Button variant="outline" size="sm" :disabled="!lista.haySiguiente.value" @click="lista.siguiente">Siguiente</Button>
        </nav>
    </div>

    <DialogoConfirmar
        :abierto="confirmacion !== null"
        :titulo="confirmacion ? TEXTOS[confirmacion.tipo].titulo : ''"
        :texto-confirmar="confirmacion ? TEXTOS[confirmacion.tipo].boton : 'Confirmar'"
        :destructivo="confirmacion?.tipo !== 'eliminar'"
        :procesando="procesando"
        :error="error"
        @update:abierto="(v) => !v && (confirmacion = null)"
        @confirmar="confirmar"
    >
        <p v-if="confirmacion?.tipo === 'cerrar_todas'" class="text-sm text-muted-foreground">
            Se cerrará tu cuenta en todos los demás dispositivos. Esta sesión sigue abierta.
        </p>
    </DialogoConfirmar>
</template>
