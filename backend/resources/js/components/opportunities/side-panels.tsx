import { openAuthDialog } from '@/components/site/account-menu';
import { MessageButton } from '@/components/site/message-button';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { initials, pagePath } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/react';
import { relativeTime } from '@shared/i18n';
import type { MessageCheckResult } from '@shared/offerChecker';
import { FormEvent, useRef, useState } from 'react';
import { btnGhost, btnPitch } from './offer-card';
import type { Activity, MyApplication, Passport } from './types';

export const panel = 'rounded-[14px] border border-line bg-surface p-[18px]';
const panelTitle = 'text-[26px] leading-tight';

/** Real board activity: offers that went live and offers taken down (OfferBoard::activity()). No simulated scans. */
export function ActivityPanel({ activity }: { activity: Activity[] }) {
    const t = useT();
    const { locale } = useLocale();
    const label = useLabels();

    return (
        <section className={panel}>
            <h2 className={panelTitle}>{t('opportunities.activity.title')}</h2>
            <p className="text-mute mt-1 text-sm">{t('opportunities.activity.subtitle')}</p>
            {activity.length === 0 ? (
                <p className="text-mute mt-3 text-sm">{t('opportunities.activity.empty')}</p>
            ) : (
                <ul className="mt-2">
                    {activity.map((a, i) => (
                        <li key={i} className="border-line border-t py-2 text-sm first:border-t-0">
                            {a.kind === 'added' ? (
                                <>
                                    <b>{a.club}</b>
                                    <span className="text-mute">
                                        {' · '}
                                        {t('opportunities.activity.added', {
                                            what: a.position ? label.position(a.position) : label.offerType(a.type),
                                        })}
                                    </span>
                                </>
                            ) : (
                                <>
                                    <b>{t('opportunities.activity.removed')}</b>
                                    <span className="text-mute">
                                        {' · '}
                                        {t(`opportunities.activity.reason.${a.reason ?? 'moderated'}`)}
                                    </span>
                                </>
                            )}
                            {a.at && <small className="text-mute block">{relativeTime(a.at, locale)}</small>}
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

const STEPS = ['sent', 'seen', 'trial_offered', 'contract'] as const;

/** The viewer's applications with the 4-step tracker (sent, seen by club, trial offered, contract). */
export function ApplicationsPanel({ applications }: { applications: MyApplication[] }) {
    const t = useT();
    const label = useLabels();

    return (
        <section className={panel}>
            <h2 className={panelTitle}>{t('opportunities.apps.title')}</h2>
            {applications.length === 0 ? (
                <p className="text-mute mt-2 text-sm">{t('opportunities.apps.empty')}</p>
            ) : (
                <ul className="mt-1">
                    {applications.map((a) => (
                        <li key={a.id} className="border-line border-t py-3 first:border-t-0">
                            {/* ?offer= also finds offers outside the current filters, closed or hidden ones (B27). */}
                            <Link href={route('opportunities', { offer: a.offer_id })} className="hover:text-pitch-2 font-semibold">
                                {[label.position(a.position), a.club].filter(Boolean).join(' · ')}
                            </Link>
                            {/* B257: two steps a row below 400 px (long Russian / German step names), and a word never runs into the next step. */}
                            <ol className="mt-2 grid grid-cols-2 gap-1.5 text-[12px] min-[400px]:grid-cols-4 sm:text-[13px]">
                                {STEPS.map((step, i) => {
                                    const done = i <= a.reached;
                                    return (
                                        <li key={step} className={cn('min-w-0 break-words hyphens-auto', done ? 'font-semibold' : 'text-mute')}>
                                            <span aria-hidden className={cn('mb-1 block h-1 rounded-full', done ? 'bg-pitch-2' : 'bg-line')} />
                                            {t(`opportunities.apps.${step}`)}
                                        </li>
                                    );
                                })}
                            </ol>
                            {a.declined && <p className="text-alert mt-1 text-sm font-semibold">{t('opportunities.apps.declined')}</p>}
                            <MessageButton url={route('messages.application', a.id)} label={t('messages.start.club')} />
                        </li>
                    ))}
                </ul>
            )}
        </section>
    );
}

export interface CheckerTexts {
    title: string;
    subtitle: string;
    label: string;
    button: string;
    disclaimer: string;
}

const OFFER_CHECKER_TEXTS: CheckerTexts = {
    title: 'opportunities.checker.title',
    subtitle: 'opportunities.checker.subtitle',
    label: 'opportunities.checker.label',
    button: 'opportunities.checker.button',
    // Says "not AI", as the rules require (offerChecker.ts); same sentence as Protect's checker (B87).
    disclaimer: 'protect.checker.disclaimer',
};

/**
 * Rule-based scam warning signs (packages/shared/src/offerChecker.ts). Runs in the browser; nothing is sent.
 * withContact (Contactfoot Protect): also flags phone numbers, email addresses and links, like Messages.
 */
export function CheckerPanel({ texts = OFFER_CHECKER_TEXTS, withContact = false }: { texts?: CheckerTexts; withContact?: boolean }) {
    const t = useT();
    const [text, setText] = useState('');
    const [result, setResult] = useState<MessageCheckResult | null>(null);
    // The rules could not load (offline, B309): a short message instead of nothing; the next press tries again.
    const [loadFailed, setLoadFailed] = useState(false);
    const latest = useRef(text);
    latest.current = text;

    // The rules (about 26 KB compressed) load on first use, not with the page (Opportunities on 3G, decisions.md
    // 2026-12-30): fetched when the box gets the focus, so the check is still instant in practice.
    const loadRules = () => import('@shared/offerChecker');
    const check = async (e: FormEvent) => {
        e.preventDefault();
        const value = text;
        setLoadFailed(false);
        if (!value.trim()) return setResult(null);
        let rules: Awaited<ReturnType<typeof loadRules>>;
        try {
            rules = await loadRules();
        } catch {
            if (latest.current === value) setLoadFailed(true);
            return;
        }
        const { checkMessage, checkOffer } = rules;
        // The text changed while the rules loaded: its result would not match the box.
        if (latest.current !== value) return;
        setResult(withContact ? checkMessage(value) : { ...checkOffer(value), outsideContact: false });
    };
    const flagKeys = result
        ? [...result.flags.map((f) => `opportunities.checker.flags.${f}`), ...(result.outsideContact ? ['messages.warn.outside_contact'] : [])]
        : [];
    // The rules read the 8 site languages (B81): the example is in the reader's language and shows every sign.
    const example = () => {
        setText(t('opportunities.checker.sample'));
        setResult(null);
        setLoadFailed(false);
    };

    const levelClass = {
        low: 'bg-mint text-pitch',
        medium: 'bg-sun/30 text-ink',
        high: 'bg-alert/15 text-alert',
    } as const;

    return (
        <section className={panel}>
            <h2 className={panelTitle}>{t(texts.title)}</h2>
            <p className="text-mute mt-1 text-sm">{t(texts.subtitle)}</p>
            <form onSubmit={check} className="mt-3">
                <label className="flex flex-col gap-1 text-sm font-semibold">
                    {t(texts.label)}
                    <textarea
                        value={text}
                        onFocus={() => void loadRules().catch(() => undefined)}
                        onChange={(e) => {
                            setText(e.target.value);
                            setResult(null);
                            setLoadFailed(false);
                        }}
                        rows={5}
                        maxLength={5000}
                        className="border-line bg-surface text-ink min-h-11 rounded-[10px] border px-3 py-2.5 font-mono text-sm font-normal"
                    />
                </label>
                <div className="mt-2.5 flex flex-wrap gap-2">
                    <button type="submit" className={cn(btnPitch, 'flex-1')}>
                        {t(texts.button)}
                    </button>
                    <button type="button" onClick={example} className={btnGhost}>
                        {t('opportunities.checker.example')}
                    </button>
                </div>
            </form>
            {loadFailed && (
                <p role="alert" className="bg-alert/15 text-alert mt-3 rounded-[10px] p-3 text-sm">
                    {t('opportunities.checker.load_failed')}
                </p>
            )}
            {result && (
                <div role="status" className={cn('mt-3 rounded-[10px] p-3', levelClass[result.level])}>
                    <h3 className="text-[22px]">
                        {t(`opportunities.checker.level.${result.level}`)} · {result.score}/100
                    </h3>
                    {flagKeys.length === 0 ? (
                        <p className="mt-1 text-sm">{t('opportunities.checker.none')}</p>
                    ) : (
                        <ul className="mt-1 list-disc ps-5 text-sm">
                            {flagKeys.map((f) => (
                                <li key={f}>{t(f)}</li>
                            ))}
                        </ul>
                    )}
                    {result.level === 'high' && <p className="mt-2 text-sm font-semibold">{t('opportunities.checker.high_advice')}</p>}
                </div>
            )}
            <p className="text-mute mt-3 text-[13px]">{t(texts.disclaimer)}</p>
        </section>
    );
}

/** Side card with the viewer's passport summary (OfferBoard::passportCard()). */
export function PlayerCard({ passport, signedIn }: { passport: Passport | null; signedIn: boolean }) {
    const t = useT();
    const { percent } = useLocale();
    const label = useLabels();

    if (!signedIn) {
        return (
            <section className={panel}>
                <p className="text-mute text-sm">{t('opportunities.card.guest')}</p>
                <button type="button" onClick={() => openAuthDialog('signin')} className={cn(btnPitch, 'mt-3 w-full')}>
                    {t('opportunities.card.sign_in')}
                </button>
            </section>
        );
    }
    if (!passport) {
        return (
            <section className={panel}>
                <p className="text-mute text-sm">{t('opportunities.card.no_passport')}</p>
                <Link href={pagePath('passport')} className={cn(btnGhost, 'mt-3 w-full')}>
                    {t('opportunities.card.create_passport')}
                </Link>
            </section>
        );
    }

    const p = passport;
    const minutes = p.video?.seconds ? Math.max(1, Math.round(p.video.seconds / 60)) : null;
    const rows: [string, string | null][] = [
        [t('opportunities.card.foot'), p.role === 'player' ? label.foot(p.foot) || null : null],
        [t('opportunities.card.licence'), p.licence],
        [t('opportunities.card.current_club'), p.current_club],
        [
            t('opportunities.card.video'),
            p.video ? [p.video.title, minutes ? `${minutes} min` : null].filter(Boolean).join(' · ') : t('opportunities.card.no_video'),
        ],
        [t('opportunities.card.plan'), label.plan(p.plan) || null],
    ];

    return (
        <section className={panel}>
            <div className="grid grid-cols-[56px_minmax(0,1fr)] items-center gap-3">
                <div aria-hidden className="bg-sun font-display grid size-14 place-items-center rounded-full text-2xl font-extrabold text-[#2b2000]">
                    {initials(p.name)}
                </div>
                <div className="min-w-0">
                    <h2 className="text-[24px] leading-tight">{p.name}</h2>
                    <p className="text-mute flex flex-wrap gap-x-3 text-sm">
                        {p.position && <span>{label.position(p.position)}</span>}
                        {p.age !== null && (
                            <span>
                                {p.age} {t('opportunities.card.yrs')}
                            </span>
                        )}
                        {p.country && <span>{label.country(p.country)}</span>}
                    </p>
                </div>
            </div>
            <dl className="mt-3 grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 gap-y-1.5 text-sm">
                {rows
                    .filter(([, v]) => v)
                    .map(([k, v]) => (
                        <div key={k} className="contents">
                            <dt className="text-mute">{k}</dt>
                            <dd className="font-semibold">{v}</dd>
                        </div>
                    ))}
            </dl>
            {p.completeness !== null && (
                <>
                    <div className="bg-line mt-4 h-2 overflow-hidden rounded-full" aria-hidden>
                        <div className="bg-sun h-full rounded-full" style={{ width: `${p.completeness}%` }} />
                    </div>
                    <p className="text-mute mt-1.5 text-sm">
                        {t('opportunities.card.complete', { percent: percent(p.completeness) })}
                        {p.next_missing && (
                            <>
                                {' · '}
                                <Link
                                    href={
                                        p.next_missing === 'career_entry'
                                            ? pagePath('career')
                                            : pagePath('passport') + (p.next_in_form ? '?edit=1' : '')
                                    }
                                    className="hover:text-pitch-2 underline underline-offset-2"
                                >
                                    {t('opportunities.card.next', { item: t(`passport_items.${p.next_missing}`) })}
                                </Link>
                            </>
                        )}
                    </p>
                </>
            )}
            <Link href={pagePath('video_studio')} className={cn(btnGhost, 'mt-3 w-full')}>
                {t('opportunities.card.add_media')}
            </Link>
        </section>
    );
}
