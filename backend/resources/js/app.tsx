import '../css/app.css';
import '../css/data-saver.css';

import { createInertiaApp } from '@inertiajs/react';
import { resolvePageComponent } from 'laravel-vite-plugin/inertia-helpers';
import { createRoot } from 'react-dom/client';
import { route as routeFn } from 'ziggy-js';
import { initializeTheme } from './hooks/use-appearance';
import { watchDataSaver } from './lib/data-saver';
import { activateLocale, initialLocale } from './lib/i18n';
import { watchPageFocus } from './lib/page-focus';
import { setBasePath } from './lib/site';

declare global {
    const route: typeof routeFn;
}

const appName = import.meta.env.VITE_APP_NAME || 'ContactFoot';

// Site folder on the host ("" at the domain root, "/ContactFoot" in a subfolder), used by appUrl() / pagePath().
// Set first, before any page or layout module is loaded: some build their link lists when imported.
const initialPage = JSON.parse(document.getElementById('app')?.dataset.page ?? '{}') as { props?: { basePath?: string; dataSaver?: unknown } };
setBasePath(initialPage.props?.basePath);
// Data saver (decisions.md 2026-12-30): animations off on <html> while it is on, from the first page.
watchDataSaver(initialPage.props?.dataSaver);

// Load the page language (only its file + fallbacks) before the first render, so no raw keys flash.
await activateLocale(initialLocale());

createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    resolve: (name) => resolvePageComponent(`./pages/${name}.tsx`, import.meta.glob('./pages/**/*.tsx')),
    setup({ el, App, props }) {
        const root = createRoot(el);

        root.render(<App {...props} />);
    },
    progress: {
        color: '#ffc531',
    },
});

// Keyboard focus to the new page's main part after an Inertia page change (accessibility pass, lib/page-focus.ts).
watchPageFocus();

// This will set light / dark mode on load...
initializeTheme();
