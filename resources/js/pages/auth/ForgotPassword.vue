<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowLeft, Mail, MailCheck } from '@lucide/vue';
import { ref, useTemplateRef } from 'vue';
import BotonAcceso from '@/components/acceso/BotonAcceso.vue';
import CampoAcceso from '@/components/acceso/CampoAcceso.vue';
import CampoTrampa from '@/components/acceso/CampoTrampa.vue';
import { useFormularioAcceso } from '@/composables/useFormularioAcceso';
import { LIMITES, validarCorreo } from '@/lib/acceso';
import { login } from '@/routes';

defineOptions({
    layout: {
        title: 'Recupera tu acceso',
        description: 'Te enviaremos un enlace a tu correo para crear una contraseña nueva.',
        lado: 'derecha',
        titular: 'Tu acceso, de vuelta en minutos.',
    },
});

const props = defineProps<{ status?: string }>();

const formulario = useFormularioAcceso({
    ruta: '/forgot-password',
    datos: { email: '' },
    validadores: { email: (d) => validarCorreo(d.email) },
    etiquetas: { email: 'correo electrónico' },
    orden: ['email'],
});
const { datos, errores, trampa, enviando, aviso, bloqueo } = formulario;
const correoValido = formulario.esValido('email');
const campoCorreo = useTemplateRef('campoCorreo');
const enviado = ref(Boolean(props.status));
const sacudir = ref(false);

async function enviar(): Promise<void> {
    const r = await formulario.enviar();

    if (r !== null) {
        enviado.value = true;

        return;
    }

    campoCorreo.value?.focus();
    sacudir.value = false;
    requestAnimationFrame(() => (sacudir.value = true));
}
</script>

<template>
    <Head title="Recuperar contraseña" />

    <Transition name="desvanecer" mode="out-in">
        <div v-if="enviado" key="enviado" data-escalonar class="space-y-6">
            <div class="flex items-start gap-3 rounded-xl border border-(--acceso-exito)/30 bg-(--acceso-exito)/10 p-4" role="status">
                <MailCheck class="mt-0.5 size-5 shrink-0 text-(--acceso-exito)" aria-hidden="true" />
                <p class="text-sm leading-relaxed">
                    Si <strong v-if="datos.email">{{ datos.email }}</strong><template v-else>el correo</template> está registrado, te enviamos el
                    enlace. Revisa también la carpeta de correo no deseado.
                </p>
            </div>
            <Link :href="login()" class="inline-flex items-center gap-2 text-sm font-medium text-(--acceso-acento)">
                <ArrowLeft class="size-4" aria-hidden="true" />
                Volver a iniciar sesión
            </Link>
        </div>

        <form v-else key="formulario" class="flex flex-col gap-5" :class="sacudir && 'sacudir'" novalidate @submit.prevent="enviar" @animationend.self="sacudir = false">
            <CampoAcceso
                ref="campoCorreo"
                v-model="datos.email"
                etiqueta="Correo electrónico"
                nombre="email"
                tipo="email"
                :icono="Mail"
                autocompletar="email"
                :maximo="LIMITES.correoMax"
                enfocar
                :error="errores.email"
                :valido="correoValido"
                @blur="formulario.alSalir('email')"
                @update:model-value="formulario.alEscribir('email')"
            />
            <CampoTrampa v-model="trampa" />
            <div class="flex flex-col gap-3 pt-2">
                <BotonAcceso :procesando="enviando" :bloqueado="bloqueo.activo.value" texto-procesando="Enviando…" data-test="email-password-reset-link-button">
                    Enviar enlace
                    <template #bloqueado>Espera {{ bloqueo.texto.value }}</template>
                </BotonAcceso>
                <Transition name="desvanecer">
                    <p v-if="aviso" class="text-center text-sm text-(--acceso-error)" role="alert">{{ aviso }}</p>
                </Transition>
            </div>
            <Link :href="login()" class="inline-flex items-center gap-2 self-start text-sm font-medium text-(--acceso-acento)">
                <ArrowLeft class="size-4" aria-hidden="true" />
                Volver a iniciar sesión
            </Link>
        </form>
    </Transition>
</template>
