import { DirectoryDialog as Shell, panel } from '@/components/network/directory';
import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { FieldError, inputClass } from '@/components/passport/fields';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { useLocale, useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { Head, Link } from '@inertiajs/react';
import * as Dialog from '@radix-ui/react-dialog';
import { shortDate } from '@shared/i18n';
import { FormEvent, ReactNode, useId, useState } from 'react';

/**
 * Administration (/admin): the frame every tab of the moderation console shares (part 1, decisions.md 2026-12-23) —
 * the hero, the three counters (AdminConsole::counters; each opens the tab where it is handled, part 2a), the tab bar
 * with what waits on each tab (`waiting`) and the team-only note. Each tab is its own page (its own route and props)
 * rendered inside <AdminShell tab="…">. Later parts add their tab to TABS. Part 2b: Sponsor texts (held for review, B84),
 * and the News and Scores editors of Football › News and scores. Part 3b: Contract status (Free agents statuses no club on
 * Contactfoot can confirm) and Requests (plan, gift and Photographer Pro requests). Part 3c: Career checks (an entry of
 * My career checked at a trial day, or back to "Declared"). Web offers (decisions.md 2026-12-31): offers the team found on
 * other sites, shown on Opportunities as "Found on the web, not verified".
 */
export interface AdminFrame {
    stats: { open_offers: number; countries_covered: number; new_today: number };
    counters: { open_reports: number; verifications: number; suspicious_offers: number };
    /**
     * Part 2a: cases on the Reports tab, guardian links on hold; part 2b: sponsor texts waiting for review; part 3b: contract
     * statuses waiting for the team, requests nobody answered.
     */
    waiting: { reports: number; guardians: number; sponsor_texts: number; contracts: number; requests: number };
    /** Admin two-factor sign-in (decisions.md 2026-12-30): whether the site requires it, whether this admin has none yet. */
    twoFactor: { required: boolean; missing: boolean };
}

export type AdminTab =
    | 'verifications'
    | 'reports'
    | 'guardians'
    | 'sponsor_texts'
    | 'contracts'
    | 'requests'
    | 'career_checks'
    | 'accounts'
    | 'news'
    | 'scores'
    | 'web_offers'
    | 'settings'
    | 'two_factor';

/** The console's tabs in order: route name (Ziggy) and label key. The moderation queues first, then the content editors. */
const TABS: { id: AdminTab; route: string; label: string }[] = [
    { id: 'verifications', route: 'admin', label: 'admin.tabs.verifications' },
    { id: 'reports', route: 'admin.reports', label: 'admin.tabs.reports' },
    { id: 'guardians', route: 'admin.guardians', label: 'admin.tabs.guardians' },
    { id: 'sponsor_texts', route: 'admin.sponsor_texts', label: 'admin.tabs.sponsor_texts' },
    { id: 'contracts', route: 'admin.contracts', label: 'admin.tabs.contracts' },
    { id: 'requests', route: 'admin.requests', label: 'admin.tabs.requests' },
    { id: 'career_checks', route: 'admin.career_checks', label: 'admin.tabs.career_checks' },
    { id: 'accounts', route: 'admin.accounts', label: 'admin.tabs.accounts' },
    { id: 'news', route: 'admin.news', label: 'admin.tabs.news' },
    { id: 'scores', route: 'admin.scores', label: 'admin.tabs.scores' },
    { id: 'web_offers', route: 'admin.web_offers', label: 'admin.tabs.web_offers' },
    { id: 'settings', route: 'admin.settings', label: 'admin.tabs.settings' },
    { id: 'two_factor', route: 'admin.two_factor', label: 'admin.tabs.two_factor' },
];

export const sub = 'font-display text-[24px] leading-tight';
export const tag = 'inline-flex items-center rounded-full bg-soft px-2.5 py-0.5 text-[13px] font-semibold text-ink';
/** Text typed by members (names, licences, reasons), isolated inside translated sentences. */
export const isolate = (text: string) => `\u2068${text}\u2069`;

export function AdminShell({ tab, frame, children }: { tab: AdminTab; frame: AdminFrame; children: ReactNode }) {
    const t = useT();
    const { number } = useLocale();
    const { stats, counters, waiting, twoFactor } = frame;
    const current = TABS.find((x) => x.id === tab) ?? TABS[0];
    // Each counter opens the tab where it is handled.
    const kpis: [string, number, string][] = [
        ['open_reports', counters.open_reports, route('admin.reports')],
        ['verifications', counters.verifications, route('admin')],
        ['suspicious_offers', counters.suspicious_offers, route('admin.reports', { type: 'offers' })],
    ];
    const badges: Partial<Record<AdminTab, number>> = {
        verifications: counters.verifications,
        reports: waiting.reports,
        guardians: waiting.guardians,
        sponsor_texts: waiting.sponsor_texts,
        contracts: waiting.contracts,
        requests: waiting.requests,
    };

    return (
        <SiteLayout
            hero={
                <SiteHero
                    title={t('pages.admin.title')}
                    subtitle={t('pages.admin.subtitle')}
                    aside={
                        <div className="flex flex-nowrap gap-4 sm:flex-wrap sm:gap-[22px]">
                            <HeroStat value={number(stats.open_offers)} label={t('home.stats.open_offers')} />
                            <HeroStat value={number(stats.countries_covered)} label={t('home.stats.countries_covered')} />
                            <HeroStat value={number(stats.new_today)} label={t('home.stats.new_today')} />
                        </div>
                    }
                />
            }
        >
            <Head title={`${t(current.label)} · ${t('nav.admin')}`} />
            {twoFactor?.missing && (
                <div className="bg-sun/40 mb-4 rounded-[10px] p-3 text-sm" role="status">
                    <p className="font-semibold">{t(twoFactor.required ? 'admin.two_factor.notice_required' : 'admin.two_factor.notice_missing')}</p>
                    {tab !== 'two_factor' && (
                        <Link href={route('admin.two_factor')} className="text-pitch-2 dark:text-sun mt-1 inline-block font-semibold underline">
                            {t('admin.two_factor.notice_link')}
                        </Link>
                    )}
                </div>
            )}
            <ul className="grid grid-cols-3 gap-2 sm:gap-4">
                {kpis.map(([key, value, href]) => (
                    <li key={key} className="min-w-0">
                        <Link href={href} className={cn(panel, 'hover:border-pitch-2 block h-full min-w-0 px-2.5 py-3 sm:p-[18px]')}>
                            <b className="font-display text-pitch-2 dark:text-sun block text-[28px] leading-none font-extrabold sm:text-[34px]">
                                {number(value)}
                            </b>
                            <span className="text-mute mt-1.5 block text-[12px] leading-snug break-words hyphens-auto sm:text-sm">
                                {t(`admin.kpi.${key}`)}
                            </span>
                        </Link>
                    </li>
                ))}
            </ul>

            <nav aria-label={t('admin.tabs.label')} className="mt-5">
                <ul className="border-line bg-surface focus-inset flex flex-wrap overflow-hidden rounded-[10px] border sm:inline-flex">
                    {TABS.map((x) => {
                        const on = x.id === tab;
                        const badge = badges[x.id] ?? 0;
                        return (
                            <li key={x.id} className="flex-1 sm:flex-none">
                                <Link
                                    href={route(x.route)}
                                    aria-current={on ? 'page' : undefined}
                                    className={cn(
                                        'flex min-h-11 items-center justify-center gap-2 px-4 py-2 text-center leading-tight font-semibold',
                                        on ? 'bg-pitch text-white' : 'text-ink hover:text-pitch-2',
                                    )}
                                >
                                    {t(x.label)}
                                    {badge > 0 && (
                                        <span
                                            className={cn(
                                                'rounded-full px-2 py-0.5 text-[12px] font-bold',
                                                on ? 'bg-sun text-[#2b2000]' : 'bg-soft text-ink',
                                            )}
                                        >
                                            {number(badge)}
                                        </span>
                                    )}
                                </Link>
                            </li>
                        );
                    })}
                </ul>
            </nav>

            <div className="mt-5">{children}</div>

            <p className="text-mute mt-6 text-[13px]">{t('admin.note')}</p>
        </SiteLayout>
    );
}

/** What a decision popup's sender calls back: the server refused (a translation key), it finished, it succeeded. */
export interface DecisionDone {
    onError: (key: string) => void;
    onFinish: () => void;
    onSuccess: () => void;
}

/**
 * The console's decision popup: a title, what the decision does, and either a reason to type (shown to the member or
 * the club's staff: the hint says so) or a plain confirmation. `onSubmit` sends the decision; errors are translation
 * keys from the server (admin.errors.*). Used by every tab. `children`: extra fields above the reason (Accounts: the new
 * date of birth), checked by `validate` before sending (a translation key, shown with the server's errors).
 */
export function DecisionDialog({
    open,
    title,
    text,
    reasonHint,
    confirmLabel,
    danger = false,
    limits,
    onSubmit,
    onClose,
    children,
    validate,
}: {
    open: boolean;
    title: string;
    text: string;
    /** Set when the decision needs a reason: the hint under the field (who will read it). */
    reasonHint?: string;
    confirmLabel: string;
    danger?: boolean;
    limits: { minReason: number; maxReason: number };
    onSubmit: (reason: string | null, done: DecisionDone) => void;
    onClose: () => void;
    children?: ReactNode;
    validate?: () => string | undefined;
}) {
    const t = useT();
    const { number } = useLocale();
    const id = useId();
    const [reason, setReason] = useState('');
    const [error, setError] = useState<string | undefined>(undefined);
    const [busy, setBusy] = useState(false);
    const [shown, setShown] = useState(false);
    if (open !== shown) {
        // A new popup starts empty.
        setShown(open);
        if (open) {
            setReason('');
            setError(undefined);
        }
    }

    const needsReason = reasonHint !== undefined;
    const trimmed = reason.trim();

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const invalid = validate?.();
        if (invalid) {
            setError(invalid);
            return;
        }
        if (needsReason && trimmed.length < limits.minReason) {
            setError('admin.errors.reason');
            return;
        }
        setBusy(true);
        setError(undefined);
        onSubmit(needsReason ? trimmed : null, {
            onError: (key) => setError(key),
            onFinish: () => setBusy(false),
            onSuccess: () => onClose(),
        });
    };

    return (
        <Shell open={open} onClose={onClose} title={title}>
            <form onSubmit={submit} className="mt-3 flex flex-col gap-3" noValidate>
                <p className="text-[15px]">{text}</p>
                {children}
                {needsReason && (
                    <div className="flex flex-col gap-1">
                        <label htmlFor={`${id}-reason`} className="text-sm font-semibold">
                            {t('admin.reason.label')}
                        </label>
                        <textarea
                            id={`${id}-reason`}
                            className={cn(inputClass, 'min-h-24')}
                            value={reason}
                            maxLength={limits.maxReason}
                            dir="auto"
                            aria-describedby={`${id}-hint`}
                            aria-invalid={error === 'admin.errors.reason' || undefined}
                            onChange={(e) => setReason(e.target.value)}
                        />
                        <p id={`${id}-hint`} className="text-mute text-[13px]">
                            {reasonHint} {t('admin.reason.count', { count: reason.length, max: number(limits.maxReason) })}
                        </p>
                    </div>
                )}
                <FieldError message={error} />
                <div className="mt-2 flex flex-wrap justify-end gap-2.5">
                    <Dialog.Close type="button" className={btnGhost}>
                        {t('admin.cancel')}
                    </Dialog.Close>
                    <button type="submit" disabled={busy} className={danger ? cn(btnPitch, 'bg-alert hover:bg-alert hover:brightness-95') : btnPitch}>
                        {confirmLabel}
                    </button>
                </div>
            </form>
        </Shell>
    );
}

/** "Decided on 23 Dec by Contactfoot Admin", with the reason below it, for the latest decision on an item. */
export function DecisionLine({ on, by, reason }: { on: string | null; by: string | null; reason?: string | null }) {
    const t = useT();
    const { intl } = useLocale();
    const date = on ? shortDate(on, intl) : '';
    return (
        <div className="mt-1 text-sm [overflow-wrap:anywhere]">
            {on && <p>{by ? t('admin.decided.on_by', { date, name: isolate(by) }) : t('admin.decided.on', { date })}</p>}
            {reason && (
                <p className="text-mute mt-0.5 break-words">
                    {t('admin.reason.shown')} <span dir="auto">{reason}</span>
                </p>
            )}
        </div>
    );
}
