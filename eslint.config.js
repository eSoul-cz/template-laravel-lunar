import prettier from 'eslint-config-prettier';
import vue from 'eslint-plugin-vue';

import { defineConfigWithVueTs, vueTsConfigs } from '@vue/eslint-config-typescript';
// @esoul-addon design-system
import designSystem from './resources/js/design-system/lint/eslint-config.mjs';
// @esoul-addon-end design-system
// @esoul-slot eslint-imports

export default defineConfigWithVueTs(
    vue.configs['flat/essential'],
    vueTsConfigs.recommended,
    {
        // `.agents`, `.claude` and `.codex` hold the installed agent skills (eSoul skills installer), not project code.
        // `tmp/` is the tool cache (Pint, PHPStan, Prettier, ESLint); in CI the package manager's own files live there as well.
        // Generated code is not linted: actions|routes|wayfinder by Wayfinder.
        ignores: [
            '.agents/',
            '.claude/',
            '.codex/',
            'vendor',
            'node_modules',
            'public',
            'storage',
            'bootstrap/ssr',
            'tmp',
            'build',
            // @esoul-slot eslint-ignores
            'resources/js/actions/*',
            'resources/js/routes/*',
            'resources/js/wayfinder/*',
        ],
    },
    {
        files: ['resources/js/**/*.vue'],
        rules: {
            'vue/block-order': ['error', { order: ['script[setup]', 'template', 'style'] }],
            'vue/block-lang': ['error', { script: { lang: 'ts' } }],
            'vue/component-api-style': ['error', ['script-setup']],
            'vue/html-button-has-type': 'error',
            'vue/no-mutating-props': ['error', { shallowOnly: false }],
            'vue/multi-word-component-names': 'off',
        },
    },
    // @esoul-addon design-system
    // The design system's rules (rule prefix design-system/, the project's own): no inline styles, no <style> or :style outside the design system, no engine or component-file imports.
    designSystem,
    // The static Storybook build is output, not source.
    { ignores: ['storybook-static'] },
    // @esoul-addon-end design-system
    // @esoul-slot eslint-configs
    prettier,
);
