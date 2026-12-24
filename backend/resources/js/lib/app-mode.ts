import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/react';

/**
 * Website app mode (decisions.md 2026-12-24): true when the page is shown inside the phone app (the WebView's
 * User-Agent carries "ContactfootApp/1", remembered for the session; App\Services\AppMode). The app has its own tabs,
 * menu, language picker and bell, so the layouts hide the website's header, footer and floating buttons.
 */
export function useAppMode(): boolean {
    return usePage<SharedData>().props.appMode === true;
}
