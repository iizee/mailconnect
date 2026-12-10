import { fileURLToPath, URL } from 'node:url';
import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';

export default defineConfig(({ mode }) => ({
    build: {
        assetsInlineLimit: (file) => file.endsWith('.woff2') ? true : undefined,
    },
    plugins: [
        laravel({
            input: mode === 'mcp'
                ? ['resources/css/app.css', 'resources/js/mcp-ui/main.tsx']
                : ['resources/css/app.css', 'resources/js/auth-submit.ts'],
            buildDirectory: mode === 'mcp' ? 'build-mcp' : 'build',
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
}));
