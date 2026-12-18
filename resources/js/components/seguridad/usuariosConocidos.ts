import { ref, shallowRef } from 'vue';
import type { Ref, ShallowRef } from 'vue';
import { seguridadApi, usuariosDeAsignaciones } from '@/lib/api/seguridad';
import type { Asignacion } from '@/lib/api/seguridad';

/**
 * Usuarios de la empresa conocidos a partir de sus asignaciones organizacionales.
 * La API aún no tiene listado de usuarios (GET /seguridad/usuarios): mientras tanto, todo usuario
 * con al menos una asignación aparece aquí. Se comparte entre pantallas y se refresca a pedido.
 */
export type UsuarioConocido = {
    uuid: string;
    nombre: string;
    asignaciones: number;
};

const usuarios = shallowRef<UsuarioConocido[]>([]);
const asignaciones = shallowRef<Asignacion[]>([]);
const cargando = ref(false);
const error = shallowRef<unknown>(null);
let promesa: Promise<void> | null = null;

async function cargarTodo(): Promise<void> {
    cargando.value = true;
    error.value = null;

    try {
        const todas: Asignacion[] = [];
        let cursor: string | null = null;

        for (let i = 0; i < 20; i++) {
            const r = await seguridadApi.asignaciones({
                por_pagina: 100,
                cursor: cursor ?? undefined,
            });
            todas.push(...r.data);
            cursor = r.meta?.siguiente_cursor ?? null;

            if (!cursor) {
                break;
            }
        }

        asignaciones.value = todas;
        usuarios.value = usuariosDeAsignaciones(todas);
    } catch (e) {
        error.value = e;
    } finally {
        cargando.value = false;
    }
}

export function useUsuariosConocidos(): {
    usuarios: ShallowRef<UsuarioConocido[]>;
    asignaciones: ShallowRef<Asignacion[]>;
    cargando: Ref<boolean>;
    error: ShallowRef<unknown>;
    recargar: () => Promise<void>;
    nombre: (uuid: string | null | undefined) => string;
} {
    if (!promesa) {
        promesa = cargarTodo();
    }

    return {
        usuarios,
        asignaciones,
        cargando,
        error,
        recargar: () => (promesa = cargarTodo()),
        nombre: (uuid) =>
            uuid
                ? (usuarios.value.find((u) => u.uuid === uuid)?.nombre ??
                  'Usuario')
                : '—',
    };
}
