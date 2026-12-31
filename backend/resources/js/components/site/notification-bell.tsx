import { useDismiss } from '@/hooks/use-dismiss';
import { getJson, postJson } from '@/lib/http';
import { useLocale, useT, type TFunction } from '@/lib/i18n';
import { appUrl } from '@/lib/site';
import { setUnread, useUnread } from '@/lib/unread';
import type { SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/react';
import { relativeTime, shortDate } from '@shared/i18n';
import { Bell } from 'lucide-react';
import { useCallback, useEffect, useId, useRef, useState } from 'react';
import { openAuthDialog } from './account-menu';

interface NotificationItem {
    id: string;
    key: string | null;
    params: Record<string, string | number>;
    href: string | null;
    read: boolean;
    created_at: string;
}

/**
 * Country codes ("LV") become country names and ISO dates ("2026-12-17") local short dates. Administration bells about an
 * offer send what it is as a translation key (`what`: "positions.striker" or "offer_types.trial"), translated here.
 * Every text value is isolated (U+2068 … U+2069, B242): a reason typed in English or a Latin club name keeps its full
 * stops and brackets in place inside an Arabic sentence.
 */
function localiseParams(params: Record<string, string | number>, intl: string, t: TFunction): Record<string, string | number> {
    const raw = localiseValues(params, intl, t);
    const out: Record<string, string | number> = {};
    for (const [name, value] of Object.entries(raw)) out[name] = typeof value === 'string' && value !== '' ? `\u2068${value}\u2069` : value;
    return out;
}

function localiseValues(params: Record<string, string | number>, intl: string, t: TFunction): Record<string, string | number> {
    const out: Record<string, string | number> = {};
    for (const [name, value] of Object.entries(params ?? {})) {
        if (name === 'what' && typeof value === 'string' && /^(positions|offer_types)\.[a-z_]+$/.test(value)) {
            out[name] = t(value);
            continue;
        }
        if (typeof value === 'string' && /^[A-Z]{2}$/.test(value)) {
            try {
                out[name] = new Intl.DisplayNames([intl], { type: 'region' }).of(value) ?? value;
                continue;
            } catch {
                /* keep the code */
            }
        }
        if (typeof value === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(value)) {
            out[name] = shortDate(value, intl);
            continue;
        }
        out[name] = value;
    }
    return out;
}

/** Bell with the unread count; its panel lists the latest 10 and marks them read when opened. */
export function NotificationBell() {
    const t = useT();
    const { number } = useLocale();
    // Kept fresh by polling (lib/unread.ts): a new message rings the bell without reloading the page.
    const unread = useUnread().notifications;
    const [open, setOpen] = useState(false);
    const wrapper = useRef<HTMLDivElement>(null);
    const button = useRef<HTMLButtonElement>(null);
    const panelId = useId();

    const close = useCallback((reason: 'outside' | 'escape') => {
        setOpen(false);
        if (reason === 'escape') button.current?.focus();
    }, []);
    useDismiss(wrapper, open, close);

    // The visible count is part of the name, never in brackets (WCAG 2.5.3 label in name: axe-core leaves bracketed text out).
    const label = unread > 0 ? `${t('notifications.title')}, ${t('notifications.unread', { count: unread })}` : t('notifications.title');

    return (
        <div ref={wrapper} className="relative">
            <button
                ref={button}
                type="button"
                onClick={() => setOpen(!open)}
                aria-expanded={open}
                aria-controls={panelId}
                aria-label={label}
                className="text-chalk hover:bg-pitch-2 relative grid min-h-11 min-w-11 place-items-center rounded-lg border border-white/50"
            >
                <Bell aria-hidden className="size-5 text-white" />
                {unread > 0 && (
                    <i className="bg-alert absolute end-0.5 top-0.5 rounded-full px-1.5 text-[13px] leading-[18px] font-bold text-white not-italic">
                        {number(unread)}
                    </i>
                )}
            </button>
            <div
                id={panelId}
                hidden={!open}
                className="border-line bg-surface text-ink absolute end-0 top-[calc(100%+8px)] z-50 max-h-[calc(100vh-90px)] w-[min(360px,calc(100vw-32px))] overflow-y-auto rounded-[14px] border p-[18px] shadow-[0_12px_30px_rgba(0,0,0,.25)] max-sm:fixed max-sm:inset-x-4 max-sm:top-[70px] max-sm:w-auto"
            >
                <h2 className="text-2xl">{t('notifications.title')}</h2>
                <NotificationFeed active={open} onNavigate={() => setOpen(false)} />
            </div>
        </div>
    );
}

/**
 * The latest 10 notifications, loaded each time `active` turns true and then marked read: the bell's panel, and the
 * Notifications page that the phone app's bell opens (app mode, pages/app/notifications.tsx).
 */
export function NotificationFeed({ active, onNavigate }: { active: boolean; onNavigate?: () => void }) {
    const t = useT();
    const { locale, intl } = useLocale();
    const { auth } = usePage<SharedData>().props;
    const [items, setItems] = useState<NotificationItem[] | null>(null);
    const [failed, setFailed] = useState(false);
    const signedIn = auth.user !== null && auth.user !== undefined;

    useEffect(() => {
        if (!active || !signedIn) return;
        let cancelled = false;
        setFailed(false);
        (async () => {
            try {
                const data = await getJson<{ items: NotificationItem[]; unread: number }>(appUrl('/notifications'));
                if (cancelled) return;
                setItems(data.items);
                if (data.unread > 0) {
                    await postJson(appUrl('/notifications/read'));
                    setUnread({ notifications: 0 });
                }
            } catch {
                if (!cancelled) setFailed(true);
            }
        })();
        return () => {
            cancelled = true;
        };
    }, [active, signedIn]);

    if (!signedIn) {
        return (
            <p className="text-mute mt-2 text-sm">
                <button
                    type="button"
                    className="text-pitch-2 dark:text-sun min-h-11 text-start font-semibold underline"
                    onClick={() => {
                        onNavigate?.();
                        openAuthDialog('signin');
                    }}
                >
                    {t('notifications.sign_in')}
                </button>
            </p>
        );
    }
    if (failed && items === null) return <p className="text-mute mt-2 text-sm">{t('notifications.empty')}</p>;
    if (items === null)
        return (
            <p className="text-mute mt-2 text-sm" aria-busy>
                …
            </p>
        );
    if (items.length === 0) return <p className="text-mute mt-2 text-sm">{t('notifications.empty')}</p>;

    return (
        <ul aria-live="polite">
            {items.map((n) => {
                const text = n.key ? t(n.key, localiseParams(n.params, intl, t)) : '';
                const body = (
                    <>
                        <span className="block text-[17px] font-semibold">{text}</span>
                        <small className="text-mute font-semibold">{relativeTime(n.created_at, locale)}</small>
                    </>
                );
                return (
                    <li key={n.id} className="border-line border-b py-3 last:border-b-0">
                        {n.href ? (
                            <Link href={n.href} className="hover:text-pitch-2 block" onClick={onNavigate}>
                                {body}
                            </Link>
                        ) : (
                            body
                        )}
                    </li>
                );
            })}
        </ul>
    );
}
