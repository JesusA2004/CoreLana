<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { LockKeyhole } from '@lucide/vue';
import { ref, useTemplateRef } from 'vue';
import BotonAcceso from '@/components/acceso/BotonAcceso.vue';
import CampoAcceso from '@/components/acceso/CampoAcceso.vue';
import { useFormularioAcceso } from '@/composables/useFormularioAcceso';
import { LIMITES } from '@/lib/acceso';

defineOptions({
    layout: {
        title: 'Confirma que eres tú',
        description: 'Escribe tu contraseña para continuar.',
        lado: 'izquierda',
        titular: 'Confirma que eres tú.',
    },
});

const formulario = useFormularioAcceso({
    ruta: '/user/confirm-password',
    datos: { password: '' },
    validadores: { password: (d) => (d.password === '' ? 'Escribe tu contraseña.' : null) },
    etiquetas: { password: 'contraseña' },
    orden: ['password'],
});
const { datos, errores, enviando, aviso, bloqueo } = formulario;
const campo = useTemplateRef('campo');
const exito = ref(false);
const sacudir = ref(false);

async function confirmar(): Promise<void> {
    const r = await formulario.enviar();

    if (r !== null) {
        exito.value = true;
        // Regresa a la sección que pidió la confirmación.
        if (window.history.length > 1) {
            window.history.back();
        } else {
            window.location.assign('/inicio');
        }

        return;
    }

    datos.password = '';
    campo.value?.focus();
    sacudir.value = false;
    requestAnimationFrame(() => (sacudir.value = true));
}
</script>

<template>
    <Head title="Confirmar contraseña" />

    <form class="flex flex-col gap-5" :class="sacudir && 'sacudir'" novalidate @submit.prevent="confirmar" @animationend.self="sacudir = false">
        <CampoAcceso
            ref="campo"
            v-model="datos.password"
            etiqueta="Contraseña"
            nombre="password"
            tipo="password"
            :icono="LockKeyhole"
            autocompletar="current-password"
            :maximo="LIMITES.contrasenaMax"
            enfocar
            :error="errores.password"
            @blur="formulario.alSalir('password')"
            @update:model-value="formulario.alEscribir('password')"
        />
        <div class="flex flex-col gap-3 pt-2">
            <BotonAcceso :procesando="enviando" :exito="exito" :bloqueado="bloqueo.activo.value" data-test="confirm-password-button">
                Confirmar
                <template #bloqueado>Espera {{ bloqueo.texto.value }}</template>
            </BotonAcceso>
            <Transition name="desvanecer">
                <p v-if="aviso" class="text-center text-sm text-(--acceso-error)" role="alert">{{ aviso }}</p>
            </Transition>
        </div>
    </form>
</template>
