import { router } from '@inertiajs/react';

/**
 * Accessibility pass (decisions.md 2026-12-30): after Inertia opens ANOTHER page (a new address, not a filter or a
 * partial reload of the same page), the keyboard focus moves to the page's <main id="main"> (tabIndex -1, no ring), as
 * a full page load would start again from the top. Without it the focus stays on the clicked menu link, or falls back
 * to <body> when that link disappears, and a screen reader does not hear that the page changed. A page that already
 * put the focus inside its main part (an autofocus field) keeps it; a link to an anchor (#…) keeps the browser's jump.
 */
export function watchPageFocus(): void {
    let lastPath = window.location.pathname;
    router.on('navigate', (event) => {
        const path = new URL(event.detail.page.url, window.location.href).pathname;
        if (path === lastPath) return;
        lastPath = path;
        requestAnimationFrame(() => {
            if (window.location.hash) return;
            const main = document.getElementById('main');
            const active = document.activeElement;
            if (!main || (active && active !== document.body && main.contains(active))) return;
            main.focus({ preventScroll: true });
        });
    });
}
