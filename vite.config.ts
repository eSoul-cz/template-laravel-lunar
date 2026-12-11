import inertia from '@inertiajs/vite';
import { wayfinder } from '@laravel/vite-plugin-wayfinder';
import vue from '@vitejs/plugin-vue';
import laravel from 'laravel-vite-plugin';
import { globSync } from 'node:fs';
import path from 'path';
import { defineConfig, loadEnv, type PluginOption } from 'vite';
// @esoul-slot vite-imports

export default defineConfig(async ({ mode }) => {
    const env = loadEnv(mode, process.cwd(), '');
    const parsedVitePort = Number(env.VITE_PORT);
    const vitePort = Number.isFinite(parsedVitePort) && parsedVitePort > 0 ? parsedVitePort : 5173;
    // The production image generates every file a Vite plugin would call PHP for (the Wayfinder files) in its PHP stage; its Node stage has no PHP.
    const phpArtifactsArePreGenerated = process.env.PHP_ARTIFACTS_PREGENERATED === 'true';
    // A Filament panel theme (`php artisan make:filament-theme`) is a Vite entry of its own; every one that exists is built.
    const filamentThemes = globSync('resources/css/filament/*/theme.css').sort();
    // The theme of a Filament panel is a Tailwind build of its own: the application's CSS is not Tailwind, so the plugin is loaded only when a theme exists
    // (the Filament layer installs the packages). The specifier is a variable because the package is not installed in a project without a panel.
    const tailwindPlugin = '@tailwindcss/vite';
    const filamentTailwind: PluginOption =
        filamentThemes.length > 0 ? ((await import(tailwindPlugin)) as { default: () => PluginOption }).default() : null;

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
            filamentTailwind,
            // @esoul-addon design-system
                        // A component of the design system has no effect of its own beyond its CSS import: marked side-effect free, the build drops the ones a page does not use
                        // when it imports from the entry point (`@/design-system`), together with the engine (reka-ui) and the CSS that only they bring.
                        {
                            name: 'design-system:side-effects',
                            config: () => ({
                                build: {
                                    rolldownOptions: {
                                        treeshake: {
                                            moduleSideEffects: (id: string) => !id.includes('/design-system/ui/') || /\.css(\?|$)/.test(id),
                                        },
                                    },
                                },
                            }),
                        },
                        // The CSS of the components is split by what pages use, in larger modules instead of one small file per component: the bundler puts every component a page uses into `design-system`
                        // (one JS and one CSS file, loaded after the global entry's CSS) and the components that need the menu engine (reka-ui and the libraries it brings) into `design-system-engine`,
                        // so a page that does not render the menu never loads the engine. A page that uses only a few components still loads the whole group: tune the groups as the pages grow
                        // (docs/design-system/README.md, "CSS"): an own widget built on reka-ui joins the engine group in its `test`, a heavy widget that only some pages use gets a group of its own.
                        {
                            name: 'design-system:chunks',
                            config: () => ({
                                build: {
                                    rolldownOptions: {
                                        output: {
                                            codeSplitting: {
                                                groups: [
                                                    {
                                                        name: 'design-system-engine',
                                                        test: /\/design-system\/ui\/AppMenu\/|\/node_modules\/(reka-ui|@floating-ui|@internationalized|@tanstack\/vue-virtual|@vueuse|aria-hidden|defu|ohash)\//,
                                                        priority: 2,
                                                        includeDependenciesRecursively: false,
                                                    },
                                                    { name: 'design-system', test: /\/design-system\/ui\//, priority: 1, includeDependenciesRecursively: false },
                                                ],
                                            },
                                        },
                                    },
                                },
                            }),
                        },
            // @esoul-addon-end design-system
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
