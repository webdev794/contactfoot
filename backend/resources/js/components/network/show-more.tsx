import { btnGhost } from '@/components/opportunities/offer-card';
import { getJson } from '@/lib/http';
import { useT } from '@/lib/i18n';
import { useCallback, useEffect, useMemo, useRef, useState } from 'react';

/**
 * "Show more" pages of a list that comes with the page (decisions.md 2026-12-31 "Directories: paging past 300
 * profiles" and "News and scores: paging past 60 articles"), the same way as Community's older posts. The first page is complete for every filter down to its cursor
 * `more`; each set of filters (its key, '' = none) then loads its own pages from the server, after the further of its
 * own cursor and the first page's, so a filter never misses a profile the first page did not hold. Items keep the
 * server's order (`order`). Loaded pages are a snapshot until the page is opened again (`update` changes one in place);
 * items that fall off the end of the first page after a reload (one was added before them) stay.
 */
export interface PageOrder<T> {
    /** The item's place in the list (a cursor of the server). */
    position: (item: T) => string;
    /** Position a comes before position b. */
    before: (a: string, b: string) => boolean;
}

/** Network directories: positions compared as plain ASCII strings (App\Services\DirectoryPages). */
export const directoryOrder: PageOrder<{ pos: string }> = { position: (item) => item.pos, before: (a, b) => a < b };

export function useMorePages<T extends { id: number }>(first: T[], more: string | null, order: PageOrder<T>) {
    const [extra, setExtra] = useState<T[]>([]);
    const [ends, setEnds] = useState<Record<string, string | null>>(() => ({ '': more }));
    const [loading, setLoading] = useState(false);
    const [failed, setFailed] = useState(false);
    const [fetched, setFetched] = useState(false);
    const previous = useRef({ first, more });

    /** Items by id (the later list wins), in the server's order. */
    const merge = useCallback(
        (...lists: T[][]) => {
            const byId = new Map<number, T>();
            for (const list of lists) for (const item of list) byId.set(item.id, item);
            return [...byId.values()].sort((a, b) => (order.before(order.position(a), order.position(b)) ? -1 : 1));
        },
        [order],
    );
    /** The further of two "complete down to" cursors; null (nothing further left) wins. */
    const further = useCallback((a: string | null, b: string | null) => (a === null || b === null ? null : order.before(a, b) ? b : a), [order]);

    // The first page came again (after an action on the page): it is complete down to its new cursor.
    useEffect(() => {
        const before = previous.current;
        previous.current = { first, more };
        if (before.first === first) return;
        if (more === null) {
            // Everything is on the first page now: what was loaded before is no longer needed.
            setExtra([]);
            setEnds({ '': null });
            return;
        }
        setEnds((all) => ({ ...all, '': further(all[''], more) }));
        if (first.length === 0) return;
        const last = order.position(first[first.length - 1]);
        const kept = new Set(first.map((item) => item.id));
        const fell = before.first.filter((item) => !kept.has(item.id) && order.before(last, order.position(item)));
        if (fell.length > 0) setExtra((e) => merge(fell, e));
    }, [first, more, order, merge, further]);

    const merged = useMemo(() => merge(extra, first), [merge, extra, first]);
    const endOf = (key: string) => (key && key in ends ? further(ends[''], ends[key]) : ends['']);

    /** The items to show for these filters (key, test) and where they end (null: nothing further on the server). */
    const view = (key: string, match: (item: T) => boolean) => {
        const end = endOf(key);
        return { end, items: merged.filter((item) => match(item) && (end === null || !order.before(end, order.position(item)))) };
    };

    /** The next page for these filters: `url(after)` is the server's address with the filters and the cursor. */
    const load = (key: string, url: (after: string) => string) => {
        const after = endOf(key);
        if (after === null || loading) return;
        setLoading(true);
        setFailed(false);
        getJson<{ items: T[]; more: string | null }>(url(after))
            .then((page) => {
                setExtra((e) => merge(e, page.items));
                setEnds((all) => ({ ...all, [key]: page.more }));
                setFetched(true);
            })
            .catch(() => setFailed(true))
            .finally(() => setLoading(false));
    };

    /** Changes an item loaded from a "Show more" page (the page's reload only brings the first page again). */
    const update = (id: number, change: (item: T) => T) => setExtra((e) => e.map((item) => (item.id === id ? change(item) : item)));

    return { merged, view, load, update, loading, failed, fetched };
}

/**
 * The search words as the server reads them (App\Services\DirectoryPages::words): each folded word, with the codes of
 * each list whose names (in the reader's language, folded) contain it. A word naming too many codes ("a") or too long is
 * left to the browser: the server's page is then only wider, and the page checks every word again.
 */
export function wordParams(words: string[], lists: Record<string, { code: string; folded: string }[]>): Record<string, string> {
    const params: Record<string, string> = {};
    let i = 0;
    for (const w of words) {
        if (i === 6) break;
        if (w.length > 100) continue;
        const codes = Object.entries(lists).map(
            ([field, items]) => [field, items.filter((item) => item.folded.includes(w)).map((item) => item.code)] as const,
        );
        if (codes.some(([, list]) => list.length > 60)) continue;
        params[`words[${i}][w]`] = w;
        for (const [field, list] of codes) if (list.length > 0) params[`words[${i}][${field}]`] = list.join(',');
        i++;
    }
    return params;
}

/** The server's address with these parameters (empty ones left out). */
export function withParams(url: string, params: Record<string, string>): string {
    const query = new URLSearchParams(Object.entries(params).filter(([, value]) => value !== ''));
    const text = query.toString();
    return text ? `${url}${url.includes('?') ? '&' : '?'}${text}` : url;
}

/**
 * The "Show more" button under a list (aria-disabled while loading, so the keyboard focus stays on it), the error line
 * (offline, too many requests, a refused page: the button works again) and, after the last page, a note that takes the
 * focus when the button goes away.
 */
export function ShowMore({
    end,
    shown,
    pages,
    onLoad,
    label,
    none,
}: {
    end: string | null;
    /** Items shown now (no note under an empty list). */
    shown: number;
    pages: { loading: boolean; failed: boolean; fetched: boolean };
    onLoad: () => void;
    label: string;
    none: string;
}) {
    const t = useT();
    const note = useRef<HTMLParagraphElement>(null);
    const wasLoading = useRef(false);
    useEffect(() => {
        if (wasLoading.current && !pages.loading && document.activeElement === document.body) note.current?.focus();
        wasLoading.current = pages.loading;
    });

    if (end !== null) {
        return (
            <div className="mt-4 flex flex-col items-center gap-2">
                {pages.failed && (
                    <p role="alert" className="text-alert text-center text-sm">
                        {t('directory.more.error')}
                    </p>
                )}
                <button type="button" onClick={onLoad} aria-disabled={pages.loading} className={btnGhost}>
                    {pages.loading ? t('directory.more.loading') : label}
                </button>
            </div>
        );
    }
    return pages.fetched && shown > 0 ? (
        <p ref={note} tabIndex={-1} className="text-mute mt-4 text-center text-sm">
            {none}
        </p>
    ) : null;
}
