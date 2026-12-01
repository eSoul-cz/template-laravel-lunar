import inertia from '@inertiajs/vite';
import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import tailwindcss from '@tailwindcss/vite';
import vue from '@vitejs/plugin-vue';
import laravel from 'laravel-vite-plugin';
import { globSync } from 'node:fs';
import path from 'path';
import { defineConfig, loadEnv } from 'vite';
// @esoul-slot vite-imports

export default defineConfig(({ mode }) => {
    const env = loadEnv(mode, process.cwd(), '');
    const parsedVitePort = Number(env.VITE_PORT);
    const vitePort = Number.isFinite(parsedVitePort) && parsedVitePort > 0 ? parsedVitePort : 5173;
    // The production image generates every file a Vite plugin would call PHP for (the Wayfinder files) in its PHP stage; its Node stage has no PHP.
    const phpArtifactsArePreGenerated = process.env.PHP_ARTIFACTS_PREGENERATED === 'true';
    // A Filament panel theme (`php artisan make:filament-theme`) is a Vite entry of its own; every one that exists is built.
    const filamentThemes = globSync('resources/css/filament/*/theme.css').sort();

    return {
        server: {
            host: '0.0.0.0',
            cors: true,
            strictPort: true,
            port: 5173,
            hmr: {
                host: 'localhost',
                protocol: 'ws',
                clientPort: vitePort,
            },
            watch: {
                ignored: ['**/storage/framework/views/**'],
            },
        },
        plugins: [
            laravel({
                input: ['resources/js/app.ts', ...filamentThemes],
                refresh: true,
            }),
            inertia(),
            tailwindcss(),
            // @esoul-slot vite-plugins
            vue({
                template: {
                    transformAssetUrls: {
                        base: null,
                        includeAbsolute: false,
                    },
                },
            }),
            phpArtifactsArePreGenerated ? null : wayfinder({ formVariants: true }),
        ],
        resolve: {
            alias: {
                '@': path.resolve(import.meta.dirname, './resources/js'),
            },
        },
    };
});
