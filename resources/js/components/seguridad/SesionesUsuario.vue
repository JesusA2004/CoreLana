<script setup lang="ts">
import { ref, watch } from 'vue';
import { toast } from 'vue-sonner';
import { LogOut, Monitor, Smartphone, Trash2 } from '@lucide/vue';
import DialogoConfirmar from '@/components/nucleo/DialogoConfirmar.vue';
import EstadoError from '@/components/nucleo/EstadoError.vue';
import EstadoVacio from '@/components/nucleo/EstadoVacio.vue';
import Fecha from '@/components/nucleo/Fecha.vue';
import InsigniaEstado from '@/components/nucleo/InsigniaEstado.vue';
import PermisoGate from '@/components/nucleo/PermisoGate.vue';
import { Button } from '@/components/ui/button';
import { useTablaCursor } from '@/composables/useTablaCursor';
import { mensajeDeError } from '@/lib/api';
import { seguridadApi } from '@/lib/api/seguridad';
import type { SesionUsuario } from '@/lib/api/tipos';

/** Sesiones de OTRO usuario: cerrar una o todas y limpiar las cerradas (permisos *_todas). */
const props = defineProps<{ usuario: string }>();

const filtro = ref<'activas' | 'cerradas'>('activas');
const lista = useTablaCursor<SesionUsuario>(
    ({ cursor, limite, senal }) =>
        seguridadApi.sesionesUsuario(
            props.usuario,
            {
                estado: filtro.value,
                cursor: cursor ?? undefined,
                por_pagina: limite,
            },
            senal,
        ),
    { limite: 20 },
);

watch(
    () => props.usuario,
    () => void lista.recargar(),
);

function cambiarFiltro(v: 'activas' | 'cerradas'): void {
    filtro.value = v;
    void lista.recargar();
}

type Confirmacion =
    | { tipo: 'cerrar' | 'eliminar'; sesion: SesionUsuario }
    | { tipo: 'cerrar_todas' | 'eliminar_cerradas' }
    | null;
const confirmacion = ref<Confirmacion>(null);
const procesando = ref(false);
const error = ref<unknown>(null);

const TEXTOS = {
    cerrar: {
        titulo: 'Cerrar esta sesión',
        boton: 'Cerrar sesión',
        ok: 'Sesión cerrada',
    },
    eliminar: {
        titulo: 'Quitar del historial',
        boton: 'Quitar',
        ok: 'Sesión quitada del historial',
    },
    cerrar_todas: {
        titulo: 'Cerrar todas sus sesiones',
        boton: 'Cerrar todas',
        ok: 'Se cerraron todas sus sesiones',
    },
    eliminar_cerradas: {
        titulo: 'Limpiar historial',
        boton: 'Limpiar',
        ok: 'Historial limpio',
    },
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
            await seguridadApi.cerrarSesionUsuario(
                props.usuario,
                c.sesion.uuid,
            );
        } else if (c.tipo === 'eliminar') {
            await seguridadApi.eliminarSesionUsuario(
                props.usuario,
                c.sesion.uuid,
            );
        } else if (c.tipo === 'cerrar_todas') {
            await seguridadApi.cerrarTodasUsuario(props.usuario);
        } else {
            await seguridadApi.eliminarCerradasUsuario(props.usuario);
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
    return (
        [s.navegador, s.sistema_operativo].filter(Boolean).join(' en ') ||
        s.dispositivo ||
        (s.tipo === 'app' ? 'App móvil' : 'Navegador')
    );
}
</script>

<template>
    <section class="space-y-3" aria-labelledby="t-sesiones">
        <header class="flex flex-wrap items-center gap-2">
            <h3 id="t-sesiones" class="flex-1 text-subtitulo">Sesiones</h3>
            <div
                class="flex rounded-md border p-0.5 text-xs"
                role="radiogroup"
                aria-label="Filtrar sesiones"
            >
                <button
                    v-for="f in ['activas', 'cerradas'] as const"
                    :key="f"
                    type="button"
                    role="radio"
                    :aria-checked="filtro === f"
                    :class="[
                        'rounded px-2 py-1 capitalize transition-colors',
                        filtro === f
                            ? 'bg-muted font-medium'
                            : 'text-muted-foreground',
                    ]"
                    @click="cambiarFiltro(f)"
                >
                    {{ f }}
                </button>
            </div>
            <PermisoGate permiso="seguridad.sesion.cerrar_todas">
                <Button
                    v-if="filtro === 'activas' && lista.filas.value.length"
                    size="sm"
                    variant="outline"
                    @click="confirmacion = { tipo: 'cerrar_todas' }"
                >
                    <LogOut class="size-4" aria-hidden="true" />Cerrar todas
                </Button>
            </PermisoGate>
            <PermisoGate permiso="seguridad.sesion.eliminar_todas">
                <Button
                    v-if="filtro === 'cerradas' && lista.filas.value.length"
                    size="sm"
                    variant="outline"
                    @click="confirmacion = { tipo: 'eliminar_cerradas' }"
                >
                    <Trash2 class="size-4" aria-hidden="true" />Limpiar
                </Button>
            </PermisoGate>
        </header>

        <EstadoError
            v-if="lista.error.value"
            :error="lista.error.value"
            compacto
            @reintentar="lista.recargar"
        />
        <div
            v-else-if="lista.cargando.value && !lista.filas.value.length"
            class="space-y-2"
        >
            <div
                v-for="n in 2"
                :key="n"
                class="h-14 animate-pulso rounded-md bg-muted"
            />
        </div>
        <EstadoVacio
            v-else-if="!lista.filas.value.length"
            :titulo="
                filtro === 'activas'
                    ? 'Sin sesiones abiertas'
                    : 'Sin sesiones cerradas'
            "
            :icono="Monitor"
        />
        <TransitionGroup
            v-else
            tag="ul"
            name="lista"
            class="divide-y rounded-md border"
        >
            <li
                v-for="s in lista.filas.value"
                :key="s.uuid"
                class="flex items-center gap-3 px-3 py-2.5"
            >
                <component
                    :is="s.tipo === 'app' ? Smartphone : Monitor"
                    class="size-4 shrink-0 text-muted-foreground"
                    aria-hidden="true"
                />
                <div class="min-w-0 flex-1">
                    <p class="truncate text-sm font-medium">
                        {{ descripcion(s) }}
                    </p>
                    <p class="truncate text-xs text-muted-foreground">
                        <template v-if="s.ip">{{ s.ip }} · </template>
                        <Fecha
                            :valor="s.ultima_actividad_en ?? s.iniciada_en"
                            modo="relativo"
                        />
                    </p>
                </div>
                <InsigniaEstado :estado="s.estado" />
                <PermisoGate
                    v-if="s.estado === 'activa'"
                    permiso="seguridad.sesion.cerrar_todas"
                >
                    <Button
                        variant="ghost"
                        size="icon-sm"
                        aria-label="Cerrar esta sesión"
                        @click="confirmacion = { tipo: 'cerrar', sesion: s }"
                    >
                        <LogOut class="size-4" aria-hidden="true" />
                    </Button>
                </PermisoGate>
                <PermisoGate v-else permiso="seguridad.sesion.eliminar_todas">
                    <Button
                        variant="ghost"
                        size="icon-sm"
                        aria-label="Quitar del historial"
                        @click="confirmacion = { tipo: 'eliminar', sesion: s }"
                    >
                        <Trash2 class="size-4" aria-hidden="true" />
                    </Button>
                </PermisoGate>
            </li>
        </TransitionGroup>
        <div
            v-if="lista.hayAnterior.value || lista.haySiguiente.value"
            class="flex justify-end gap-2"
        >
            <Button
                size="sm"
                variant="ghost"
                :disabled="!lista.hayAnterior.value"
                @click="lista.anterior"
                >Anterior</Button
            >
            <Button
                size="sm"
                variant="ghost"
                :disabled="!lista.haySiguiente.value"
                @click="lista.siguiente"
                >Siguiente</Button
            >
        </div>

        <DialogoConfirmar
            :abierto="confirmacion !== null"
            :titulo="confirmacion ? TEXTOS[confirmacion.tipo].titulo : ''"
            :texto-confirmar="
                confirmacion ? TEXTOS[confirmacion.tipo].boton : ''
            "
            :destructivo="
                confirmacion?.tipo === 'eliminar_cerradas' ||
                confirmacion?.tipo === 'cerrar_todas'
            "
            :procesando="procesando"
            :error="error"
            @update:abierto="(v) => !v && (confirmacion = null)"
            @confirmar="confirmar"
        />
    </section>
</template>
