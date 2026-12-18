<script setup lang="ts">
import { Link, router, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import { LogOut, Monitor, MonitorSmartphone, Moon, Settings, Sun } from '@lucide/vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuGroup,
    DropdownMenuItem,
    DropdownMenuLabel,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { useAppearance } from '@/composables/useAppearance';
import { usePuede } from '@/composables/usePuede';
import { iniciales } from '@/lib/formato';
import { logout } from '@/routes';
import type { Appearance } from '@/types';

const pagina = usePage();
const usuario = computed(() => pagina.props.auth?.usuario ?? null);
const puedeSesiones = usePuede('seguridad.sesion.ver_propias');
const { appearance, updateAppearance } = useAppearance();

function salir(): void {
    router.flushAll();
}

function cambiarTema(v: unknown): void {
    updateAppearance(v as Appearance);
}
</script>

<template>
    <DropdownMenu v-if="usuario">
        <DropdownMenuTrigger
            class="flex size-8 items-center justify-center rounded-full bg-primary text-xs font-semibold text-primary-foreground ring-offset-2 ring-offset-background transition-shadow duration-(--dur-instant) hover:ring-2 hover:ring-primary/40"
            :aria-label="`Menú de ${usuario.name}`"
        >
            {{ iniciales(usuario.name) }}
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end" class="w-64">
            <DropdownMenuLabel class="font-normal">
                <span class="block truncate font-semibold">{{ usuario.name }}</span>
                <span class="block truncate text-xs text-muted-foreground">{{ usuario.email }}</span>
            </DropdownMenuLabel>
            <DropdownMenuSeparator />
            <DropdownMenuGroup>
                <DropdownMenuItem v-if="puedeSesiones" as-child>
                    <Link href="/cuenta/sesiones" class="w-full">
                        <MonitorSmartphone class="size-4" aria-hidden="true" />
                        Mis sesiones
                    </Link>
                </DropdownMenuItem>
                <DropdownMenuItem as-child>
                    <Link href="/settings/profile" class="w-full">
                        <Settings class="size-4" aria-hidden="true" />
                        Ajustes de la cuenta
                    </Link>
                </DropdownMenuItem>
            </DropdownMenuGroup>
            <DropdownMenuSeparator />
            <DropdownMenuLabel class="text-meta text-muted-foreground">Tema</DropdownMenuLabel>
            <DropdownMenuRadioGroup :model-value="appearance" @update:model-value="cambiarTema">
                <DropdownMenuRadioItem value="light"><Sun class="size-4" aria-hidden="true" />Claro</DropdownMenuRadioItem>
                <DropdownMenuRadioItem value="dark"><Moon class="size-4" aria-hidden="true" />Oscuro</DropdownMenuRadioItem>
                <DropdownMenuRadioItem value="system">
                    <Monitor class="size-4" aria-hidden="true" />Según el sistema
                </DropdownMenuRadioItem>
            </DropdownMenuRadioGroup>
            <DropdownMenuSeparator />
            <DropdownMenuItem as-child>
                <Link :href="logout()" as="button" class="w-full" data-test="logout-button" @click="salir">
                    <LogOut class="size-4" aria-hidden="true" />
                    Cerrar sesión
                </Link>
            </DropdownMenuItem>
        </DropdownMenuContent>
    </DropdownMenu>
</template>
