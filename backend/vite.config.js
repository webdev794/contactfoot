import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { defineConfig, searchForWorkspaceRoot } from 'vite';
import { PAGES } from '../packages/shared/src/nav.ts';

const here = path.dirname(fileURLToPath(import.meta.url));
const sharedDir = path.resolve(here, '../packages/shared/src');

/**
 * Writes routes/pages.json from packages/shared/src/nav.ts so Laravel (which cannot read TypeScript,
 * and only ships backend/ to the host) registers one route per page. Runs on dev and build.
 */
function syncPagesForLaravel() {
    return {
        name: 'contactfoot-sync-pages',
        buildStart() {
            const file = path.resolve(here, 'routes/pages.json');
            const json = JSON.stringify(PAGES, null, 4) + '\n';
            const current = fs.existsSync(file) ? fs.readFileSync(file, 'utf8') : '';
            if (current !== json) fs.writeFileSync(file, json);
        },
    };
}

export default defineConfig({
    plugins: [
        syncPagesForLaravel(),
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.tsx'],
            ssr: 'resources/js/ssr.jsx',
            refresh: true,
        }),
        react(),
        tailwindcss(),
    ],
    esbuild: {
        jsx: 'automatic',
    },
    resolve: {
        alias: {
            '@shared': sharedDir,
        },
    },
    server: {
        fs: {
            // packages/shared lives outside backend/
            allow: [searchForWorkspaceRoot(here), sharedDir],
        },
    },
    build: {
        // allows top-level await (translations are loaded before the first render)
        target: 'es2022',
    },
});
