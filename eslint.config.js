import js from '@eslint/js';
import reactHooks from 'eslint-plugin-react-hooks';
import globals from 'globals';

export default [
    { ignores: ['public/build', 'node_modules', 'vendor', 'storage'] },
    js.configs.recommended,
    {
        files: ['**/*.{js,jsx}'],
        languageOptions: {
            ecmaVersion: 2022,
            globals: { ...globals.browser, ...globals.node, ...globals.vitest },
            parserOptions: { ecmaFeatures: { jsx: true }, sourceType: 'module' },
        },
        plugins: { 'react-hooks': reactHooks },
        rules: {
            ...reactHooks.configs.recommended.rules,
            'no-unused-vars': ['warn', { varsIgnorePattern: '^[A-Z_]' }],
            'react-hooks/set-state-in-effect': 'warn',
            'react-hooks/purity': 'warn',
        },
    },
];
