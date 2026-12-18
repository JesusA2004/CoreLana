<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { LockKeyhole, Mail } from '@lucide/vue';
import { nextTick, ref, useTemplateRef } from 'vue';
import BotonAcceso from '@/components/acceso/BotonAcceso.vue';
import CampoAcceso from '@/components/acceso/CampoAcceso.vue';
import CampoTrampa from '@/components/acceso/CampoTrampa.vue';
import { entrarALaApp } from '@/composables/useAcceso';
import { useFormularioAcceso } from '@/composables/useFormularioAcceso';
import { LIMITES, validarContrasena, validarCorreo } from '@/lib/acceso';
import { request } from '@/routes/password';

defineOptions({
    layout: {
        title: 'Inicia sesión',
        lado: 'izquierda',
        titular: 'Cada peso, en su lugar.',
    },
});

defineProps<{
    status?: string;
    canResetPassword: boolean;
}>();

const formulario = useFormularioAcceso({
    ruta: '/login',
    datos: { email: '', password: '', remember: false },
    validadores: {
        email: (d) => validarCorreo(d.email),
        password: (d) => validarContrasena(d.password),
    },
    etiquetas: { email: 'correo electrónico', password: 'contraseña' },
    orden: ['email', 'password'],
});
const { datos, errores, trampa, enviando, aviso, bloqueo } = formulario;
const correoValido = formulario.esValido('email');

const campoCorreo = useTemplateRef('campoCorreo');
const campoContrasena = useTemplateRef('campoContrasena');
const sacudir = ref(false);
const exito = ref(false);

function agitar(): void {
    sacudir.value = false;
    requestAnimationFrame(() => (sacudir.value = true));
}

async function entrar(): Promise<void> {
    const r = await formulario.enviar();

    if (r !== null) {
        exito.value = true;
        entrarALaApp('/inicio');

        return;
    }

    // Credenciales rechazadas: un solo mensaje genérico (no revela si el correo existe).
    if (errores.email && !validarCorreo(datos.email) && !bloqueo.activo.value) {
        delete errores.email;
        formulario.general.value = 'Correo o contraseña incorrectos. Revisa e intenta de nuevo.';
        datos.password = '';
        await nextTick();
        campoContrasena.value?.focus();
    } else if (formulario.primerError.value === 'email') {
        campoCorreo.value?.focus();
    } else if (formulario.primerError.value === 'password') {
        campoContrasena.value?.focus();
    }

    agitar();
}
</script>

<template>
    <Head title="Iniciar sesión" />

    <p
        v-if="status"
        class="mb-6 rounded-lg border border-(--acceso-exito)/30 bg-(--acceso-exito)/10 px-3 py-2 text-sm text-(--acceso-exito)"
        role="status"
    >
        {{ status }}
    </p>

    <form class="flex flex-col gap-5" :class="sacudir && 'sacudir'" novalidate @submit.prevent="entrar" @animationend.self="sacudir = false">
        <CampoAcceso
            ref="campoCorreo"
            v-model="datos.email"
            etiqueta="Correo electrónico"
            nombre="email"
            tipo="email"
            :icono="Mail"
            autocompletar="username"
            :maximo="LIMITES.correoMax"
            enfocar
            :error="errores.email"
            :valido="correoValido"
            @blur="formulario.alSalir('email')"
            @update:model-value="formulario.alEscribir('email')"
        />

        <CampoAcceso
            ref="campoContrasena"
            v-model="datos.password"
            etiqueta="Contraseña"
            nombre="password"
            tipo="password"
            :icono="LockKeyhole"
            autocompletar="current-password"
            :maximo="LIMITES.contrasenaMax"
            :error="errores.password"
            @blur="formulario.alSalir('password')"
            @update:model-value="formulario.alEscribir('password')"
        />

        <CampoTrampa v-model="trampa" />

        <div class="flex items-center justify-between gap-3 text-sm">
            <label class="flex cursor-pointer items-center gap-2.5 select-none">
                <input v-model="datos.remember" type="checkbox" name="remember" class="peer sr-only" />
                <span class="caja" aria-hidden="true" />
                <span class="text-(--acceso-tenue) peer-checked:text-(--acceso-texto)">Mantener mi sesión</span>
            </label>
            <Link v-if="canResetPassword" :href="request()" class="enlace font-medium text-(--acceso-acento)">¿Olvidaste tu contraseña?</Link>
        </div>

        <div class="flex flex-col gap-3 pt-2">
            <BotonAcceso :procesando="enviando" :exito="exito" :bloqueado="bloqueo.activo.value" data-test="login-button">
                Entrar
                <template #bloqueado>Espera {{ bloqueo.texto.value }}</template>
            </BotonAcceso>
            <Transition name="desvanecer">
                <p v-if="aviso" class="text-center text-sm text-(--acceso-error)" role="alert">{{ aviso }}</p>
            </Transition>
        </div>
    </form>
</template>

<style scoped>
.caja {
    position: relative;
    width: 18px;
    height: 18px;
    border-radius: 5px;
    border: 1.5px solid var(--acceso-borde-fuerte);
    transition:
        background-color var(--dur-rapida) var(--ease-estandar),
        border-color var(--dur-rapida) var(--ease-estandar);
}
.caja::after {
    content: '';
    position: absolute;
    left: 5px;
    top: 1.5px;
    width: 5px;
    height: 10px;
    border: solid var(--acceso-boton-texto);
    border-width: 0 2px 2px 0;
    transform: rotate(45deg) scale(0);
    transition: transform var(--dur-media) cubic-bezier(0.34, 1.56, 0.64, 1);
}
.peer:checked + .caja {
    background: var(--acceso-boton);
    border-color: var(--acceso-boton);
}
.peer:checked + .caja::after {
    transform: rotate(45deg) scale(1);
}
.peer:focus-visible + .caja {
    outline: 2px solid var(--acceso-acento);
    outline-offset: 2px;
}
.enlace {
    background: linear-gradient(currentColor, currentColor) 0 100% / 0 1px no-repeat;
    transition: background-size var(--dur-lenta) var(--ease-salida);
}
.enlace:hover,
.enlace:focus-visible {
    background-size: 100% 1px;
}
</style>
