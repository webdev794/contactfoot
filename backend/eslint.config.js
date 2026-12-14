import js from '@eslint/js';
import prettier from 'eslint-config-prettier';
import react from 'eslint-plugin-react';
import reactHooks from 'eslint-plugin-react-hooks';
import globals from 'globals';
import typescript from 'typescript-eslint';

/** @type {import('eslint').Linter.Config[]} */
export default [
    js.configs.recommended,
    ...typescript.configs.recommended,
    {
        ...react.configs.flat.recommended,
        ...react.configs.flat['jsx-runtime'], // Required for React 17+
        languageOptions: {
            globals: {
                ...globals.browser,
            },
        },
        rules: {
            'react/react-in-jsx-scope': 'off',
            'react/prop-types': 'off',
            'react/no-unescaped-entities': 'off',
        },
        settings: {
            react: {
                version: 'detect',
            },
        },
    },
    {
        plugins: {
            'react-hooks': reactHooks,
        },
        rules: {
            'react-hooks/rules-of-hooks': 'error',
            'react-hooks/exhaustive-deps': 'warn',
        },
    },
    {
        // The site can run in a subfolder (https://host/ContactFoot/): internal links and request URLs must
        // go through appUrl('/path') / pagePath(id) from '@/lib/site' or Ziggy's route('name'), never "/path".
        files: ['resources/js/**/*.{ts,tsx,js,jsx}'],
        rules: {
            'no-restricted-syntax': [
                'error',
                ...[
                    'JSXAttribute[name.name=/^(href|src|action)$/] > Literal[value=/^\\x2F(?!\\x2F)/]',
                    'JSXAttribute[name.name=/^(href|src|action)$/] > JSXExpressionContainer > Literal[value=/^\\x2F(?!\\x2F)/]',
                    'Property[key.name=/^(url|href|src|action)$/] > Literal[value=/^\\x2F(?!\\x2F)/]',
                    'CallExpression[callee.name=/^(fetch|getJson|postJson)$/] > Literal[value=/^\\x2F(?!\\x2F)/]',
                    'CallExpression[callee.property.name=/^(get|post|put|patch|delete|visit|reload|prefetch)$/] > Literal[value=/^\\x2F(?!\\x2F)/]',
                    'CallExpression[callee.name=/^(fetch|getJson|postJson)$/] > TemplateLiteral > TemplateElement:first-child[value.raw=/^\\x2F(?!\\x2F)/]',
                    'CallExpression[callee.property.name=/^(get|post|put|patch|delete|visit)$/] > TemplateLiteral > TemplateElement:first-child[value.raw=/^\\x2F(?!\\x2F)/]',
                ].map((selector) => ({
                    selector,
                    message: "Hard-coded root URL breaks the /ContactFoot/ subfolder install: use appUrl('/…') or pagePath() from '@/lib/site', or route('name').",
                })),
            ],
        },
    },
    {
        ignores: ['vendor', 'node_modules', 'public', 'bootstrap/ssr', 'tailwind.config.js'],
    },
    prettier, // Turn off all rules that might conflict with Prettier
];
