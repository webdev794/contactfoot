import { AdminShell, DecisionDialog, DecisionLine, isolate, sub, tag, type AdminFrame, type DecisionDone } from '@/components/admin/admin-shell';
import { fieldLabel, linkBtn, panel } from '@/components/network/directory';
import { btnGhost, btnPitch, btnSun } from '@/components/opportunities/offer-card';
import { CountryOptions, FieldError, inputClass } from '@/components/passport/fields';
import { NewTabLink } from '@/components/site/new-tab-link';
import { useLocale, useT, type TFunction } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { cn } from '@/lib/utils';
import { Link, router } from '@inertiajs/react';
import * as Dialog from '@radix-ui/react-dialog';
import { relativeTime, shortDate } from '@shared/i18n';
import { checkOffer } from '@shared/offerChecker';
import { FormEvent, useMemo, useState } from 'react';

/**
 * Administration › Web offers (decisions.md 2026-12-31, client request 2026-12-17): offers the team found on other sites
 * (LinkedIn, club sites…). The team pastes the announcement's https link and copies what it says into the fields a club
 * fills on My posted offers, plus who posted it (free text, never a Contactfoot club) and its check that the announcement
 * asks no money. Saved as a draft or published at once, edited, published again, taken off the board or removed with a
 * reason for the team (Admin\WebOffersController, Offer model methods with audit_log). Opportunities shows them with the
 * tag "Found on the web, not verified" and "Apply on the original site"; never to players under 18 or without a date of
 * birth. Filling the form from the link with AI comes later (Q15: the form says so).
 */
type Status = 'draft' | 'published' | 'closed' | 'hidden' | 'removed';
type State = 'draft' | 'open' | 'expired' | 'closed' | 'hidden' | 'removed';
type Role = 'player' | 'coach';

interface WebOffer {
    id: number;
    version: string;
    status: Status;
    /** On the board: published and open, or published but past its deadline (expired). */
    state: State;
    organisation: string;
    source_url: string;
    host: string | null;
    role: Role;
    type: string;
    position: string | null;
    country: string;
    city: string | null;
    level: string | null;
    league: string | null;
    age_min: number | null;
    age_max: number | null;
    requirement: string | null;
    description: string | null;
    deadline: string | null;
    free_trial_declared: boolean;
    is_womens: boolean;
    is_example: boolean;
    published_at: string | null;
    updated_at: string | null;
    author: string | null;
    /** Why a draft or an offer taken off the board can't be published now (Offer::webPublishBlockReason), else null. */
    publish_block: string | null;
    /** The team's latest decision on it (taken off the board, removed) with its reason. */
    decision: { decision: string; reason: string | null; at: string | null } | null;
    open_reports: number;
    /** Its card on Opportunities while guests see it there. */
    link: string | null;
}

interface Options {
    statuses: Status[];
    types: string[];
    levels: string[];
    positions: Record<Role, string[]>;
    countries: { code: string; continent: string }[];
    continents: string[];
    minAge: number;
    maxAge: number;
    maxDescription: number;
    maxShort: number;
    maxOrganisation: number;
    maxUrl: number;
    today: string;
    maxDeadline: string;
    maxList: number;
    maxReason: number;
    minReason: number;
}

interface Props extends AdminFrame {
    offers: WebOffer[];
    total: number;
    filters: { status: Status | null };
    options: Options;
}

type Action = 'publish' | 'unpublish' | 'remove';

/** A type (not an interface), so the form data can be sent as it is. */
type FormData = {
    source_url: string;
    organisation: string;
    role: Role;
    type: string;
    position: string;
    country: string;
    city: string;
    level: string;
    league: string;
    age_min: string;
    age_max: string;
    requirement: string;
    description: string;
    deadline: string;
    free_trial_declared: boolean;
    is_womens: boolean;
};

const stateTag: Record<State, string> = {
    draft: 'bg-soft',
    open: 'bg-mint text-[#0b5d3b]',
    expired: 'bg-line text-ink',
    closed: 'bg-line text-ink',
    hidden: 'bg-alert/15 text-alert',
    removed: 'bg-alert/15 text-alert',
};

/** The text of a refused publishing rule (OfferNotPublishable reasons, as the server answers them). */
function blockKey(reason: string): string {
    switch (reason) {
        case 'deadline_missing':
        case 'deadline_passed':
        case 'description_required':
            return `club_offers.errors.${reason}`;
        case 'free_trial_not_declared':
            return 'admin.web_offers.errors.free_trial';
        case 'asks_for_money':
        case 'guarantee':
        case 'outside_contact':
            return `admin.web_offers.errors.${reason}`;
        case 'source_invalid':
            return 'admin.web_offers.errors.link';
        default:
            return 'admin.errors.changed';
    }
}

/** "Striker · Harbourside Athletic": what the offer is and who posted it (typed text isolated). */
function offerName(o: WebOffer, labels: ReturnType<typeof useLabels>): string {
    return [o.position ? labels.position(o.position) : labels.offerType(o.type), o.organisation ? isolate(o.organisation) : '']
        .filter(Boolean)
        .join(' · ');
}

function agesText(t: TFunction, min: number | null, max: number | null): string | null {
    if (min !== null && max !== null) return t('opportunities.ages', { min, max });
    if (min !== null) return t('opportunities.ages_from', { min });
    if (max !== null) return t('opportunities.ages_to', { max });
    return null;
}

export default function AdminWebOffers(props: Props) {
    const t = useT();
    const { number, intl, locale } = useLocale();
    const labels = useLabels();
    const { offers, total, filters, options } = props;
    // The form: a new offer (offer null) or the one being edited.
    const [form, setForm] = useState<{ offer: WebOffer | null } | null>(null);
    const [pending, setPending] = useState<{ offer: WebOffer; action: Action } | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const filter = (status: Status | null) => {
        router.get(route('admin.web_offers', status ? { status } : {}), {}, { preserveScroll: true, preserveState: true });
    };

    /** Publish, take off the board or remove (a popup): a refused reason stays in the popup, anything else shows on the offer. */
    const send = (p: NonNullable<typeof pending>, reason: string | null, done: DecisionDone) => {
        const key = `offer-${p.offer.id}`;
        setErrors((e) => ({ ...e, [key]: '' }));
        router.post(
            route(`admin.web_offers.${p.action}`, { offer: p.offer.id }),
            { version: p.offer.version, ...(reason !== null ? { reason } : {}) },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => done.onSuccess(),
                onError: (e) => {
                    if (e.reason) {
                        done.onError(e.reason);
                        return;
                    }
                    done.onSuccess();
                    setErrors((all) => ({ ...all, [key]: e.offer ?? Object.values(e)[0] ?? 'admin.errors.changed' }));
                },
                onFinish: () => done.onFinish(),
            },
        );
    };

    const what = pending ? offerName(pending.offer, labels) : '';

    return (
        <AdminShell tab="web_offers" frame={props}>
            <section className={cn(panel, 'flex flex-wrap items-start justify-between gap-3')} aria-labelledby="admin-web-offers-title">
                <div className="min-w-0 flex-1 basis-80">
                    <h2 id="admin-web-offers-title" className={sub}>
                        {t('admin.web_offers.title')} ({number(total)})
                    </h2>
                    <p className="text-mute mt-1 max-w-[80ch] text-sm">{t('admin.web_offers.intro')}</p>
                </div>
                <button type="button" className={btnSun} onClick={() => setForm({ offer: null })}>
                    {t('admin.web_offers.add')}
                </button>
            </section>

            <div className="mt-4 flex flex-wrap gap-3">
                <label className={cn(fieldLabel, 'min-w-0 flex-1 basis-48 sm:flex-none')}>
                    {t('admin.web_offers.status_label')}
                    <select className={inputClass} value={filters.status ?? ''} onChange={(e) => filter((e.target.value || null) as Status | null)}>
                        <option value="">{t('admin.web_offers.all')}</option>
                        {options.statuses.map((s) => (
                            <option key={s} value={s}>
                                {t(`admin.web_offers.status.${s}`)}
                            </option>
                        ))}
                    </select>
                </label>
            </div>

            <div className="mt-4" aria-live="polite">
                {offers.length === 0 ? (
                    <p className={cn(panel, 'text-mute')}>{filters.status ? t('admin.web_offers.none_filtered') : t('admin.web_offers.none')}</p>
                ) : (
                    <ul className="flex flex-col gap-3">
                        {offers.map((o) => {
                            const titleId = `admin-web-offer-${o.id}`;
                            const place = [o.city ? isolate(o.city) : '', labels.country(o.country)].filter(Boolean).join(', ');
                            const meta = [
                                t(`roles.${o.role}`),
                                labels.offerType(o.type),
                                place,
                                o.league ? isolate(o.league) : o.level ? labels.level(o.level) : '',
                                agesText(t, o.age_min, o.age_max),
                                o.deadline ? `${t('opportunities.closes')} ${shortDate(o.deadline, intl)}` : '',
                            ].filter(Boolean);
                            const editable = o.status !== 'removed';
                            return (
                                <li key={o.id}>
                                    <article className={cn(panel, 'flex flex-col gap-2')} aria-labelledby={titleId}>
                                        <p className="flex flex-wrap items-center gap-2">
                                            <span className={cn(tag, stateTag[o.state])}>{t(`admin.web_offers.state.${o.state}`)}</span>
                                            {o.is_example && <span className={tag}>{t('news.example')}</span>}
                                            {o.is_womens && <span className={tag}>{t('opportunities.tag.womens')}</span>}
                                            {o.host && (
                                                <span className="text-mute text-sm">
                                                    <bdi dir="ltr">{o.host}</bdi>
                                                </span>
                                            )}
                                        </p>
                                        <h3 id={titleId} className="text-[19px] leading-tight break-words" dir="auto">
                                            {offerName(o, labels)}
                                        </h3>
                                        <p className="text-mute flex flex-wrap gap-x-3 text-sm break-words">
                                            {meta.map((m, i) => (
                                                <span key={i}>{m}</span>
                                            ))}
                                        </p>
                                        <p className="text-mute text-sm break-words">
                                            {[
                                                o.published_at
                                                    ? t('admin.news.published_on', { date: shortDate(o.published_at, intl) })
                                                    : t('admin.news.never_published'),
                                                o.updated_at ? t('admin.news.updated', { when: relativeTime(o.updated_at, locale) }) : '',
                                                o.author ? t('admin.news.by', { name: isolate(o.author) }) : '',
                                            ]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        </p>
                                        {o.state === 'hidden' && (
                                            <p className="bg-alert/10 rounded-[10px] p-2.5 text-sm">
                                                {t('admin.web_offers.hidden_note')}{' '}
                                                <Link href={route('admin.reports', { type: 'offers' })} className={linkBtn}>
                                                    {t('admin.web_offers.to_reports')}
                                                </Link>
                                            </p>
                                        )}
                                        {o.open_reports > 0 && o.state !== 'hidden' && (
                                            <p className="text-sm">
                                                {t('admin.web_offers.reports_waiting', { count: number(o.open_reports) })}{' '}
                                                <Link href={route('admin.reports', { type: 'offers' })} className={linkBtn}>
                                                    {t('admin.web_offers.to_reports')}
                                                </Link>
                                            </p>
                                        )}
                                        {o.publish_block && (
                                            <p className="bg-sun/30 rounded-[10px] p-2.5 text-sm">
                                                <b>{t('admin.web_offers.cannot_publish')}</b> {t(blockKey(o.publish_block))}
                                            </p>
                                        )}
                                        {o.decision && (o.status === 'closed' || o.status === 'removed') && (
                                            <DecisionLine on={o.decision.at} by={null} reason={o.decision.reason} />
                                        )}
                                        <FieldError message={errors[`offer-${o.id}`] || undefined} />
                                        <div className="flex flex-wrap items-center gap-2">
                                            {editable && (
                                                <button
                                                    type="button"
                                                    className={btnGhost}
                                                    aria-describedby={titleId}
                                                    onClick={() => setForm({ offer: o })}
                                                >
                                                    {t('admin.web_offers.edit')}
                                                </button>
                                            )}
                                            {(o.status === 'draft' || o.status === 'closed') && (
                                                <button
                                                    type="button"
                                                    className={btnPitch}
                                                    aria-describedby={titleId}
                                                    onClick={() => setPending({ offer: o, action: 'publish' })}
                                                >
                                                    {t('admin.web_offers.publish')}
                                                </button>
                                            )}
                                            {o.status === 'published' && (
                                                <button
                                                    type="button"
                                                    className={btnGhost}
                                                    aria-describedby={titleId}
                                                    onClick={() => setPending({ offer: o, action: 'unpublish' })}
                                                >
                                                    {t('admin.web_offers.unpublish')}
                                                </button>
                                            )}
                                            {editable && (
                                                <button
                                                    type="button"
                                                    className={cn(btnGhost, 'text-alert')}
                                                    aria-describedby={titleId}
                                                    onClick={() => setPending({ offer: o, action: 'remove' })}
                                                >
                                                    {t('admin.web_offers.remove')}
                                                </button>
                                            )}
                                            {o.link && (
                                                <NewTabLink
                                                    href={o.link}
                                                    rel="noopener"
                                                    newTabLabel={t('opportunities.web.new_tab')}
                                                    className={cn(linkBtn, 'inline-flex min-h-11 items-center px-2')}
                                                    aria-describedby={titleId}
                                                >
                                                    {t('admin.web_offers.open_board')}
                                                </NewTabLink>
                                            )}
                                            {o.source_url && (
                                                <NewTabLink
                                                    href={o.source_url}
                                                    rel="noopener noreferrer nofollow"
                                                    newTabLabel={t('opportunities.web.new_tab')}
                                                    className={cn(linkBtn, 'inline-flex min-h-11 items-center px-2')}
                                                    aria-describedby={titleId}
                                                >
                                                    {t('admin.web_offers.open_original')}
                                                </NewTabLink>
                                            )}
                                        </div>
                                    </article>
                                </li>
                            );
                        })}
                    </ul>
                )}
                {total > offers.length && <p className="text-mute mt-2 text-sm">{t('admin.web_offers.first', { shown: number(options.maxList) })}</p>}
            </div>

            <WebOfferDialog
                key={form ? (form.offer?.id ?? 'new') : 'closed'}
                open={form !== null}
                offer={form?.offer ?? null}
                options={options}
                onClose={() => setForm(null)}
            />

            <DecisionDialog
                open={pending !== null}
                title={pending ? t(`admin.web_offers.${pending.action}_title`, { what }) : ''}
                text={pending ? t(`admin.web_offers.${pending.action}_text`) : ''}
                reasonHint={pending && pending.action !== 'publish' ? t('admin.reason.hint_team') : undefined}
                confirmLabel={pending ? t(`admin.web_offers.${pending.action}`) : ''}
                danger={pending?.action === 'remove'}
                limits={{ minReason: options.minReason, maxReason: options.maxReason }}
                onSubmit={(reason, done) => pending && send(pending, reason, done)}
                onClose={() => setPending(null)}
            />
        </AdminShell>
    );
}

function initial(offer: WebOffer | null): FormData {
    return {
        source_url: offer?.source_url ?? '',
        organisation: offer?.organisation ?? '',
        role: offer?.role ?? 'player',
        type: offer?.type ?? 'trial',
        position: offer?.position ?? '',
        country: offer?.country ?? '',
        city: offer?.city ?? '',
        level: offer?.level ?? '',
        league: offer?.league ?? '',
        age_min: offer?.age_min != null ? String(offer.age_min) : '',
        age_max: offer?.age_max != null ? String(offer.age_max) : '',
        requirement: offer?.requirement ?? '',
        description: offer?.description ?? '',
        deadline: offer?.deadline ?? '',
        free_trial_declared: offer?.free_trial_declared ?? false,
        is_womens: offer?.is_womens ?? false,
    };
}

/**
 * Add or edit a web offer: the announcement's link and who posted it, then the fields of My posted offers' form. A new offer
 * is saved as a draft or published at once; a published one stays online only if the publishing rules still hold.
 */
function WebOfferDialog({ open, offer, options, onClose }: { open: boolean; offer: WebOffer | null; options: Options; onClose: () => void }) {
    const t = useT();
    const { number } = useLocale();
    const labels = useLabels();
    const [data, setData] = useState<FormData>(() => initial(offer));
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const [warned, setWarned] = useState(false);
    const published = offer?.status === 'published';
    const playerTypes = options.types.filter((x) => x !== 'coaching_job');

    // Rule-based warning signs in the texts players will read (packages/shared/src/offerChecker.ts), not AI: as on My
    // posted offers. The server refuses money requests, guarantees and outside contacts when the offer goes online.
    const checked = `${data.organisation}\n${data.city}\n${data.league}\n${data.requirement}\n${data.description}`;
    const flags = useMemo(() => checkOffer(checked).flags, [checked]);

    const set = <K extends keyof FormData>(key: K, value: FormData[K]) => {
        setData((d) => ({ ...d, [key]: value }));
        if (['organisation', 'city', 'league', 'requirement', 'description'].includes(key)) setWarned(false);
    };
    const setRole = (role: Role) =>
        setData((d) => ({
            ...d,
            role,
            type: role === 'coach' ? 'coaching_job' : d.type === 'coaching_job' ? 'trial' : d.type,
            position: options.positions[role].includes(d.position) ? d.position : '',
        }));

    const submit = (publish: boolean) => (e?: FormEvent) => {
        e?.preventDefault();
        // Going online with warning signs: show them first, go ahead only on the second click.
        if ((publish || published) && flags.length > 0 && !warned) {
            setWarned(true);
            return;
        }
        setBusy(true);
        setErrors({});
        const payload = {
            ...data,
            position: data.position || null,
            level: data.level || null,
            age_min: data.age_min === '' ? null : Number(data.age_min),
            age_max: data.age_max === '' ? null : Number(data.age_max),
            deadline: data.deadline || null,
            ...(offer ? { version: offer.version } : { publish }),
        };
        router.post(offer ? route('admin.web_offers.update', { offer: offer.id }) : route('admin.web_offers.store'), payload, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => onClose(),
            onError: (errs) => setErrors(errs),
            onFinish: () => setBusy(false),
        });
    };

    const count = (value: string, max: number) => (
        <span className="text-mute text-[13px] font-normal">{t('admin.reason.count', { count: value.length, max: number(max) })}</span>
    );

    return (
        <Dialog.Root open={open} onOpenChange={(o) => !o && onClose()}>
            <Dialog.Portal>
                <Dialog.Overlay className="fixed inset-0 z-50 bg-[rgba(5,20,12,.6)]" />
                <Dialog.Content
                    aria-describedby={undefined}
                    className="bg-surface text-ink fixed top-1/2 left-1/2 z-50 max-h-[92vh] w-[min(760px,94vw)] -translate-x-1/2 -translate-y-1/2 overflow-y-auto rounded-2xl p-[22px] shadow-xl"
                >
                    <Dialog.Title className="font-display text-[28px] leading-tight font-extrabold break-words">
                        {offer ? t('admin.web_offers.edit_title') : t('admin.web_offers.add_title')}
                    </Dialog.Title>
                    <p className="text-mute mt-1.5 text-sm">{t('admin.web_offers.form_intro')}</p>
                    <form onSubmit={submit(false)} className="mt-4 grid grid-cols-1 gap-3 sm:grid-cols-2" noValidate>
                        <label className={cn(fieldLabel, 'sm:col-span-2')}>
                            {t('admin.web_offers.link')}
                            <input
                                className={inputClass}
                                type="url"
                                inputMode="url"
                                dir="ltr"
                                placeholder="https://"
                                value={data.source_url}
                                maxLength={options.maxUrl}
                                required
                                onChange={(e) => set('source_url', e.target.value)}
                                aria-invalid={!!errors.source_url}
                            />
                            <span className="text-mute text-[13px] font-normal">{t('admin.web_offers.link_hint')}</span>
                            <FieldError message={errors.source_url} />
                        </label>
                        <p className="bg-soft rounded-[10px] p-2.5 text-[13px] sm:col-span-2">{t('admin.web_offers.ai_later')}</p>
                        <label className={cn(fieldLabel, 'sm:col-span-2')}>
                            <span className="flex flex-wrap justify-between gap-2">
                                {t('admin.web_offers.organisation')} {count(data.organisation, options.maxOrganisation)}
                            </span>
                            <input
                                className={inputClass}
                                value={data.organisation}
                                maxLength={options.maxOrganisation}
                                dir="auto"
                                required
                                onChange={(e) => set('organisation', e.target.value)}
                                aria-invalid={!!errors.organisation}
                            />
                            <span className="text-mute text-[13px] font-normal">{t('admin.web_offers.organisation_hint')}</span>
                            <FieldError message={errors.organisation} />
                        </label>

                        <fieldset className="sm:col-span-2">
                            <legend className="text-sm font-semibold">{t('club_offers.form.for')}</legend>
                            <div className="mt-1 flex gap-2">
                                {(['player', 'coach'] as const).map((r) => (
                                    <label
                                        key={r}
                                        className={cn(
                                            'border-line flex min-h-11 flex-1 cursor-pointer items-center justify-center gap-2 rounded-[10px] border px-3 font-semibold',
                                            data.role === r && 'border-pitch bg-mint/60',
                                        )}
                                    >
                                        <input
                                            type="radio"
                                            name="role"
                                            value={r}
                                            checked={data.role === r}
                                            onChange={() => setRole(r)}
                                            className="size-4"
                                        />
                                        {t(`roles.${r}`)}
                                    </label>
                                ))}
                            </div>
                            <FieldError message={errors.role} />
                        </fieldset>

                        <label className={fieldLabel}>
                            {t('club_offers.form.type')}
                            <select
                                value={data.type}
                                onChange={(e) => set('type', e.target.value)}
                                className={inputClass}
                                disabled={data.role === 'coach'}
                            >
                                {(data.role === 'coach' ? ['coaching_job'] : playerTypes).map((x) => (
                                    <option key={x} value={x}>
                                        {labels.offerType(x)}
                                    </option>
                                ))}
                            </select>
                            <FieldError message={errors.type} />
                        </label>
                        <label className={fieldLabel}>
                            {t('club_offers.form.position')}
                            <select value={data.position} onChange={(e) => set('position', e.target.value)} className={inputClass}>
                                <option value="">{t('virtual_trials.any_position')}</option>
                                {options.positions[data.role].map((p) => (
                                    <option key={p} value={p}>
                                        {labels.position(p)}
                                    </option>
                                ))}
                            </select>
                            <FieldError message={errors.position} />
                        </label>

                        <label className={fieldLabel}>
                            {t('club_offers.form.country')}
                            <select
                                value={data.country}
                                onChange={(e) => set('country', e.target.value)}
                                className={inputClass}
                                required
                                aria-invalid={!!errors.country}
                            >
                                <option value="">{t('agents.edit.choose')}</option>
                                <CountryOptions options={options} />
                            </select>
                            <FieldError message={errors.country} />
                        </label>
                        <label className={fieldLabel}>
                            {t('club_offers.form.city')}
                            <input
                                value={data.city}
                                onChange={(e) => set('city', e.target.value)}
                                maxLength={options.maxShort}
                                dir="auto"
                                className={inputClass}
                            />
                            <FieldError message={errors.city} />
                        </label>

                        <label className={fieldLabel}>
                            {t('club_offers.form.level')}
                            <select value={data.level} onChange={(e) => set('level', e.target.value)} className={inputClass}>
                                <option value="">—</option>
                                {options.levels.map((l) => (
                                    <option key={l} value={l}>
                                        {labels.level(l)}
                                    </option>
                                ))}
                            </select>
                            <FieldError message={errors.level} />
                        </label>
                        <label className={fieldLabel}>
                            {t('club_offers.form.league')}
                            <input
                                value={data.league}
                                onChange={(e) => set('league', e.target.value)}
                                maxLength={options.maxShort}
                                placeholder={t('club_offers.form.league_example')}
                                dir="auto"
                                className={inputClass}
                            />
                            <FieldError message={errors.league} />
                        </label>

                        <div className="grid grid-cols-2 gap-3">
                            <label className={fieldLabel}>
                                {t('virtual_trials.form.age_min')}
                                <input
                                    type="number"
                                    min={options.minAge}
                                    max={options.maxAge}
                                    value={data.age_min}
                                    onChange={(e) => set('age_min', e.target.value)}
                                    aria-describedby="web-offer-age-hint"
                                    className={inputClass}
                                />
                            </label>
                            <label className={fieldLabel}>
                                {t('virtual_trials.form.age_max')}
                                <input
                                    type="number"
                                    min={options.minAge}
                                    max={options.maxAge}
                                    value={data.age_max}
                                    onChange={(e) => set('age_max', e.target.value)}
                                    aria-describedby="web-offer-age-hint"
                                    className={inputClass}
                                />
                            </label>
                            <p id="web-offer-age-hint" className="text-mute col-span-2 text-[13px]">
                                {t('admin.web_offers.age_hint')}
                            </p>
                            <div className="col-span-2">
                                <FieldError message={errors.age_min ?? errors.age_max} />
                            </div>
                        </div>
                        <label className={fieldLabel}>
                            {t('club_offers.form.deadline')}
                            <input
                                type="date"
                                min={options.today}
                                max={options.maxDeadline}
                                value={data.deadline}
                                onChange={(e) => set('deadline', e.target.value)}
                                className={inputClass}
                            />
                            <FieldError message={errors.deadline} />
                        </label>

                        <label className={cn(fieldLabel, 'sm:col-span-2')}>
                            {t('club_offers.form.requirement')}
                            <input
                                value={data.requirement}
                                onChange={(e) => set('requirement', e.target.value)}
                                maxLength={options.maxShort}
                                placeholder={t('club_offers.form.requirement_example')}
                                dir="auto"
                                className={inputClass}
                            />
                            <FieldError message={errors.requirement} />
                        </label>

                        <label className={cn(fieldLabel, 'sm:col-span-2')}>
                            <span className="flex flex-wrap justify-between gap-2">
                                {t('club_offers.form.description')} {count(data.description, options.maxDescription)}
                            </span>
                            <textarea
                                value={data.description}
                                onChange={(e) => set('description', e.target.value)}
                                rows={6}
                                maxLength={options.maxDescription}
                                placeholder={t('club_offers.form.description_hint')}
                                className={cn(inputClass, 'min-h-32')}
                                dir="auto"
                            />
                            <FieldError message={errors.description} />
                        </label>

                        {flags.length > 0 && (
                            <div role="status" className={cn('rounded-[10px] p-3 text-sm sm:col-span-2', warned ? 'bg-alert/15' : 'bg-sun/30')}>
                                <b>{t('club_offers.checker.title')}</b>
                                <ul className="mt-1 list-disc ps-5">
                                    {flags.map((f) => (
                                        <li key={f}>{t(`opportunities.checker.flags.${f}`)}</li>
                                    ))}
                                </ul>
                                <p className="mt-1">{warned ? t('admin.web_offers.checker_confirm') : t('admin.web_offers.checker_advice')}</p>
                            </div>
                        )}

                        <label className="flex items-start gap-2 text-sm sm:col-span-2">
                            <input
                                type="checkbox"
                                checked={data.is_womens}
                                onChange={(e) => set('is_womens', e.target.checked)}
                                className="mt-1 size-4"
                            />
                            <span>{t('opportunities.tag.womens')}</span>
                        </label>
                        {/* The check's error right after its box (B312). */}
                        <div className="sm:col-span-2">
                            <label className="flex items-start gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    checked={data.free_trial_declared}
                                    onChange={(e) => set('free_trial_declared', e.target.checked)}
                                    className="mt-1 size-4"
                                    aria-invalid={!!errors.free_trial_declared}
                                />
                                <span>{t('admin.web_offers.free')}</span>
                            </label>
                            <FieldError message={errors.free_trial_declared} />
                        </div>
                        <p className="text-mute text-[13px] sm:col-span-2">{t('admin.web_offers.publish_rules')}</p>

                        {/* A refused rule of the whole offer (changed meanwhile, the checker): no single field. */}
                        <div className="sm:col-span-2">
                            <FieldError message={errors.offer} />
                        </div>
                        <div className="flex flex-wrap justify-end gap-2.5 sm:col-span-2">
                            <Dialog.Close type="button" className={btnGhost}>
                                {t('admin.cancel')}
                            </Dialog.Close>
                            {offer ? (
                                <button type="submit" disabled={busy} className={btnSun}>
                                    {published && warned ? t('club_offers.checker.save_anyway') : t('admin.web_offers.save')}
                                </button>
                            ) : (
                                <>
                                    <button type="submit" disabled={busy} className={btnGhost}>
                                        {t('admin.web_offers.save_draft')}
                                    </button>
                                    <button type="button" disabled={busy} className={btnSun} onClick={() => submit(true)()}>
                                        {warned ? t('club_offers.checker.publish_anyway') : t('admin.web_offers.save_publish')}
                                    </button>
                                </>
                            )}
                        </div>
                    </form>
                </Dialog.Content>
            </Dialog.Portal>
        </Dialog.Root>
    );
}
