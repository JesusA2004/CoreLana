import { fileURLToPath } from 'node:url';
import vue from '@vitejs/plugin-vue';
import { defineConfig } from 'vitest/config';

// Pruebas de la UI (lógica pura y componentes en SSR). Separado de vite.config.ts para no
// reiniciar el servidor de desarrollo.
export default defineConfig({
    plugins: [vue()],
    resolve: {
        alias: { '@': fileURLToPath(new URL('./resources/js', import.meta.url)) },
    },
    test: {
        include: ['tests/js/**/*.test.ts'],
        environment: 'node',
    },
});
