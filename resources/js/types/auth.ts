import type { EmpresaResumen } from '@/lib/api/tipos';

export type User = {
    uuid: string;
    name: string;
    email: string;
    avatar?: string;
    email_verified_at: string | null;
    es_superadministrador: boolean;
    [key: string]: unknown;
};

export type Auth = {
    user: User;
    usuario: User | null;
    /** Permisos efectivos en la empresa activa. La UI solo oculta; el backend autoriza. */
    permisos: string[];
    empresa: EmpresaResumen | null;
    empresas: EmpresaResumen[];
};
