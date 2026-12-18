<script setup lang="ts">
/**
 * Campo trampa (honeypot) `sitio_web`: invisible para personas y lectores de pantalla,
 * fuera del orden de tabulación. Los bots que llenan todo lo delatan; el servidor lo valida.
 */
const modelo = defineModel<string>({ default: '' });
</script>

<template>
    <div class="trampa" aria-hidden="true">
        <label for="sitio_web">Sitio web</label>
        <input id="sitio_web" v-model="modelo" type="text" name="sitio_web" tabindex="-1" autocomplete="off" />
    </div>
</template>

<style scoped>
.trampa {
    position: absolute !important;
    left: -10000px;
    top: auto;
    width: 1px;
    height: 1px;
    overflow: hidden;
    opacity: 0;
    pointer-events: none;
}
</style>
