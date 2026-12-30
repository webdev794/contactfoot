import tailwindcss from '@tailwindcss/vite';
import react from '@vitejs/plugin-react';
import laravel from 'laravel-vite-plugin';
import fs from 'node:fs';
import path from 'node:path';
import { fileURLToPath } from 'node:url';
import { defineConfig, searchForWorkspaceRoot } from 'vite';
import { catalogTables, fallbackChain } from '../packages/shared/src/i18n/catalog.ts';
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

/**
 * Website translations (decisions.md 2026-12-30 "Offers board under 3 s on 3G"): packages/shared/src/i18n/locales/<lang>.json
 * stay the source files (scripts/i18n/build-locales.mjs; the phone app reads them whole), but the website gets each
 * language as ONE chunk holding [its own texts, English for the keys it lacks, French for the keys both lack]
 * (catalogTables), instead of the language + English + French in full. Runs in dev and build, before Vite's JSON
 * plugin; resources/js/lib/i18n.ts reads these arrays, so no other website code may import a locale file.
 */
function localeCatalogs() {
    const dir = path.resolve(sharedDir, 'i18n/locales').replace(/\\/g, '/') + '/';
    const read = (locale) => JSON.parse(fs.readFileSync(dir + locale + '.json', 'utf8'));
    return {
        name: 'contactfoot-locale-catalogs',
        enforce: 'pre',
        transform(code, id) {
            const file = id.split('?')[0].replace(/\\/g, '/');
            if (!file.startsWith(dir) || !/^[a-z]{2}\.json$/.test(file.slice(dir.length))) return null;
            const chain = fallbackChain(file.slice(dir.length, -5));
            chain.slice(1).forEach((other) => this.addWatchFile(dir + other + '.json'));
            return { code: JSON.stringify(catalogTables([JSON.parse(code), ...chain.slice(1).map(read)])), map: null };
        },
    };
}

export default defineConfig({
    plugins: [
        syncPagesForLaravel(),
        localeCatalogs(),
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
