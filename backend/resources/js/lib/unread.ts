import { getJson } from '@/lib/http';
import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/react';
import { useEffect, useSyncExternalStore } from 'react';

// Live unread numbers for the bell, the Home counter and the Messages page: unread notifications and unread
// conversations. Starts from the shared Inertia props (every page load) and is refreshed by polling
// messages.unread every 30 s while the tab is visible, and at once when the tab comes back. No websockets:
// the site runs on shared hosting.

export interface UnreadCounts {
    notifications: number;
    messages: number;
}

const POLL_MS = 30_000;
let counts: UnreadCounts = { notifications: 0, messages: 0 };
const listeners = new Set<() => void>();
let pollers = 0;
let timer: number | undefined;
let lastFetch = 0;
let seeded = false;

function emit(next: UnreadCounts) {
    if (next.notifications === counts.notifications && next.messages === counts.messages) return;
    counts = next;
    listeners.forEach((l) => l());
}

/** Sets the numbers (from page props, or after the bell marked notifications read). */
export function setUnread(next: Partial<UnreadCounts>) {
    emit({ ...counts, ...next });
}

async function refresh() {
    if (document.visibilityState !== 'visible') return;
    lastFetch = Date.now();
    try {
        emit(await getJson<UnreadCounts>(route('messages.unread')));
    } catch {
        /* offline or signed out: keep the last numbers */
    }
}

function onVisible() {
    // Back on the tab: refresh unless we just did.
    if (document.visibilityState === 'visible' && Date.now() - lastFetch > 5_000) void refresh();
}

function startPolling() {
    if (pollers++ > 0) return;
    lastFetch = Date.now(); // the page props are fresh
    timer = window.setInterval(() => void refresh(), POLL_MS);
    document.addEventListener('visibilitychange', onVisible);
    window.addEventListener('focus', onVisible);
}

function stopPolling() {
    if (--pollers > 0) return;
    window.clearInterval(timer);
    document.removeEventListener('visibilitychange', onVisible);
    window.removeEventListener('focus', onVisible);
}

const subscribe = (l: () => void) => {
    listeners.add(l);
    return () => listeners.delete(l);
};

/** Current unread numbers; signed-in pages using it keep them fresh by polling (one poller for the whole page). */
export function useUnread(): UnreadCounts {
    const { auth, notifications } = usePage<SharedData>().props;
    const signedIn = !!auth.user;
    if (!seeded) {
        // First render of the page: start from the props, so nothing flashes "0".
        seeded = true;
        counts = { notifications: notifications?.unread ?? 0, messages: notifications?.messages ?? 0 };
    }

    // Fresh numbers come with every Inertia visit.
    useEffect(() => {
        setUnread({ notifications: notifications?.unread ?? 0, messages: notifications?.messages ?? 0 });
    }, [notifications?.unread, notifications?.messages]);

    useEffect(() => {
        if (!signedIn) return;
        startPolling();
        return stopPolling;
    }, [signedIn]);

    return useSyncExternalStore(
        subscribe,
        () => counts,
        () => counts,
    );
}
