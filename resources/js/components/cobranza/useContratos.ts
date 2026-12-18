import { reactive } from 'vue';
import { usePermisos } from '@/composables/usePuede';
import { creditosApi } from '@/lib/api/servicios';

export type ResumenContrato = { numero: string; cliente: string | null };

/**
 * Resuelve número de contrato y cliente de créditos referidos solo por uuid (promesas, convenios,
 * tareas). Cachea por uuid y pide en paralelo, una vez por crédito.
 */
export function useContratos(): {
    contratos: Record<string, ResumenContrato | null>;
    resolver: (uuids: (string | null | undefined)[]) => Promise<void>;
} {
    const { puede } = usePermisos();
    const contratos = reactive<Record<string, ResumenContrato | null>>({});
    const pendientes = new Set<string>();

    async function resolver(uuids: (string | null | undefined)[]): Promise<void> {
        if (!puede('creditos.credito.ver')) {
            return;
        }

        const nuevos = [...new Set(uuids.filter((u): u is string => Boolean(u)))].filter((u) => !(u in contratos) && !pendientes.has(u));

        await Promise.all(
            nuevos.map(async (u) => {
                pendientes.add(u);

                try {
                    const c = (await creditosApi.mostrar(u)).data;
                    contratos[u] = { numero: c.numero_contrato, cliente: c.cliente?.nombre ?? null };
                } catch {
                    contratos[u] = null;
                } finally {
                    pendientes.delete(u);
                }
            }),
        );
    }

    return { contratos, resolver };
}
