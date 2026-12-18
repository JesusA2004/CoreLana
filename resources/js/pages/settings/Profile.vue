<script setup lang="ts">
import { Form, Head, usePage } from '@inertiajs/vue3';
import { AtSign, CircleCheck, Loader2, UserRound } from '@lucide/vue';
import { computed } from 'vue';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import CampoAjuste from '@/components/ajustes/CampoAjuste.vue';
import EncabezadoAjuste from '@/components/ajustes/EncabezadoAjuste.vue';
import { Button } from '@/components/ui/button';

defineOptions({
    layout: { breadcrumbs: [{ title: 'Ajustes', href: '/settings/profile' }, { title: 'Perfil', href: '/settings/profile' }] },
});

defineProps<{ mustVerifyEmail?: boolean; status?: string | null }>();

const pagina = usePage();
const usuario = computed(() => pagina.props.auth?.usuario ?? null);
</script>

<template>
    <Head title="Perfil" />

    <div class="space-y-6">
        <EncabezadoAjuste titulo="Perfil" :icono="UserRound" />

        <Form
            v-bind="ProfileController.update.form()"
            :options="{ preserveScroll: true }"
            class="space-y-5"
            v-slot="{ errors, processing, recentlySuccessful }"
        >
            <CampoAjuste
                id="name"
                nombre="name"
                etiqueta="Nombre completo"
                :icono="UserRound"
                :valor-inicial="usuario?.name ?? ''"
                autocompletar="name"
                :maximo="255"
                :error="errors.name"
                requerido
            />

            <CampoAjuste
                id="email"
                nombre="email"
                tipo="email"
                etiqueta="Correo electrónico"
                :icono="AtSign"
                :valor-inicial="usuario?.email ?? ''"
                autocompletar="username"
                :maximo="255"
                :error="errors.email"
                requerido
            />

            <div class="flex items-center gap-3 pt-1">
                <Button type="submit" :disabled="processing" class="min-w-32" data-test="update-profile-button">
                    <Loader2 v-if="processing" class="size-4 animate-spin" aria-hidden="true" />
                    {{ processing ? 'Guardando…' : 'Guardar cambios' }}
                </Button>
                <Transition name="desvanecer">
                    <span v-if="recentlySuccessful" class="flex items-center gap-1.5 text-sm text-positivo" role="status">
                        <CircleCheck class="size-4" aria-hidden="true" />
                        Guardado
                    </span>
                </Transition>
            </div>
        </Form>
    </div>
</template>
