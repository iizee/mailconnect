import { fileURLToPath, URL } from 'node:url';
import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';

export default defineConfig({
    build: {
        assetsInlineLimit: (file) => file.endsWith('.woff2') ? true : undefined,
    },
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/auth-submit.ts', 'resources/js/mcp-ui/main.tsx'],
            refresh: true,
        }),
        tailwindcss(),
        react(),
    ],
    resolve: {
        alias: {
            '@': fileURLToPath(new URL('./resources/js/mcp-ui', import.meta.url)),
        },
    },
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
