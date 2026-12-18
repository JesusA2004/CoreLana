<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { LockKeyhole, Mail } from '@lucide/vue';
import { ref, useTemplateRef } from 'vue';
import BotonAcceso from '@/components/acceso/BotonAcceso.vue';
import CampoAcceso from '@/components/acceso/CampoAcceso.vue';
import { useFormularioAcceso } from '@/composables/useFormularioAcceso';
import { LIMITES, validarConfirmacion, validarContrasena } from '@/lib/acceso';
import { login } from '@/routes';

defineOptions({
    layout: {
        title: 'Crea tu contraseña nueva',
        description: 'Usa al menos 8 caracteres.',
        lado: 'derecha',
        titular: 'Una contraseña nueva, el mismo control.',
    },
});

const props = defineProps<{
    token: string;
    email: string;
    passwordRules: string;
}>();

const formulario = useFormularioAcceso({
    ruta: '/reset-password',
    datos: { token: props.token, email: props.email, password: '', password_confirmation: '' },
    validadores: {
        password: (d) => validarContrasena(d.password),
        password_confirmation: (d) => validarConfirmacion(d.password, d.password_confirmation),
    },
    etiquetas: { email: 'correo electrónico', password: 'contraseña nueva', password_confirmation: 'confirmación' },
    orden: ['password', 'password_confirmation'],
});
const { datos, errores, enviando, aviso, bloqueo } = formulario;
const confirmacionValida = formulario.esValido('password_confirmation');
const campoContrasena = useTemplateRef('campoContrasena');
const campoConfirmacion = useTemplateRef('campoConfirmacion');
const exito = ref(false);
const sacudir = ref(false);

async function guardar(): Promise<void> {
    const r = await formulario.enviar();

    if (r !== null) {
        exito.value = true;
        window.setTimeout(() => router.visit(login(), { replace: true }), 700);

        return;
    }

    if (formulario.primerError.value === 'password_confirmation') {
        campoConfirmacion.value?.focus();
    } else {
        campoContrasena.value?.focus();
    }

    sacudir.value = false;
    requestAnimationFrame(() => (sacudir.value = true));
}
</script>

<template>
    <Head title="Restablecer contraseña" />

    <form class="flex flex-col gap-5" :class="sacudir && 'sacudir'" novalidate @submit.prevent="guardar" @animationend.self="sacudir = false">
        <CampoAcceso v-model="datos.email" etiqueta="Correo electrónico" nombre="email" tipo="email" :icono="Mail" autocompletar="email" solo-lectura :error="errores.email" />
        <CampoAcceso
            ref="campoContrasena"
            v-model="datos.password"
            etiqueta="Contraseña nueva"
            nombre="password"
            tipo="password"
            :icono="LockKeyhole"
            autocompletar="new-password"
            :maximo="LIMITES.contrasenaMax"
            enfocar
            :reglas="passwordRules"
            :error="errores.password"
            @blur="formulario.alSalir('password')"
            @update:model-value="formulario.alEscribir('password')"
        />
        <CampoAcceso
            ref="campoConfirmacion"
            v-model="datos.password_confirmation"
            etiqueta="Confirma la contraseña"
            nombre="password_confirmation"
            tipo="password"
            :icono="LockKeyhole"
            autocompletar="new-password"
            :maximo="LIMITES.contrasenaMax"
            :error="errores.password_confirmation"
            :valido="confirmacionValida"
            @blur="formulario.alSalir('password_confirmation')"
            @update:model-value="formulario.alEscribir('password_confirmation')"
        />
        <div class="flex flex-col gap-3 pt-2">
            <BotonAcceso :procesando="enviando" :exito="exito" :bloqueado="bloqueo.activo.value" texto-procesando="Guardando…" data-test="reset-password-button">
                Guardar contraseña
                <template #bloqueado>Espera {{ bloqueo.texto.value }}</template>
            </BotonAcceso>
            <Transition name="desvanecer">
                <p v-if="aviso" class="text-center text-sm text-(--acceso-error)" role="alert">{{ aviso }}</p>
            </Transition>
        </div>
    </form>
</template>
