import type { SharedData } from '@/types';
import { router, usePage } from '@inertiajs/react';
import { dataSaverOn, type ConnectionHint } from '@shared/dataSaver';
import { useCallback, useSyncExternalStore } from 'react';

/**
 * Data saver (decisions.md 2026-12-30): the account's choice comes from the shared `dataSaver` prop (null for guests =
 * automatic); "automatic" follows what the browser says about the connection (packages/shared/src/dataSaver.ts).
 */
type Connection = ConnectionHint & Partial<Pick<EventTarget, 'addEventListener' | 'removeEventListener'>>;

function connection(): Connection | null {
    if (typeof navigator === 'undefined') return null;
    return ((navigator as Navigator & { connection?: Connection }).connection ?? null) as Connection | null;
}

function subscribe(onChange: () => void): () => void {
    const c = connection();
    c?.addEventListener?.('change', onChange);
    return () => c?.removeEventListener?.('change', onChange);
}

/** The account's own choice ("auto" for guests). */
export function useDataSaverChoice(): string {
    const value = usePage<SharedData>().props.dataSaver;
    return typeof value === 'string' ? value : 'auto';
}

/** Is the data saver on now (the choice, and the connection for "automatic")? Follows connection changes. */
export function useDataSaver(): boolean {
    const choice = useDataSaverChoice();
    const snapshot = useCallback(() => dataSaverOn(choice, connection()), [choice]);
    return useSyncExternalStore(subscribe, snapshot, () => false);
}

/**
 * Puts the class "data-saver" on <html> while the data saver is on (css/data-saver.css stops the animations), from the
 * first page and after every visit (a choice saved on My passport or Settings applies at once) or connection change.
 */
export function watchDataSaver(initialChoice: unknown): void {
    let choice = typeof initialChoice === 'string' ? initialChoice : 'auto';
    const apply = () => document.documentElement.classList.toggle('data-saver', dataSaverOn(choice, connection()));
    const fromPage = (props: Record<string, unknown> | undefined) => {
        choice = typeof props?.dataSaver === 'string' ? props.dataSaver : 'auto';
        apply();
    };
    apply();
    router.on('navigate', (event) => fromPage(event.detail.page.props));
    router.on('success', (event) => fromPage(event.detail.page.props));
    subscribe(apply);
}
