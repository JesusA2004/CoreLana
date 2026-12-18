<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import AdornoTemporada from '@/components/temporadas/AdornoTemporada.vue';
import {
    Sidebar,
    SidebarContent,
    SidebarFooter,
    SidebarGroup,
    SidebarGroupLabel,
    SidebarHeader,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarRail,
} from '@/components/ui/sidebar';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import { navegacionPermitida } from '@/lib/navegacion';

const pagina = usePage();
const grupos = computed(() =>
    navegacionPermitida(
        pagina.props.auth?.permisos ?? [],
        pagina.props.auth?.usuario?.es_superadministrador === true,
    ),
);
const { isCurrentOrParentUrl } = useCurrentUrl();

function activo(href: string): boolean {
    // "/caja" no debe quedar activo en "/caja/bovedas": coincidencia exacta salvo en créditos (ficha).
    return href === '/creditos' ? isCurrentOrParentUrl(href) : pagina.url.split('?')[0] === href;
}
</script>

<template>
    <Sidebar collapsible="icon" class="border-r-0">
        <SidebarHeader class="h-(--altura-topbar) justify-center">
            <Link href="/inicio" class="flex items-center gap-2.5 px-1.5" aria-label="CoreLana, inicio">
                <span
                    class="relative isolate flex size-8 shrink-0 items-center justify-center rounded-md bg-sidebar-accent text-sidebar-primary ring-1 ring-sidebar-border"
                >
                    <AppLogoIcon class="size-6" />
                    <AdornoTemporada posicion="marca" />
                </span>
                <span class="grid leading-tight group-data-[collapsible=icon]:hidden">
                    <span class="text-sm font-semibold tracking-tight text-sidebar-foreground">CoreLana</span>
                    <span class="text-[11px] text-sidebar-muted">Core financiero</span>
                </span>
            </Link>
        </SidebarHeader>

        <SidebarContent class="gap-0 pt-2">
            <SidebarGroup v-for="g in grupos" :key="g.titulo" class="py-1.5">
                <SidebarGroupLabel class="text-meta text-sidebar-muted">{{ g.titulo }}</SidebarGroupLabel>
                <SidebarMenu>
                    <SidebarMenuItem v-for="e in g.entradas" :key="e.href">
                        <SidebarMenuButton
                            as-child
                            :is-active="activo(e.href)"
                            :tooltip="e.titulo"
                            class="relative h-9 text-sidebar-foreground/90 data-[active=true]:bg-sidebar-accent data-[active=true]:text-sidebar-primary data-[active=true]:before:absolute data-[active=true]:before:inset-y-1.5 data-[active=true]:before:left-0 data-[active=true]:before:w-[3px] data-[active=true]:before:rounded-full data-[active=true]:before:bg-sidebar-primary"
                        >
                            <Link :href="e.href" prefetch>
                                <component :is="e.icono" class="size-[18px]" :stroke-width="1.75" aria-hidden="true" />
                                <span>{{ e.titulo }}</span>
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarGroup>
        </SidebarContent>

        <SidebarFooter class="group-data-[collapsible=icon]:hidden">
            <p class="px-2 pb-1 text-[11px] text-sidebar-muted">
                <kbd class="clave rounded-sm border border-sidebar-border px-1">Ctrl</kbd>
                <kbd class="clave ml-0.5 rounded-sm border border-sidebar-border px-1">K</kbd>
                buscar o ir a…
            </p>
        </SidebarFooter>
        <SidebarRail />
    </Sidebar>
</template>
