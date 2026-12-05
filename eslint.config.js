import js from '@eslint/js';
import pluginVue from 'eslint-plugin-vue';
import globals from 'globals';

// Flat config for the Vue 3 SPA (resources/src). Legacy POS code ported from
// the Vue 2 app is held to warnings only, so `npm run lint` stays green while
// it is cleaned up piece by piece; new code gets the full rule set.
export default [
    {
        ignores: [
            'public/**',
            'vendor/**',
            'node_modules/**',
            'storage/**',
            'bootstrap/**',
            'resources/js/**',
            'resources/views/**',
            'test-results/**',
            'playwright-report/**',
        ],
    },
    js.configs.recommended,
    ...pluginVue.configs['flat/essential'],
    {
        files: ['**/*.{js,mjs,vue}'],
        languageOptions: {
            ecmaVersion: 'latest',
            sourceType: 'module',
            globals: { ...globals.browser, ...globals.node },
        },
        rules: {
            'no-unused-vars': ['warn', { args: 'none', ignoreRestSiblings: true, caughtErrors: 'none' }],
            'no-empty': ['warn', { allowEmptyCatch: true }],
            'vue/multi-word-component-names': 'off',
            'vue/no-v-html': 'off',
            // Objects passed down as props are edited in place by design here
            // (form/line editors); $set/$delete come from the POS compat shim.
            'vue/no-mutating-props': 'warn',
            'vue/no-deprecated-delete-set': 'warn',
            'no-useless-assignment': 'warn',
            'no-irregular-whitespace': ['error', { skipStrings: true, skipRegExps: true, skipTemplates: true }],
        },
    },
    {
        // Ported Vue 2 POS screens and the bootstrap-vue compatibility layer.
        files: ['resources/src/pos-compat/**', 'resources/src/pages/pos/**'],
        rules: Object.fromEntries(
            [
                'no-unused-vars', 'no-undef', 'no-empty', 'no-prototype-builtins', 'no-useless-escape',
                'no-case-declarations', 'no-fallthrough', 'no-cond-assign', 'no-redeclare', 'no-dupe-keys',
                'no-self-assign', 'no-unsafe-finally', 'no-async-promise-executor', 'no-useless-catch',
                'vue/no-mutating-props', 'vue/no-side-effects-in-computed-properties', 'vue/return-in-computed-property',
                'vue/no-unused-components', 'vue/no-unused-vars', 'vue/require-v-for-key', 'vue/valid-v-for',
                'vue/no-use-v-if-with-v-for', 'vue/no-dupe-keys', 'vue/no-async-in-computed-properties',
                'vue/no-reserved-component-names', 'vue/valid-v-slot', 'vue/no-deprecated-v-on-native-modifier',
                'vue/no-deprecated-filter', 'vue/no-deprecated-dollar-listeners-api', 'vue/no-deprecated-slot-attribute',
                'vue/no-deprecated-destroyed-lifecycle', 'vue/no-deprecated-v-bind-sync', 'vue/no-ref-as-operand',
                'vue/no-v-text-v-html-on-component', 'vue/no-dupe-v-else-if', 'vue/no-export-in-script-setup',
                'vue/valid-v-model', 'vue/no-deprecated-model-definition', 'vue/no-deprecated-v-is', 'vue/no-reserved-keys',
            ].map((r) => [r, 'warn']),
        ),
    },
    {
        files: ['tests/e2e/**', 'playwright.config.js', '*.config.js'],
        languageOptions: { globals: { ...globals.node } },
    },
];
