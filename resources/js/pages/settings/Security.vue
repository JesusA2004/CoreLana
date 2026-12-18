<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import { Check, CircleCheck, KeyRound, Loader2, LockKeyhole, ShieldCheck } from '@lucide/vue';
import { computed, ref } from 'vue';
import SecurityController from '@/actions/App/Http/Controllers/Settings/SecurityController';
import CampoAjuste from '@/components/ajustes/CampoAjuste.vue';
import EncabezadoAjuste from '@/components/ajustes/EncabezadoAjuste.vue';
import { Button } from '@/components/ui/button';
import { evaluarContrasena, nivelContrasena } from '@/lib/reglasContrasena';

defineOptions({
    layout: { breadcrumbs: [{ title: 'Ajustes', href: '/settings/profile' }, { title: 'Contraseña', href: '/settings/security' }] },
});

const props = defineProps<{ passwordRules: string }>();

const nueva = ref('');
const confirmacion = ref('');
const requisitos = computed(() => evaluarContrasena(nueva.value, props.passwordRules));
const nivel = computed(() => nivelContrasena(requisitos.value, nueva.value));
const coinciden = computed(() => confirmacion.value.length > 0 && confirmacion.value === nueva.value);
const COLORES = ['bg-muted', 'bg-negativo', 'bg-pendiente', 'bg-chart-3', 'bg-positivo'];
const ETIQUETAS = ['', 'Muy débil', 'Débil', 'Casi lista', 'Segura'];

function limpiar(): void {
    nueva.value = '';
    confirmacion.value = '';
}
</script>

<template>
    <Head title="Contraseña" />

    <div class="space-y-6">
        <EncabezadoAjuste titulo="Cambiar contraseña" :icono="KeyRound" />

        <Form
            v-bind="SecurityController.update.form()"
            :options="{ preserveScroll: true }"
            reset-on-success
            :reset-on-error="['password', 'password_confirmation', 'current_password']"
            class="grid gap-6 md:grid-cols-[1fr_15rem]"
            v-slot="{ errors, processing, recentlySuccessful }"
            @success="limpiar"
        >
            <div class="space-y-5">
                <CampoAjuste
                    id="current_password"
                    nombre="current_password"
                    tipo="password"
                    etiqueta="Contraseña actual"
                    :icono="LockKeyhole"
                    autocompletar="current-password"
                    :error="errors.current_password"
                    requerido
                />
                <CampoAjuste
                    id="password"
                    v-model="nueva"
                    nombre="password"
                    tipo="password"
                    etiqueta="Nueva contraseña"
                    :icono="KeyRound"
                    autocompletar="new-password"
                    :reglas="passwordRules"
                    :error="errors.password"
                    describe="requisitos-contrasena"
                    requerido
                />
                <CampoAjuste
                    id="password_confirmation"
                    v-model="confirmacion"
                    nombre="password_confirmation"
                    tipo="password"
                    etiqueta="Repite la nueva contraseña"
                    :icono="ShieldCheck"
                    autocompletar="new-password"
                    :reglas="passwordRules"
                    :error="errors.password_confirmation"
                    requerido
                />

                <div class="flex items-center gap-3 pt-1">
                    <Button type="submit" :disabled="processing" class="min-w-40" data-test="update-password-button">
                        <Loader2 v-if="processing" class="size-4 animate-spin" aria-hidden="true" />
                        {{ processing ? 'Guardando…' : 'Actualizar contraseña' }}
                    </Button>
                    <Transition name="desvanecer">
                        <span v-if="recentlySuccessful" class="flex items-center gap-1.5 text-sm text-positivo" role="status">
                            <CircleCheck class="size-4" aria-hidden="true" />
                            Contraseña actualizada
                        </span>
                    </Transition>
                </div>
            </div>

            <aside id="requisitos-contrasena" class="space-y-4 self-start rounded-lg border bg-muted/30 p-4" aria-live="polite">
                <div class="space-y-2">
                    <div class="flex gap-1" aria-hidden="true">
                        <span
                            v-for="n in 4"
                            :key="n"
                            class="h-1.5 flex-1 origin-left rounded-full bg-muted transition-transform duration-(--dur-media) ease-(--ease-salida)"
                            :class="n <= nivel ? COLORES[nivel] : ''"
                            :style="{ transform: n <= nivel ? 'scaleX(1)' : 'scaleX(0.35)' }"
                        />
                    </div>
                    <p class="h-4 text-xs font-medium text-muted-foreground">{{ ETIQUETAS[nivel] }}</p>
                </div>
                <ul class="space-y-2 text-sm">
                    <li
                        v-for="r in requisitos"
                        :key="r.clave"
                        :class="['flex items-center gap-2 transition-colors duration-(--dur-rapida)', r.cumple ? 'text-foreground' : 'text-muted-foreground']"
                    >
                        <span
                            :class="[
                                'flex size-4 shrink-0 items-center justify-center rounded-full border transition-[background-color,border-color,transform] duration-(--dur-rapida)',
                                r.cumple ? 'scale-100 border-positivo bg-positivo text-white' : 'scale-90 border-input',
                            ]"
                        >
                            <Check v-if="r.cumple" class="size-3" :stroke-width="3" aria-hidden="true" />
                        </span>
                        {{ r.texto }}
                        <span class="sr-only">{{ r.cumple ? '(listo)' : '(pendiente)' }}</span>
                    </li>
                    <li
                        :class="['flex items-center gap-2 transition-colors duration-(--dur-rapida)', coinciden ? 'text-foreground' : 'text-muted-foreground']"
                    >
                        <span
                            :class="[
                                'flex size-4 shrink-0 items-center justify-center rounded-full border transition-[background-color,border-color,transform] duration-(--dur-rapida)',
                                coinciden ? 'scale-100 border-positivo bg-positivo text-white' : 'scale-90 border-input',
                            ]"
                        >
                            <Check v-if="coinciden" class="size-3" :stroke-width="3" aria-hidden="true" />
                        </span>
                        Las dos contraseñas coinciden
                    </li>
                </ul>
            </aside>
        </Form>
    </div>
</template>
