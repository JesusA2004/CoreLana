<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import { dashboard, login } from '@/routes';
</script>

<template>
    <!-- Portada provisional. La landing comercial definitiva se construye en la fase de UI. -->
    <Head title="Core financiero" />
    <div
        class="flex min-h-screen flex-col bg-background text-foreground"
    >
        <header class="mx-auto flex w-full max-w-6xl items-center justify-between px-6 py-5">
            <div class="flex items-center gap-2.5">
                <AppLogoIcon class="size-8 text-primary" />
                <span class="text-lg font-semibold tracking-tight">CoreLana</span>
            </div>
            <nav>
                <Link
                    v-if="$page.props.auth.user"
                    :href="dashboard()"
                    class="rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground"
                >
                    Ir al panel
                </Link>
                <Link
                    v-else
                    :href="login()"
                    class="rounded-md bg-primary px-4 py-2 text-sm font-medium text-primary-foreground"
                >
                    Iniciar sesión
                </Link>
            </nav>
        </header>
        <main class="mx-auto flex w-full max-w-6xl flex-1 flex-col justify-center px-6 pb-24">
            <p class="text-sm font-medium tracking-wide text-muted-foreground uppercase">
                Core financiero multiempresa
            </p>
            <h1 class="mt-3 max-w-3xl text-4xl font-semibold tracking-tight text-balance sm:text-5xl">
                Originación, cartera, caja, cobranza y contabilidad en un solo núcleo.
            </h1>
        </main>
    </div>
</template>
