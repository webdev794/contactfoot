import { linkBtn, panel, DirectoryDialog as Shell } from '@/components/network/directory';
import { chip } from '@/components/news/article-meta';
import { btnGhost, btnPitch, btnSun } from '@/components/opportunities/offer-card';
import { FieldError, inputClass } from '@/components/passport/fields';
import { openAuthDialog } from '@/components/site/account-menu';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { useLocale, useT } from '@/lib/i18n';
import { pagePath } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Head, Link, router } from '@inertiajs/react';
import * as Dialog from '@radix-ui/react-dialog';
import type { Role } from '@shared';
import { giftPrice, PLAN_CARDS, planPrice, type PaidPlan, type PlanCard, type PlanCode, type PlanPeriodCode, type PlanPrice } from '@shared/plans';
import { CircleCheck } from 'lucide-react';
import { FormEvent, useMemo, useState } from 'react';

/** One of the viewer's own gift requests (their own view only: nobody else sees them). */
interface Gift {
    id: number;
    /** For the viewer's own child (first name), or for another player named in free text. */
    for_child: boolean;
    /** The name typed, or the child's first name only while the link counts (B223: null once it no longer counts). */
    name: string | null;
    months: number;
    requested_at: string | null;
    /** A gift for a child: the viewer's parent or guardian link to the child still counts. */
    link_counts: boolean;
    /** Administration › Requests (part 3b): the Contactfoot team's status of the request (never its note). */
    status: ReviewStatus;
    status_at: string | null;
}

type ReviewStatus = 'waiting' | 'contacted' | 'closed';

interface Viewer {
    /** The plan this account type asks for (PlanRequest::planFor); null for sponsors and admins. */
    plan: PaidPlan | null;
    /** Players' and coaches' plan now ("free" until payments exist); null for the other account types. */
    currentPlan: PlanCode | null;
    isSponsor: boolean;
    /** Why "Choose" on the viewer's own plan can't send a request (pricing.errors.*); null when it can. */
    requestBlock: string | null;
    request: { plan: PaidPlan; period: PlanPeriodCode; requested_at: string | null; status: ReviewStatus; status_at: string | null } | null;
    /** Photographers: Photographer Pro is asked for in their profile (Network › Photographers). */
    photographer: { hasProfile: boolean; requested_at: string | null; status: ReviewStatus | null; status_at: string | null } | null;
    /** Why the viewer can't ask for a gift (pricing.errors.*); null when they can. */
    giftBlock: string | null;
    /** The viewer's children whose parent or guardian link counts (first names). */
    children: { id: number; name: string | null }[];
    gifts: Gift[];
}

interface Props {
    stats: { open_offers: number; countries_covered: number; new_today: number };
    viewer: Viewer | null;
    options: { periods: PlanPeriodCode[]; giftMonths: number[]; maxRecipient: number };
}

/** The account type "Create my account" preselects for each plan (guests). */
const SIGN_UP_ROLE: Record<PlanCode, Role | undefined> = {
    free: undefined,
    player_pro: 'player',
    coach_pro: 'coach',
    club_agent: 'club',
    photographer_pro: 'photographer',
};

const segBtn = (active: boolean) => cn('min-h-11 px-4 py-2 font-semibold', active ? 'bg-pitch text-white' : 'hover:bg-soft');
const note = 'bg-sun/40 mt-4 rounded-[10px] p-3 text-sm';

/** Prices and dates in the page's language: CFA francs whole, euros with cents only when there are some. */
function useFormats() {
    const { intl } = useLocale();
    return useMemo(() => {
        const money = (currency: string, decimals: number) => {
            try {
                return new Intl.NumberFormat(intl, { style: 'currency', currency, minimumFractionDigits: decimals, maximumFractionDigits: decimals });
            } catch {
                return new Intl.NumberFormat(intl, { maximumFractionDigits: decimals });
            }
        };
        const xof = money('XOF', 0);
        const eur0 = money('EUR', 0);
        const eur2 = money('EUR', 2);
        const day = new Intl.DateTimeFormat(intl, { day: 'numeric', month: 'short', year: 'numeric' });
        return {
            xof: (p: PlanPrice) => xof.format(p.xof),
            eur: (p: PlanPrice) => (Number.isInteger(p.eur) ? eur0 : eur2).format(p.eur),
            date: (iso: string | null) => (iso ? day.format(new Date(iso)) : ''),
        };
    }, [intl]);
}

export default function Plans({ stats, viewer, options }: Props) {
    const t = useT();
    const { number } = useLocale();
    const [period, setPeriod] = useState<PlanPeriodCode>('monthly');
    const [asking, setAsking] = useState<PlanCard | null>(null);
    const [gifting, setGifting] = useState(false);

    const choose = (card: PlanCard) => {
        if (!viewer) {
            openAuthDialog('create', SIGN_UP_ROLE[card.code]);
            return;
        }
        setAsking(card);
    };

    return (
        <SiteLayout
            hero={
                <SiteHero
                    title={t('pages.plans.title')}
                    subtitle={t('pricing.subtitle')}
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
            <Head title={t('nav.plans')} />

            <div
                role="group"
                aria-label={t('pricing.period_label')}
                className="border-line bg-surface focus-inset inline-flex max-w-full flex-wrap overflow-hidden rounded-[12px] border"
            >
                {(['monthly', 'yearly'] as const).map((p) => (
                    <button key={p} type="button" aria-pressed={period === p} onClick={() => setPeriod(p)} className={segBtn(period === p)}>
                        {p === 'yearly' ? t('pricing.yearly_free') : t('plan_periods.monthly')}
                    </button>
                ))}
            </div>

            <ul className="mt-4 grid list-none grid-cols-1 gap-4 p-0 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5">
                {PLAN_CARDS.map((card) => (
                    <PlanCardView key={card.code} card={card} period={period} viewer={viewer} onChoose={() => choose(card)} />
                ))}
            </ul>
            <p className="text-mute mt-3 text-[13px]">
                {t('pricing.note')} {t('pricing.later_note')}
            </p>

            <div className="mt-5 grid grid-cols-1 gap-4 lg:grid-cols-2">
                <section className={cn(panel, 'p-5')} aria-labelledby="plans-refer">
                    <div className="flex flex-wrap items-center gap-2">
                        <h2 id="plans-refer" className="text-[24px] leading-tight">
                            {t('pricing.refer.title')}
                        </h2>
                        <span className={chip}>{t('coming_soon.badge')}</span>
                    </div>
                    <p className="text-mute mt-1.5 text-sm">{t('pricing.refer.text')}</p>
                    <p className="text-mute mt-1.5 text-sm">{t('pricing.refer.later')}</p>
                </section>
                <GiftPanel viewer={viewer} onGift={() => setGifting(true)} />
            </div>

            <div className="mt-4 grid grid-cols-1 gap-4 md:grid-cols-3">
                {(['fee', 'minors', 'verified'] as const).map((k) => (
                    <section key={k} className={cn(panel, 'p-5')}>
                        <h2 className="text-[20px] leading-tight">{t(`pricing.safe.${k}.title`)}</h2>
                        <p className="text-mute mt-1.5 text-sm">{t(`pricing.safe.${k}.text`)}</p>
                    </section>
                ))}
            </div>

            <RequestDialog card={asking} viewer={viewer} periods={options.periods} initialPeriod={period} onClose={() => setAsking(null)} />
            <GiftDialog open={gifting} viewer={viewer} options={options} onClose={() => setGifting(false)} />
        </SiteLayout>
    );
}

/** A plan: name, price for the period chosen, features ("Coming soon" when not on Contactfoot yet), the viewer's status and button. */
function PlanCardView({ card, period, viewer, onChoose }: { card: PlanCard; period: PlanPeriodCode; viewer: Viewer | null; onChoose: () => void }) {
    const t = useT();
    const f = useFormats();
    const price = planPrice(card.code, period);
    const name = card.code === 'free' ? t('pricing.name.free') : t(`plans.${card.code}`);
    const requested = viewer?.request?.plan === card.code ? viewer.request : null;
    const photographer = card.code === 'photographer_pro' && viewer?.plan === 'photographer_pro' ? viewer.photographer : null;
    const [busy, setBusy] = useState(false);

    const cancel = () => {
        setBusy(true);
        router.delete(route('plans.cancel'), { preserveScroll: true, onFinish: () => setBusy(false) });
    };

    let button;
    if (card.code === 'free') {
        // Starter is every player's and coach's plan now: their passport is where it starts.
        button = !viewer ? (
            <button type="button" onClick={onChoose} className={cn(btnPitch, 'w-full')}>
                {t('pricing.cta.free')}
            </button>
        ) : viewer.currentPlan !== null ? (
            <Link href={pagePath('passport')} className={cn(btnPitch, 'w-full')}>
                {t('pricing.cta.free')}
            </Link>
        ) : null;
    } else if (viewer?.currentPlan === card.code) {
        // Already the member's plan (demo Yaya Kouamé: Player Pro): "Your plan" and no button (B225).
        button = null;
    } else if (photographer) {
        button = (
            <Link href={`${pagePath('photographers')}?edit=1`} className={cn(btnPitch, 'w-full text-center')}>
                {t('pricing.cta.photographer_pro')}
            </Link>
        );
    } else {
        button = (
            <button type="button" onClick={onChoose} className={cn(card.popular ? btnSun : btnPitch, 'w-full text-center')}>
                {t(`pricing.cta.${card.code}`)}
            </button>
        );
    }

    return (
        <li
            className={cn(
                'bg-surface flex min-w-0 flex-col rounded-[14px] p-[18px]',
                card.popular ? 'border-pitch-2 dark:border-sun border-2' : 'border-line border',
            )}
            aria-labelledby={`plan-${card.code}`}
        >
            {card.popular && (
                <span className="bg-sun mb-2 self-start rounded-full px-2.5 py-0.5 text-[12px] font-bold text-[#2b2000]">{t('pricing.popular')}</span>
            )}
            <h2 id={`plan-${card.code}`} className="text-[24px] leading-tight break-words">
                {name}
            </h2>
            <p className="mt-1 flex flex-wrap items-baseline gap-x-2 gap-y-0.5">
                {price ? (
                    <>
                        <span className="font-display text-[clamp(26px,2.3vw,32px)] leading-tight font-extrabold">{f.xof(price)}</span>
                        <span className="text-mute text-[13px]">
                            /{t(period === 'yearly' ? 'pricing.unit.year' : 'pricing.unit.month')} · {f.eur(price)}
                        </span>
                    </>
                ) : (
                    <span className="font-display text-[clamp(26px,2.3vw,32px)] leading-tight font-extrabold">{t('plans.free')}</span>
                )}
            </p>
            <ul className="mt-3 flex list-disc flex-col gap-1.5 ps-5 text-[15px]">
                {card.features.map((feature) => (
                    <li key={feature.key}>
                        {t(`pricing.feature.${feature.key}`)}
                        {feature.later && <span className={cn(chip, 'ms-1.5 align-middle')}>{t('coming_soon.badge')}</span>}
                    </li>
                ))}
            </ul>
            {card.features.some((feature) => feature.verifiedClubs) && (
                // B221: agents and scouts may ask for Club / Agent, but these features are for verified clubs and academies.
                <p className="text-mute mt-2 text-[13px]">{t('pricing.verified_clubs_note')}</p>
            )}

            <div className="mt-auto flex flex-col gap-2 pt-4">
                {viewer?.currentPlan === card.code && (
                    <p className="text-pitch-2 dark:text-sun inline-flex items-center gap-1.5 text-sm font-bold">
                        <CircleCheck className="size-4 shrink-0" aria-hidden />
                        {t('pricing.your_plan')}
                    </p>
                )}
                {requested && (
                    <div className="text-mute text-[13px]">
                        <p>{t('pricing.requested', { date: f.date(requested.requested_at), period: t(`plan_periods.${requested.period}`) })}</p>
                        <p>{t(`pricing.review.${requested.status}`, { date: f.date(requested.status_at) })}</p>
                        <button
                            type="button"
                            onClick={cancel}
                            disabled={busy}
                            className={cn(linkBtn, 'mt-1 min-h-11 text-start disabled:opacity-60')}
                        >
                            {t('pricing.cancel_request')}
                        </button>
                    </div>
                )}
                {photographer && (
                    <p className="text-mute text-[13px]">
                        {photographer.requested_at
                            ? t('photographers.mine.pro', { date: f.date(photographer.requested_at) })
                            : t('pricing.photographer.hint')}
                        {photographer.requested_at && photographer.status && (
                            <span className="block">{t(`pricing.review.${photographer.status}`, { date: f.date(photographer.status_at) })}</span>
                        )}
                    </p>
                )}
                {button}
            </div>
        </li>
    );
}

/** "Choose": the request popup for the viewer's own plan, or why they can't ask for this one. No payment. */
function RequestDialog({
    card,
    viewer,
    periods,
    initialPeriod,
    onClose,
}: {
    card: PlanCard | null;
    viewer: Viewer | null;
    periods: PlanPeriodCode[];
    initialPeriod: PlanPeriodCode;
    onClose: () => void;
}) {
    const t = useT();
    const f = useFormats();
    const [chosen, setChosen] = useState<PlanPeriodCode>(initialPeriod);
    const [error, setError] = useState<string | undefined>(undefined);
    const [busy, setBusy] = useState(false);
    const [shownFor, setShownFor] = useState<PlanCode | null>(null);
    const code = card?.code ?? null;
    if (code !== shownFor) {
        setShownFor(code);
        // The period of the viewer's request for this plan, else the one shown on the page.
        setChosen(viewer?.request?.plan === code ? viewer.request.period : initialPeriod);
        setError(undefined);
    }

    const close = () => {
        setShownFor(null);
        onClose();
    };

    const send = (e: FormEvent) => {
        e.preventDefault();
        if (!card) return;
        setBusy(true);
        setError(undefined);
        router.post(
            route('plans.request'),
            { plan: card.code, period: chosen },
            {
                preserveScroll: true,
                onSuccess: () => close(),
                onError: (errs) => setError(errs.plan ?? errs.period ?? Object.values(errs)[0]),
                onFinish: () => setBusy(false),
            },
        );
    };

    const name = card ? t(`plans.${card.code}`) : '';
    const ownPlan = !!card && !!viewer && viewer.plan === card.code;
    const block = ownPlan ? viewer.requestBlock : null;
    const toPassport = block === 'minor' || block === 'date_of_birth_required';

    return (
        <Shell open={card !== null && viewer !== null} onClose={close} title={name}>
            {card && viewer && !ownPlan ? (
                <>
                    <p role="note" className={note}>
                        {t(`pricing.wrong_role.${card.code}`)}
                        {viewer.isSponsor && (
                            <>
                                {' '}
                                {t('pricing.wrong_role.sponsor')}{' '}
                                <Link href={pagePath('sponsors')} className={linkBtn}>
                                    {t('nav.sponsors')}
                                </Link>
                            </>
                        )}
                    </p>
                    <div className="mt-5 flex justify-end">
                        <Dialog.Close type="button" className={btnGhost}>
                            {t('agents.contact.close')}
                        </Dialog.Close>
                    </div>
                </>
            ) : card && block ? (
                <>
                    <p role="note" className={note}>
                        {t(`pricing.errors.${block}`)}
                    </p>
                    <div className="mt-5 flex flex-wrap justify-end gap-2.5">
                        <Dialog.Close type="button" className={btnGhost}>
                            {t('agents.contact.close')}
                        </Dialog.Close>
                        {toPassport && (
                            <Link
                                href={`${pagePath('passport')}${block === 'date_of_birth_required' ? '?edit=1' : '?guardian=1'}`}
                                className={btnPitch}
                            >
                                {t('nav.passport')}
                            </Link>
                        )}
                    </div>
                </>
            ) : (
                card && (
                    <form onSubmit={send} className="mt-4 flex flex-col gap-3" noValidate>
                        <fieldset>
                            <legend className="text-sm font-semibold">{t('pricing.period_label')}</legend>
                            {periods.map((p) => {
                                const price = planPrice(card.code, p);
                                return (
                                    <label key={p} className="flex min-h-11 items-center gap-3 text-[15px]">
                                        <input
                                            type="radio"
                                            name="plan_period"
                                            className="accent-pitch size-5 shrink-0"
                                            checked={chosen === p}
                                            onChange={() => setChosen(p)}
                                        />
                                        <span>
                                            {p === 'yearly' ? t('pricing.yearly_free') : t('plan_periods.monthly')}
                                            {price && (
                                                <span className="text-mute block text-[13px]">
                                                    {f.xof(price)} /{t(p === 'yearly' ? 'pricing.unit.year' : 'pricing.unit.month')} · {f.eur(price)}
                                                </span>
                                            )}
                                        </span>
                                    </label>
                                );
                            })}
                        </fieldset>
                        <p className="text-mute text-[13px]">{t('pricing.request.text', { plan: name })}</p>
                        <FieldError message={error} />
                        <div className="mt-2 flex flex-wrap justify-end gap-2.5">
                            <Dialog.Close type="button" className={btnGhost}>
                                {t('passport.edit.cancel')}
                            </Dialog.Close>
                            <button type="submit" disabled={busy} className={card.popular ? btnSun : btnPitch}>
                                {t('pricing.request.send')}
                            </button>
                        </div>
                    </form>
                )
            )}
        </Shell>
    );
}

/** "Gift a plan": the design's panel, and the viewer's own gift requests (cancel each one). */
function GiftPanel({ viewer, onGift }: { viewer: Viewer | null; onGift: () => void }) {
    const t = useT();
    const f = useFormats();
    const [busy, setBusy] = useState<number | null>(null);
    const gifts = viewer?.gifts ?? [];

    const cancel = (gift: Gift) => {
        setBusy(gift.id);
        router.delete(route('plans.gift.cancel', gift.id), { preserveScroll: true, onFinish: () => setBusy(null) });
    };

    return (
        <section className={cn(panel, 'p-5')} aria-labelledby="plans-gift">
            <h2 id="plans-gift" className="text-[24px] leading-tight">
                {t('pricing.gift.title')}
            </h2>
            <p className="text-mute mt-1.5 text-sm">{t('pricing.gift.text')}</p>
            <button type="button" onClick={onGift} className={cn(btnSun, 'mt-3')}>
                {t('pricing.gift.button')}
            </button>
            {gifts.length > 0 && (
                <div className="mt-4">
                    <h3 className="text-[17px] font-bold">{t('pricing.gift.mine')}</h3>
                    <ul className="mt-1.5 flex flex-col">
                        {gifts.map((g) => (
                            <li
                                key={g.id}
                                className="border-line flex flex-wrap items-center justify-between gap-x-3 gap-y-1 border-t py-2 text-sm first:border-t-0"
                            >
                                <div className="min-w-0">
                                    <p className="flex flex-wrap items-center gap-2">
                                        {g.name !== null && (
                                            <span className="font-semibold break-words" dir="auto">
                                                {g.name}
                                            </span>
                                        )}
                                        {g.for_child && <span className={chip}>{t('pricing.gift.your_child')}</span>}
                                    </p>
                                    <p className="text-mute text-[13px]">
                                        {t('pricing.gift.length', { count: g.months })} ·{' '}
                                        {t('pricing.gift.asked_on', { date: f.date(g.requested_at) })}
                                    </p>
                                    <p className="text-mute text-[13px]">{t(`pricing.review.${g.status}`, { date: f.date(g.status_at) })}</p>
                                    {!g.link_counts && <p className="text-mute text-[13px]">{t('pricing.gift.ended')}</p>}
                                </div>
                                <button
                                    type="button"
                                    onClick={() => cancel(g)}
                                    disabled={busy === g.id}
                                    className={cn(linkBtn, 'min-h-11 disabled:opacity-60')}
                                >
                                    {t('pricing.gift.cancel')}
                                </button>
                            </li>
                        ))}
                    </ul>
                </div>
            )}
        </section>
    );
}

/**
 * "Gift Player Pro" (giftplayerproplans_popup.png): for the viewer's own child whose link counts, or for another player
 * the viewer declares 18 or over (name or number, never looked up). Records a request only: no payment field.
 */
function GiftDialog({ open, viewer, options, onClose }: { open: boolean; viewer: Viewer | null; options: Props['options']; onClose: () => void }) {
    const t = useT();
    const f = useFormats();
    const children = viewer?.children ?? [];
    // "child:<id>" for one of the viewer's children, "other" for another player.
    const [target, setTarget] = useState('other');
    const [recipient, setRecipient] = useState('');
    const [adult, setAdult] = useState(false);
    const [months, setMonths] = useState(options.giftMonths[0] ?? 3);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const [shown, setShown] = useState(false);
    if (open !== shown) {
        setShown(open);
        if (open) {
            setTarget(children.length > 0 ? `child:${children[0].id}` : 'other');
            setRecipient('');
            setAdult(false);
            setMonths(options.giftMonths[0] ?? 3);
            setErrors({});
        }
    }
    const forChild = target.startsWith('child:');

    const close = () => {
        setShown(false);
        onClose();
    };

    const send = (e: FormEvent) => {
        e.preventDefault();
        setBusy(true);
        setErrors({});
        router.post(
            route('plans.gift'),
            forChild ? { for: 'child', child_id: Number(target.slice(6)), months } : { for: 'other', recipient, adult, months },
            {
                preserveScroll: true,
                onSuccess: () => close(),
                onError: (errs) => setErrors(errs),
                onFinish: () => setBusy(false),
            },
        );
    };

    const general = errors.gift ?? errors.for ?? errors.child_id;

    return (
        <Shell open={open} onClose={close} title={t('pricing.gift.button')}>
            {!viewer ? (
                <>
                    <p className="mt-4">{t('pricing.gift.guest')}</p>
                    <div className="mt-5 flex flex-wrap justify-end gap-2.5">
                        <Dialog.Close type="button" className={btnGhost}>
                            {t('passport.edit.cancel')}
                        </Dialog.Close>
                        <button
                            type="button"
                            onClick={() => {
                                close();
                                openAuthDialog('signin');
                            }}
                            className={btnPitch}
                        >
                            {t('opportunities.card.sign_in')}
                        </button>
                    </div>
                </>
            ) : viewer.giftBlock ? (
                <>
                    <p role="note" className={note}>
                        {t(`pricing.errors.${viewer.giftBlock}`)}
                    </p>
                    <div className="mt-5 flex flex-wrap justify-end gap-2.5">
                        <Dialog.Close type="button" className={btnGhost}>
                            {t('agents.contact.close')}
                        </Dialog.Close>
                        {viewer.giftBlock === 'date_of_birth_required' && (
                            <Link href={`${pagePath('passport')}?edit=1`} className={btnPitch}>
                                {t('nav.passport')}
                            </Link>
                        )}
                    </div>
                </>
            ) : (
                <form onSubmit={send} className="mt-4 flex flex-col gap-3" noValidate>
                    {children.length > 0 && (
                        <fieldset>
                            <legend className="text-sm font-semibold">{t('pricing.gift.for')}</legend>
                            {[...children.map((c) => `child:${c.id}`), 'other'].map((value) => {
                                const child = children.find((c) => `child:${c.id}` === value);
                                return (
                                    <label key={value} className="flex min-h-11 items-center gap-3 text-[15px]">
                                        <input
                                            type="radio"
                                            name="gift_for"
                                            className="accent-pitch size-5 shrink-0"
                                            checked={target === value}
                                            onChange={() => setTarget(value)}
                                        />
                                        <span dir="auto">
                                            {child ? t('pricing.gift.for_child', { name: child.name ?? '' }) : t('pricing.gift.for_other')}
                                        </span>
                                    </label>
                                );
                            })}
                        </fieldset>
                    )}
                    {!forChild && (
                        <>
                            <label className="flex flex-col gap-1 text-sm font-semibold">
                                {t('pricing.gift.recipient')}
                                <input
                                    className={inputClass}
                                    value={recipient}
                                    onChange={(e) => setRecipient(e.target.value)}
                                    maxLength={options.maxRecipient}
                                    autoComplete="off"
                                    dir="auto"
                                    aria-invalid={!!errors.recipient}
                                />
                            </label>
                            <FieldError message={errors.recipient} />
                            <label className="flex min-h-11 items-center gap-3 text-[15px]">
                                <input
                                    type="checkbox"
                                    className="accent-pitch size-5 shrink-0"
                                    checked={adult}
                                    onChange={(e) => setAdult(e.target.checked)}
                                />
                                {t('pricing.gift.adult')}
                            </label>
                            <p className="text-mute text-[13px]">{t('pricing.gift.minor_hint')}</p>
                            <FieldError message={errors.adult} />
                        </>
                    )}
                    <label className="flex flex-col gap-1 text-sm font-semibold">
                        {t('pricing.gift.months')}
                        <select
                            className={inputClass}
                            value={months}
                            onChange={(e) => setMonths(Number(e.target.value))}
                            aria-invalid={!!errors.months}
                        >
                            {options.giftMonths.map((m) => {
                                const price = giftPrice(m);
                                return (
                                    <option key={m} value={m}>
                                        {[t('pricing.gift.length', { count: m }), ...(price ? [f.xof(price), f.eur(price)] : [])].join(' · ')}
                                    </option>
                                );
                            })}
                        </select>
                    </label>
                    <FieldError message={errors.months} />
                    <p className="text-mute text-[13px]">{t('pricing.gift.note')}</p>
                    <FieldError message={general} />
                    <div className="mt-2 flex flex-wrap justify-end gap-2.5">
                        <Dialog.Close type="button" className={btnGhost}>
                            {t('passport.edit.cancel')}
                        </Dialog.Close>
                        <button type="submit" disabled={busy} className={btnSun}>
                            {t('pricing.request.send')}
                        </button>
                    </div>
                </form>
            )}
        </Shell>
    );
}
