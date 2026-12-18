import { usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import type { ComputedRef } from 'vue';

/**
 * Permisos efectivos del usuario en la empresa activa (prop compartida `auth.permisos`).
 * La UI solo OCULTA; el backend autoriza siempre (Autorizador::verificar).
 * Soporta comodines al final: `caja.*`, `caja.sesion.*`.
 */
export function tienePermiso(
    permisos: readonly string[] | null | undefined,
    permiso: string,
    esSuperadministrador = false,
): boolean {
    if (esSuperadministrador) {
        return true;
    }

    if (!permisos || permisos.length === 0) {
        return false;
    }

    if (permiso.endsWith('.*')) {
        const prefijo = permiso.slice(0, -1);

        return permisos.some((p) => p.startsWith(prefijo));
    }

    return permisos.includes(permiso);
}

export function tieneAlguno(
    permisos: readonly string[] | null | undefined,
    lista: readonly string[],
    esSuperadministrador = false,
): boolean {
    return lista.some((p) => tienePermiso(permisos, p, esSuperadministrador));
}

export function usePermisos(): {
    permisos: ComputedRef<string[]>;
    puede: (permiso: string) => boolean;
    puedeAlguno: (lista: readonly string[]) => boolean;
} {
    const pagina = usePage();
    const permisos = computed(() => pagina.props.auth?.permisos ?? []);
    const superadmin = computed(() => pagina.props.auth?.usuario?.es_superadministrador === true);

    return {
        permisos,
        puede: (permiso) => tienePermiso(permisos.value, permiso, superadmin.value),
        puedeAlguno: (lista) => tieneAlguno(permisos.value, lista, superadmin.value),
    };
}

export function usePuede(permiso: string): ComputedRef<boolean> {
    const { puede, permisos } = usePermisos();

    return computed(() => {
        void permisos.value;

        return puede(permiso);
    });
}
