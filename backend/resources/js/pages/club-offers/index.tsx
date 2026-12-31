import { SaverVideo } from '@/components/media/saver-video';
import { PlayerAvatar } from '@/components/network/player-avatar';
import { btnGhost, btnPitch, btnSun } from '@/components/opportunities/offer-card';
import { CountryOptions, FieldError, inputClass } from '@/components/passport/fields';
import { openAuthDialog } from '@/components/site/account-menu';
import { MessageButton } from '@/components/site/message-button';
import { NewTabLink } from '@/components/site/new-tab-link';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import { useScrollIntoView } from '@/hooks/use-scroll-into-view';
import SiteLayout from '@/layouts/site-layout';
import { ageRangeVariant } from '@/lib/age-range';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { pagePath } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { shortDate } from '@shared/i18n';
import { checkOffer } from '@shared/offerChecker';
import { MessageCircle, MessageCircleOff, Play } from 'lucide-react';
import { FormEvent, useEffect, useMemo, useRef, useState } from 'react';

type Mode = 'guest' | 'club' | 'other';
type OfferState = 'draft' | 'open' | 'expired' | 'club_not_verified' | 'closed' | 'hidden_club' | 'under_review' | 'removed';
type Role = 'player' | 'coach';

interface ClubInfo {
    id: number;
    name: string;
    country: string;
    city: string | null;
    level: string | null;
    league: string | null;
    is_womens: boolean;
    verified: boolean;
    verification: string;
    /** The reason the Contactfoot team gave when it refused to verify the club (Administration), else null. */
    refused_reason: string | null;
    /** The club's proof documents with the team's decision on each (2026-12-29). */
    documents: ClubDoc[];
    /** Its staff may send a new proof document (not verified, account not suspended; decisions.md 2026-12-31). */
    can_send: boolean;
}

/** One proof document as the club's staff see it: opened by id (ClubDocumentsController), the decision and the reason. */
interface ClubDoc {
    id: number;
    type: string;
    name: string;
    uploaded_on: string | null;
    missing: boolean;
    can_open: boolean;
    decision: 'pending' | 'approved' | 'rejected';
    reason: string | null;
    decided_on: string | null;
}

interface Offer {
    id: number;
    club_id: number;
    club: string | null;
    club_verified: boolean;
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
    status: string;
    state: OfferState;
    published_at: string | null;
    applications: number;
    new_applications: number;
    can_edit: boolean;
    can_publish: boolean;
    publish_block: string | null;
    can_close: boolean;
    can_delete: boolean;
}

interface Applicant {
    id: number;
    status: string;
    sent_at: string | null;
    changed_at: string | null;
    message: string | null;
    applicant: {
        name: string | null;
        role: string | null;
        /** The viewer's short-lived link to the profile photo, or null (no picture shown). */
        photo: string | null;
        age: number | null;
        minor: boolean;
        guardian_copied: boolean;
        position: string | null;
        country: string | null;
    };
    match: number | null;
    /** url, low_url (data saver) and size: VideoStorage::playback. */
    video: { title: string | null; url: string | null; low_url: string | null; size: number | null } | null;
    video_hidden: boolean;
    /** "Message": the conversation about this application the viewer can open (reused), and why the Messages rules refuse it now (messages.errors.*). */
    messaging: { conversation: number | null; block: string | null };
}

interface Options {
    types: string[];
    levels: string[];
    positions: Record<Role, string[]>;
    countries: { code: string; continent: string }[];
    continents: string[];
    statuses: string[];
    minAge: number;
    maxAge: number;
    maxDescription: number;
    maxShort: number;
    today: string;
    maxDeadline: string;
    /** Verification documents a club sends (decisions.md 2026-12-31): types, file size limit (KB), most per club. */
    documentTypes: string[];
    maxDocumentKb: number;
    maxDocuments: number;
}

interface Props {
    stats: { open_offers: number; countries_covered: number; new_today: number };
    mode: Mode;
    role: string | null;
    clubs: ClubInfo[];
    offers: Offer[];
    selectedId: number | null;
    /** messaging_blocked (B117): the offer is hidden after an "asks for money" report, so the club can't write through it. */
    applicants: { allowed: boolean; rows: Applicant[]; messaging_blocked?: boolean } | null;
    startNew: boolean;
    options: Options;
}

const panel = 'rounded-[14px] border border-line bg-surface p-[18px]';
const tag = 'inline-flex items-center rounded-full bg-mint px-2.5 py-0.5 text-[13px] font-semibold text-pitch';
const fieldLabel = 'flex flex-col gap-1 text-sm font-semibold';
const linkBtn = 'hit-area text-pitch-2 dark:text-sun min-h-11 text-sm font-semibold underline underline-offset-2';

const STATE_TAG: Record<OfferState, string> = {
    draft: 'bg-line text-ink',
    open: 'bg-mint text-pitch',
    expired: 'bg-sun/40 text-ink',
    club_not_verified: 'bg-sun/40 text-ink',
    closed: 'bg-line text-ink',
    hidden_club: 'bg-sun/40 text-ink',
    under_review: 'bg-alert/15 text-alert',
    removed: 'bg-alert/15 text-alert',
};

function useDate() {
    const { intl } = useLocale();
    return useMemo(() => {
        const f = new Intl.DateTimeFormat(intl, { day: 'numeric', month: 'short', year: 'numeric' });
        return (d: string | null | undefined) => (d ? f.format(new Date(`${d}T12:00:00`)) : '');
    }, [intl]);
}

/** "Ages 18–23" / "Ages 16+" / "Up to age 21", or null without a range. */
function useAges() {
    const t = useT();
    return (min: number | null, max: number | null) => {
        const v = ageRangeVariant(min, max);
        return v
            ? t({ between: 'opportunities.ages', from: 'opportunities.ages_from', to: 'opportunities.ages_to' }[v], {
                  min: min ?? '',
                  max: max ?? '',
              })
            : null;
    };
}

export default function ClubOffers(props: Props) {
    const { stats, mode, offers, clubs } = props;
    const t = useT();
    const { number } = useLocale();
    // null: no form · 'new': a new offer · number: editing that offer.
    const [editing, setEditing] = useState<'new' | number | null>(props.startNew && mode === 'club' && clubs.length > 0 ? 'new' : null);
    const [selectedId, setSelectedId] = useState<number | null>(props.selectedId);
    useEffect(() => setSelectedId(props.selectedId), [props.selectedId]);
    const selected = offers.find((o) => o.id === selectedId) ?? offers[0] ?? null;
    const editedOffer = typeof editing === 'number' ? (offers.find((o) => o.id === editing) ?? null) : null;
    // Waiting for Contactfoot's verification, or refused by the team (Administration: with the reason it gave).
    const pending = clubs.filter((c) => !c.verified && c.verification !== 'rejected');
    const refused = clubs.filter((c) => c.verification === 'rejected');

    // The applicants of an offer come from the server (?offer=<id>).
    const select = (id: number) => {
        setSelectedId(id);
        router.get(
            pagePath('club_offers'),
            { offer: id },
            { preserveScroll: true, preserveState: true, replace: true, only: ['applicants', 'selectedId'] },
        );
    };

    return (
        <SiteLayout
            hero={
                <SiteHero
                    title={t('pages.club_offers.title')}
                    subtitle={t('pages.club_offers.subtitle')}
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
            <Head title={t('nav.club_offers')} />

            {mode !== 'club' ? (
                <Notice mode={mode} role={props.role} />
            ) : clubs.length === 0 ? (
                <p className={cn(panel, 'text-mute')}>{t('club_offers.no_club')}</p>
            ) : (
                <>
                    {pending.length > 0 && (
                        <p role="note" className="bg-sun/40 mb-4 rounded-[10px] p-3 text-sm">
                            {t('club_offers.pending_note', { club: pending.map((c) => c.name).join(', ') })}
                        </p>
                    )}
                    {refused.map((c) => (
                        <div key={c.id} role="note" className="bg-alert/10 border-alert/40 mb-4 rounded-[10px] border p-3 text-sm">
                            <p className="font-semibold">{t('club_offers.refused_note', { club: `\u2068${c.name}\u2069` })}</p>
                            {c.refused_reason && (
                                <p className="mt-1 break-words">
                                    {t('admin.reason.shown')} <span dir="auto">{c.refused_reason}</span>
                                </p>
                            )}
                            <p className="mt-1">{t('club_offers.refused_help')}</p>
                        </div>
                    ))}
                    <ClubDocuments clubs={clubs} options={props.options} />
                    <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                        <h2 className="text-[26px]">{t('club_offers.title')}</h2>
                        {editing === null && (
                            <button type="button" onClick={() => setEditing('new')} className={btnPitch}>
                                {t('club_offers.new')}
                            </button>
                        )}
                    </div>

                    <div className={cn('grid items-start gap-4', editing !== null && 'lg:grid-cols-[minmax(0,1fr)_minmax(0,440px)]')}>
                        {editing !== null && (
                            <div className="lg:order-2">
                                <OfferForm key={editing} offer={editedOffer} clubs={clubs} options={props.options} onDone={() => setEditing(null)} />
                            </div>
                        )}
                        <div className="min-w-0 lg:order-1">
                            {offers.length === 0 ? (
                                <section className={cn(panel, 'text-mute text-center')}>
                                    <p>{t('club_offers.empty')}</p>
                                </section>
                            ) : (
                                <>
                                    <ul className={cn('grid gap-3', editing === null ? 'sm:grid-cols-2 xl:grid-cols-3' : 'sm:grid-cols-2')}>
                                        {offers.map((o) => (
                                            <li key={o.id}>
                                                <OfferCard offer={o} active={o.id === selected?.id} onSelect={() => select(o.id)} />
                                            </li>
                                        ))}
                                    </ul>
                                    {selected && (
                                        <OfferDetail
                                            key={selected.id}
                                            offer={selected}
                                            applicants={props.applicants}
                                            onEdit={() => {
                                                setEditing(selected.id);
                                                window.scrollTo({ top: 0, behavior: 'smooth' });
                                            }}
                                        />
                                    )}
                                </>
                            )}
                        </div>
                    </div>
                </>
            )}

            <p className="text-mute mt-4 text-[13px]">{t('club_offers.note')}</p>
        </SiteLayout>
    );
}

/** Guests: sign in. Other roles: a message and a link to the board. */
function Notice({ mode, role }: { mode: Mode; role: string | null }) {
    const t = useT();
    return (
        <section className={cn(panel, 'flex flex-wrap items-center justify-between gap-3')}>
            <p className="text-mute max-w-[70ch]">
                {mode === 'guest' ? t('club_offers.guest') : t('club_offers.other_role', { role: role ? t(`roles.${role}`) : '' })}
            </p>
            {mode === 'guest' ? (
                <button type="button" onClick={() => openAuthDialog('signin')} className={btnPitch}>
                    {t('opportunities.card.sign_in')}
                </button>
            ) : (
                <Link href={pagePath('opportunities')} className={btnGhost}>
                    {t('nav.opportunities')}
                </Link>
            )}
        </section>
    );
}

function offerTitle(o: Pick<Offer, 'position' | 'type'>, labels: ReturnType<typeof useLabels>) {
    return o.position ? `${labels.position(o.position)} · ${labels.offerType(o.type)}` : labels.offerType(o.type);
}

function OfferCard({ offer: o, active, onSelect }: { offer: Offer; active: boolean; onSelect: () => void }) {
    const t = useT();
    const date = useDate();
    const labels = useLabels();

    return (
        <button
            type="button"
            onClick={onSelect}
            aria-pressed={active}
            className={cn(
                'flex h-full min-h-[140px] w-full flex-col gap-1 rounded-[14px] border-2 p-4 text-start transition-colors',
                active ? 'border-pitch bg-mint/60' : 'border-line bg-surface hover:border-pitch-2',
            )}
        >
            <b className="text-[17px]">{offerTitle(o, labels)}</b>
            <span className="text-mute text-sm">
                {[o.club, labels.country(o.country), o.deadline ? t('club_offers.closes', { date: date(o.deadline) }) : null]
                    .filter(Boolean)
                    .join(' · ')}
            </span>
            <span className="mt-auto flex flex-wrap gap-1.5 pt-2 text-sm">
                <span className={cn(tag, STATE_TAG[o.state])}>{t(`club_offers.state.${o.state}`)}</span>
                {o.status !== 'draft' && <span className={tag}>{t('home.offer_applications', { count: o.applications })}</span>}
                {o.new_applications > 0 && (
                    <span className={cn(tag, 'bg-sun text-[#3a2a00]')}>{t('club_offers.new_count', { count: o.new_applications })}</span>
                )}
            </span>
        </button>
    );
}

function OfferDetail({ offer: o, applicants, onEdit }: { offer: Offer; applicants: Props['applicants']; onEdit: () => void }) {
    const t = useT();
    const date = useDate();
    const labels = useLabels();
    const ages = useAges();
    const [error, setError] = useState<string | undefined>();
    const [busy, setBusy] = useState(false);

    const act = (method: 'post' | 'delete', url: string, confirmKey?: string) => {
        if (confirmKey && !window.confirm(t(confirmKey))) return;
        setError(undefined);
        setBusy(true);
        const opts = {
            preserveScroll: true,
            onError: (e: Record<string, string>) => setError(e.offer ?? Object.values(e)[0]),
            onFinish: () => setBusy(false),
        };
        if (method === 'delete') router.delete(url, opts);
        else router.post(url, {}, opts);
    };

    const meta = [
        t(`roles.${o.role}`),
        labels.offerType(o.type),
        [o.city, labels.country(o.country)].filter(Boolean).join(', '),
        o.league || labels.level(o.level),
        ages(o.age_min, o.age_max),
        o.is_womens ? t('opportunities.tag.womens') : null,
        o.requirement,
        o.deadline ? t('club_offers.closes', { date: date(o.deadline) }) : null,
    ].filter(Boolean);

    return (
        <section className={cn(panel, 'mt-4')} aria-live="polite">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div className="min-w-0">
                    <h2 className="text-[clamp(22px,2.6vw,26px)]">
                        {offerTitle(o, labels)} · {o.club}
                    </h2>
                    <p className="text-mute mt-1 text-sm">{meta.join(' · ')}</p>
                </div>
                <span className={cn(tag, STATE_TAG[o.state])}>{t(`club_offers.state.${o.state}`)}</span>
            </div>

            <p className="bg-soft mt-3 rounded-[10px] p-3 text-sm">{t(`club_offers.state_note.${o.state}`)}</p>
            {o.description && (
                <p className="mt-3 whitespace-pre-line" dir="auto">
                    {o.description}
                </p>
            )}

            {o.can_publish && o.publish_block && (
                <p role="note" className="bg-sun/40 mt-3 rounded-[10px] p-3 text-sm">
                    {t(`club_offers.errors.${o.publish_block}`)}
                </p>
            )}

            <div className="mt-3 flex flex-wrap gap-2">
                {o.can_edit && (
                    <button type="button" onClick={onEdit} className={btnGhost} disabled={busy}>
                        {t('club_offers.edit')}
                    </button>
                )}
                {o.can_publish && (
                    <button
                        type="button"
                        onClick={() => act('post', route('club_offers.publish', o.id))}
                        className={btnSun}
                        disabled={busy || !!o.publish_block}
                    >
                        {o.state === 'draft' ? t('club_offers.publish') : t('club_offers.reopen')}
                    </button>
                )}
                {o.can_close && (
                    <button
                        type="button"
                        onClick={() => act('post', route('club_offers.close', o.id), 'club_offers.close_confirm')}
                        className={btnGhost}
                        disabled={busy}
                    >
                        {t('club_offers.close')}
                    </button>
                )}
                {o.can_delete && (
                    <button
                        type="button"
                        onClick={() => act('delete', route('club_offers.destroy', o.id), 'club_offers.delete_confirm')}
                        className={cn(btnGhost, 'text-alert')}
                        disabled={busy}
                    >
                        {t('club_offers.delete')}
                    </button>
                )}
                {o.state === 'open' && (
                    <Link href={route('opportunities', { offer: o.id })} className={cn(btnGhost, 'gap-1')}>
                        {t('club_offers.see_on_board')}
                    </Link>
                )}
            </div>
            <FieldError message={error} />

            {o.status !== 'draft' && <Applicants offer={o} applicants={applicants} />}
        </section>
    );
}

function Applicants({ offer, applicants }: { offer: Offer; applicants: Props['applicants'] }) {
    const t = useT();
    const rows = applicants?.rows ?? [];

    return (
        <div className="mt-5">
            <h3 className="border-line border-b pb-2 text-[22px]">
                {t('club_offers.applicants.title', { count: applicants?.allowed ? rows.length : offer.applications })}
            </h3>
            {applicants && !applicants.allowed && (
                <p className="bg-sun/40 mt-2 rounded-[10px] p-3 text-sm">{t('club_offers.errors.club_not_verified')}</p>
            )}
            {applicants?.allowed && rows.length === 0 && <p className="text-mute mt-2 text-sm">{t('club_offers.applicants.empty')}</p>}
            {applicants?.messaging_blocked && rows.length > 0 && (
                <p className="bg-sun/40 mt-2 rounded-[10px] p-3 text-sm">{t('messages.errors.under_review')}</p>
            )}
            <ul className="mt-2 flex flex-col gap-3">
                {rows.map((a) => (
                    <ApplicantItem key={a.id} row={a} />
                ))}
            </ul>
            <p className="text-mute mt-3 text-[13px]">{t('club_offers.applicants.privacy')}</p>
        </div>
    );
}

function ApplicantItem({ row }: { row: Applicant }) {
    const t = useT();
    const date = useDate();
    const labels = useLabels();
    const { percent } = useLocale();
    const [watching, setWatching] = useState(false);
    const [error, setError] = useState<string | undefined>();
    const p = row.applicant;

    const setStatus = (status: string) => {
        setError(undefined);
        router.patch(
            route('club_offers.decide', row.id),
            { status },
            { preserveScroll: true, onError: (e) => setError(e.application ?? Object.values(e)[0]) },
        );
    };

    return (
        <li className="border-line rounded-[12px] border p-3">
            <div className="flex flex-wrap items-start justify-between gap-3">
                <div className="flex items-start gap-3">
                    {row.match !== null && (
                        <span className="text-center leading-none">
                            <b className="font-display text-pitch-2 dark:text-sun block text-[26px] font-extrabold">{percent(row.match)}</b>
                            <span className="text-mute text-[12px]">{t('opportunities.match')}</span>
                        </span>
                    )}
                    {/* B296 / B298: decorative (the name follows); the initials when the link fails (expired, removed). */}
                    {p.photo && <PlayerAvatar url={p.photo} name={p.name ?? ''} decorative className="size-12 text-[19px]" />}
                    <div>
                        <b dir="auto">{p.name}</b>
                        {p.guardian_copied && <span className={cn(tag, 'bg-alert ms-2 text-white')}>{t('club_offers.applicants.minor')}</span>}
                        <p className="text-mute text-sm">
                            {[
                                p.role ? t(`roles.${p.role}`) : null,
                                p.age !== null ? t('virtual_trials.club.age_count', { count: p.age }) : null,
                                labels.position(p.position),
                                labels.country(p.country),
                                t('club_offers.applicants.sent', { date: date(row.sent_at) }),
                            ]
                                .filter(Boolean)
                                .join(' · ')}
                        </p>
                    </div>
                </div>
                <label className="flex items-center gap-2 text-sm font-semibold">
                    {t('club_offers.applicants.status')}
                    <select
                        value={row.status === 'sent' ? '' : row.status}
                        onChange={(e) => setStatus(e.target.value)}
                        className={cn(inputClass, 'w-auto')}
                    >
                        {row.status === 'sent' && <option value="">{t('opportunities.apps.sent')}</option>}
                        {['seen', 'trial_offered', 'contract', 'declined'].map((s) => (
                            <option key={s} value={s}>
                                {t(`opportunities.apps.${s}`)}
                            </option>
                        ))}
                    </select>
                </label>
            </div>
            {row.message && (
                <p className="bg-soft mt-2 rounded-[10px] p-2.5 text-sm whitespace-pre-line" dir="auto">
                    {row.message}
                </p>
            )}
            <div className="mt-1 flex flex-wrap items-center gap-x-4">
                {row.video?.url && (
                    <button type="button" onClick={() => setWatching((v) => !v)} className={linkBtn} aria-expanded={watching}>
                        <Play className="me-1 inline size-3.5" aria-hidden />
                        {t('club_offers.applicants.watch', { title: row.video.title || t('virtual_trials.untitled') })}
                    </button>
                )}
                {row.video_hidden && <span className="text-mute text-sm">{t('club_offers.applicants.video_hidden')}</span>}
                <ApplicantMessage row={row} />
            </div>
            {watching && row.video?.url && (
                <SaverVideo
                    video={row.video}
                    label={row.video.title || t('virtual_trials.untitled')}
                    className="mt-2 aspect-video w-full max-w-xl rounded-[10px]"
                />
            )}
            <FieldError message={error} />
        </li>
    );
}

/**
 * "Message" for one applicant (messages.application): opens the conversation about this application, or starts it
 * (one per application, never a second one). When the Messages rules refuse it now, the reason is shown instead
 * (B117's "under review" once above the list); a conversation that already exists stays readable.
 */
function ApplicantMessage({ row }: { row: Applicant }) {
    const t = useT();
    const { conversation, block } = row.messaging;

    if (block === null) {
        return (
            <MessageButton
                url={route('messages.application', row.id)}
                label={conversation ? t('club_offers.applicants.open_conversation') : t('messages.start.player', { name: row.applicant.name ?? '' })}
            />
        );
    }

    return (
        <>
            {conversation !== null && (
                <Link href={route('messages', { c: conversation })} className={cn(linkBtn, 'inline-flex items-center gap-1.5')}>
                    <MessageCircle className="size-4" aria-hidden />
                    {t('club_offers.applicants.see_conversation')}
                </Link>
            )}
            {block !== 'under_review' && (
                <span className="text-mute flex min-h-11 basis-full items-center gap-1.5 text-sm">
                    <MessageCircleOff className="size-4 shrink-0" aria-hidden />
                    <span>
                        {t('club_offers.applicants.message_blocked')} {t(`messages.errors.${block}`)}
                    </span>
                </span>
            )}
        </>
    );
}

// ---- Post / edit form ---------------------------------------------------------------------------

type OfferFormData = {
    club_id: string;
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
    publish: boolean;
};

function OfferForm({ offer, clubs, options, onDone }: { offer: Offer | null; clubs: ClubInfo[]; options: Options; onDone: () => void }) {
    const t = useT();
    const labels = useLabels();
    const first = offer ? (clubs.find((c) => c.id === offer.club_id) ?? clubs[0]) : (clubs.find((c) => c.verified) ?? clubs[0]);
    const form = useForm<OfferFormData>({
        club_id: String(offer?.club_id ?? first?.id ?? ''),
        role: offer?.role ?? 'player',
        type: offer?.type ?? (first?.level === 'academy' ? 'academy_place' : 'trial'),
        position: offer?.position ?? '',
        country: offer?.country ?? first?.country ?? '',
        city: offer?.city ?? (offer ? '' : (first?.city ?? '')),
        level: offer?.level ?? (offer ? '' : (first?.level ?? '')),
        league: offer?.league ?? (offer ? '' : (first?.league ?? '')),
        age_min: offer?.age_min != null ? String(offer.age_min) : '',
        age_max: offer?.age_max != null ? String(offer.age_max) : '',
        requirement: offer?.requirement ?? '',
        description: offer?.description ?? '',
        deadline: offer?.deadline ?? '',
        free_trial_declared: offer?.free_trial_declared ?? false,
        is_womens: offer?.is_womens ?? (offer ? false : (first?.is_womens ?? false)),
        publish: false,
    });
    const errors = form.errors as Record<string, string | undefined>;
    const club = clubs.find((c) => String(c.id) === form.data.club_id) ?? first;
    const published = offer?.status === 'published';
    // "Publish" for a new offer or a draft, "Save and reopen" for a closed one; a published offer just saves.
    const canPublishHere = !offer || offer.can_publish;
    const playerTypes = options.types.filter((x) => x !== 'coaching_job');

    // Rule-based warning signs in the texts players will read (packages/shared/src/offerChecker.ts), not AI.
    const flags = useMemo(
        () => checkOffer(`${form.data.requirement}\n${form.data.description}`).flags,
        [form.data.requirement, form.data.description],
    );
    const [warned, setWarned] = useState(false);
    useEffect(() => setWarned(false), [form.data.requirement, form.data.description]);

    const setRole = (role: Role) => {
        form.setData((d) => ({
            ...d,
            role,
            type: role === 'coach' ? 'coaching_job' : d.type === 'coaching_job' ? 'trial' : d.type,
            position: options.positions[role].includes(d.position) ? d.position : '',
        }));
    };

    const submit = (publish: boolean) => (e?: FormEvent) => {
        e?.preventDefault();
        // Publishing a text with warning signs: show them first, publish only on the second click.
        if ((publish || published) && flags.length > 0 && !warned) {
            setWarned(true);
            return;
        }
        form.transform((d) => ({
            ...d,
            club_id: offer ? undefined : Number(d.club_id),
            position: d.position || null,
            level: d.level || null,
            age_min: d.age_min === '' ? null : Number(d.age_min),
            age_max: d.age_max === '' ? null : Number(d.age_max),
            deadline: d.deadline || null,
            publish,
        }));
        const opts = { preserveScroll: true, onSuccess: onDone };
        if (offer) form.put(route('club_offers.update', offer.id), opts);
        else form.post(route('club_offers.store'), opts);
    };

    return (
        <form onSubmit={submit(!offer || offer.status === 'draft')} noValidate className={cn(panel, 'grid gap-3 sm:grid-cols-2')}>
            <h3 className="text-[22px] sm:col-span-2">{offer ? t('club_offers.edit_title') : t('club_offers.new')}</h3>

            {!offer && clubs.length > 1 ? (
                <label className={cn(fieldLabel, 'sm:col-span-2')}>
                    {t('club_offers.form.club')}
                    <select value={form.data.club_id} onChange={(e) => form.setData('club_id', e.target.value)} className={inputClass}>
                        {clubs.map((c) => (
                            <option key={c.id} value={c.id}>
                                {c.name}
                                {c.verified ? '' : ` (${t('club_offers.state.club_not_verified')})`}
                            </option>
                        ))}
                    </select>
                    <FieldError message={errors.club_id} />
                </label>
            ) : (
                <p className="text-sm sm:col-span-2">
                    <span className="font-semibold">{t('club_offers.form.club')}:</span> {club?.name}
                </p>
            )}
            {club && !club.verified && (
                <p role="note" className="bg-sun/40 rounded-[10px] p-3 text-sm sm:col-span-2">
                    {t('club_offers.errors.club_not_verified')}
                </p>
            )}

            <fieldset className="sm:col-span-2">
                <legend className="text-sm font-semibold">{t('club_offers.form.for')}</legend>
                <div className="mt-1 flex gap-2">
                    {(['player', 'coach'] as const).map((r) => (
                        <label
                            key={r}
                            className={cn(
                                'border-line flex min-h-11 flex-1 cursor-pointer items-center justify-center gap-2 rounded-[10px] border px-3 font-semibold',
                                form.data.role === r && 'border-pitch bg-mint/60',
                            )}
                        >
                            <input type="radio" name="role" value={r} checked={form.data.role === r} onChange={() => setRole(r)} className="size-4" />
                            {t(`roles.${r}`)}
                        </label>
                    ))}
                </div>
                <FieldError message={errors.role} />
            </fieldset>

            <label className={fieldLabel}>
                {t('club_offers.form.type')}
                <select
                    value={form.data.type}
                    onChange={(e) => form.setData('type', e.target.value)}
                    className={inputClass}
                    disabled={form.data.role === 'coach'}
                >
                    {(form.data.role === 'coach' ? ['coaching_job'] : playerTypes).map((x) => (
                        <option key={x} value={x}>
                            {labels.offerType(x)}
                        </option>
                    ))}
                </select>
                <FieldError message={errors.type} />
            </label>
            <label className={fieldLabel}>
                {t('club_offers.form.position')}
                <select value={form.data.position} onChange={(e) => form.setData('position', e.target.value)} className={inputClass}>
                    <option value="">{t('virtual_trials.any_position')}</option>
                    {options.positions[form.data.role].map((p) => (
                        <option key={p} value={p}>
                            {labels.position(p)}
                        </option>
                    ))}
                </select>
                <FieldError message={errors.position} />
            </label>

            <label className={fieldLabel}>
                {t('club_offers.form.country')}
                <select value={form.data.country} onChange={(e) => form.setData('country', e.target.value)} className={inputClass}>
                    <CountryOptions options={options} />
                </select>
                <FieldError message={errors.country} />
            </label>
            <label className={fieldLabel}>
                {t('club_offers.form.city')}
                <input
                    value={form.data.city}
                    onChange={(e) => form.setData('city', e.target.value)}
                    maxLength={options.maxShort}
                    className={inputClass}
                />
                <FieldError message={errors.city} />
            </label>

            <label className={fieldLabel}>
                {t('club_offers.form.level')}
                <select value={form.data.level} onChange={(e) => form.setData('level', e.target.value)} className={inputClass}>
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
                    value={form.data.league}
                    onChange={(e) => form.setData('league', e.target.value)}
                    maxLength={options.maxShort}
                    placeholder={t('club_offers.form.league_example')}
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
                        value={form.data.age_min}
                        onChange={(e) => form.setData('age_min', e.target.value)}
                        className={inputClass}
                    />
                </label>
                <label className={fieldLabel}>
                    {t('virtual_trials.form.age_max')}
                    <input
                        type="number"
                        min={options.minAge}
                        max={options.maxAge}
                        value={form.data.age_max}
                        onChange={(e) => form.setData('age_max', e.target.value)}
                        className={inputClass}
                    />
                </label>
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
                    value={form.data.deadline}
                    onChange={(e) => form.setData('deadline', e.target.value)}
                    className={inputClass}
                />
                <FieldError message={errors.deadline} />
            </label>

            <label className={cn(fieldLabel, 'sm:col-span-2')}>
                {t('club_offers.form.requirement')}
                <input
                    value={form.data.requirement}
                    onChange={(e) => form.setData('requirement', e.target.value)}
                    maxLength={options.maxShort}
                    placeholder={t('club_offers.form.requirement_example')}
                    className={inputClass}
                />
                <FieldError message={errors.requirement} />
            </label>

            <label className={cn(fieldLabel, 'sm:col-span-2')}>
                {t('club_offers.form.description')}
                <textarea
                    value={form.data.description}
                    onChange={(e) => form.setData('description', e.target.value)}
                    rows={5}
                    maxLength={options.maxDescription}
                    placeholder={t('club_offers.form.description_hint')}
                    className={cn(inputClass, 'min-h-28')}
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
                    <p className="mt-1">{warned ? t('club_offers.checker.confirm') : t('club_offers.checker.advice')}</p>
                </div>
            )}

            <label className="flex items-start gap-2 text-sm sm:col-span-2">
                <input
                    type="checkbox"
                    checked={form.data.is_womens}
                    onChange={(e) => form.setData('is_womens', e.target.checked)}
                    className="mt-1 size-4"
                />
                <span>{t('opportunities.tag.womens')}</span>
            </label>
            {/* B312: the declaration's error right after its box, so the box gets aria-invalid / aria-describedby. */}
            <div className="sm:col-span-2">
                <label className="flex items-start gap-2 text-sm">
                    <input
                        type="checkbox"
                        checked={form.data.free_trial_declared}
                        onChange={(e) => form.setData('free_trial_declared', e.target.checked)}
                        className="mt-1 size-4"
                    />
                    <span>{t('club_offers.form.free')}</span>
                </label>
                <FieldError message={errors.free_trial_declared} />
            </div>
            <p className="text-mute text-[13px] sm:col-span-2">{t('club_offers.form.publish_rules')}</p>

            <div className="flex flex-wrap gap-2 sm:col-span-2">
                {/* A refused rule of the whole offer (club not verified, deadline…): no single field. */}
                <FieldError message={errors.offer} />
                <div className="flex w-full flex-wrap gap-2">
                    {published ? (
                        <button type="button" onClick={submit(false)} disabled={form.processing} className={btnSun}>
                            {warned ? t('club_offers.checker.save_anyway') : t('club_offers.save')}
                        </button>
                    ) : (
                        <>
                            {canPublishHere && (
                                <button
                                    type="button"
                                    onClick={submit(true)}
                                    disabled={form.processing || (club && !club.verified)}
                                    className={btnSun}
                                >
                                    {warned
                                        ? t('club_offers.checker.publish_anyway')
                                        : offer && offer.state !== 'draft'
                                          ? t('club_offers.save_reopen')
                                          : t('club_offers.publish')}
                                </button>
                            )}
                            <button type="button" onClick={submit(false)} disabled={form.processing} className={btnGhost}>
                                {offer && offer.state !== 'draft' ? t('club_offers.save') : t('club_offers.save_draft')}
                            </button>
                        </>
                    )}
                    <button type="button" onClick={onDone} className={cn(linkBtn, 'ms-auto')}>
                        {t('virtual_trials.cancel')}
                    </button>
                </div>
            </div>
        </form>
    );
}

const DOC_TAG: Record<ClubDoc['decision'], string> = {
    pending: 'bg-sun/40 text-ink',
    approved: 'bg-pitch text-white',
    rejected: 'bg-alert/15 text-alert',
};

/**
 * The club's verification documents (decisions.md 2026-12-29): each opens in a new tab (only the club's own staff and
 * the Contactfoot team can), with the team's decision and, for a refused one, the reason. Open while the club is not
 * verified, folded once it is. A refused document does not by itself change the club's status: the page says so.
 * While the club is not verified its active staff send a new document there (2026-12-31: SendDocument), also a first one.
 */
function ClubDocuments({ clubs, options }: { clubs: ClubInfo[]; options: Options }) {
    const t = useT();
    const { intl } = useLocale();
    // A file missing on the server when opened (ClubDocumentsController::open sends the member back here). Only that
    // key: the send form's own errors show in the form.
    const pageErrors = usePage().props.errors as Record<string, string> | undefined;
    const errorKey = pageErrors?.document;
    const missingError = errorKey === 'club_documents.errors.missing' ? errorKey : undefined;
    // B316: a document sent from a page opened before the club was verified (or while no form is left on the page) is
    // refused, and the new props fold the club's section and remove its form with the form's own message: say it here.
    const sendError = pageErrors?.send;
    const lateError = sendError && (sendError === 'club_documents.errors.verified' || !clubs.some((c) => c.can_send)) ? sendError : undefined;
    // B316 re-test: the form above it goes and the page keeps its scroll, so on a phone the message was out of view.
    const lateRef = useRef<HTMLParagraphElement>(null);
    useScrollIntoView(lateRef, !!lateError);
    const date = (d: string | null) => (d ? shortDate(d, intl) : '');
    const withDocs = clubs.filter((c) => c.documents.length > 0 || c.can_send);
    if (withDocs.length === 0 && !missingError && !lateError) return null;

    return (
        <>
            {missingError && (
                <p role="alert" className="bg-alert/10 text-alert mb-4 rounded-[10px] p-3 text-sm font-semibold">
                    {t(missingError)}
                </p>
            )}
            {lateError && (
                <p ref={lateRef} role="alert" className="bg-alert/10 text-alert mb-4 rounded-[10px] p-3 text-sm font-semibold">
                    {t(lateError)}
                </p>
            )}
            {withDocs.map((c) => (
                <details key={c.id} open={!c.verified} className="border-line bg-surface mb-4 rounded-[10px] border p-3 text-sm">
                    <summary className="min-h-11 cursor-pointer py-2.5 font-semibold [overflow-wrap:anywhere]">
                        {t('club_documents.title', { club: `\u2068${c.name}\u2069` })}
                    </summary>
                    <p className="text-mute">{t('club_documents.hint')}</p>
                    {c.documents.length === 0 && <p className="mt-2">{t('club_documents.none')}</p>}
                    <ul className="mt-2 flex flex-col gap-2 empty:hidden">
                        {c.documents.map((d) => (
                            <li key={d.id} className="border-line rounded-[10px] border p-2.5">
                                <p id={`club-doc-${d.id}`} className="[overflow-wrap:anywhere]">
                                    {[
                                        t(`club_document_types.${d.type}`),
                                        d.name ? `\u2068${d.name}\u2069` : '',
                                        d.uploaded_on ? t('admin.facts.sent_on', { date: date(d.uploaded_on) }) : '',
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </p>
                                <div className="mt-1.5 flex flex-wrap items-center gap-x-3 gap-y-1.5">
                                    <span className={cn('rounded-full px-2.5 py-0.5 text-[13px] font-semibold', DOC_TAG[d.decision])}>
                                        {d.decided_on
                                            ? t('club_documents.decided_on', {
                                                  state: t(`club_documents.state.${d.decision}`),
                                                  date: date(d.decided_on),
                                              })
                                            : t(`club_documents.state.${d.decision}`)}
                                    </span>
                                    {d.missing ? (
                                        <span className="text-alert font-semibold">{t('club_documents.missing')}</span>
                                    ) : (
                                        d.can_open && (
                                            <NewTabLink
                                                href={route('club_documents.open', d.id)}
                                                newTabLabel={t('compare_offers.new_tab')}
                                                className="hit-area text-pitch-2 dark:text-sun inline-flex min-h-11 min-w-11 items-center justify-center font-semibold underline underline-offset-2"
                                                aria-describedby={`club-doc-${d.id}`}
                                            >
                                                {t('club_documents.open')}
                                            </NewTabLink>
                                        )
                                    )}
                                </div>
                                {d.reason && (
                                    <p className="mt-1 [overflow-wrap:anywhere]">
                                        {t('admin.reason.shown')} <span dir="auto">{d.reason}</span>
                                    </p>
                                )}
                            </li>
                        ))}
                    </ul>
                    <p className="text-mute mt-2">{t('club_documents.final')}</p>
                    {c.can_send && <SendDocument club={c} options={options} />}
                </details>
            ))}
        </>
    );
}

type SendFormData = { type: string; file: File | null };

/**
 * Send a new proof document (decisions.md 2026-12-31): type and a PDF / JPG / PNG file up to options.maxDocumentKb,
 * kept privately and checked by the Contactfoot team. A refused club is waiting again once it is sent (the form says so).
 */
function SendDocument({ club, options }: { club: ClubInfo; options: Options }) {
    const t = useT();
    const { number } = useLocale();
    const file = useRef<HTMLInputElement>(null);
    const [sent, setSent] = useState(false);
    const form = useForm<SendFormData>({ type: '', file: null });
    const errors = form.errors as Record<string, string | undefined>;
    const titleId = `club-doc-send-${club.id}`;
    const full = club.documents.length >= options.maxDocuments;

    const submit = (ev: FormEvent) => {
        ev.preventDefault();
        setSent(false);
        form.post(route('club_documents.store', club.id), {
            preserveScroll: true,
            preserveState: true,
            forceFormData: true,
            onSuccess: () => {
                form.reset();
                if (file.current) file.current.value = '';
                setSent(true);
            },
        });
    };

    return (
        <form onSubmit={submit} noValidate aria-labelledby={titleId} className="border-line mt-3 flex flex-col gap-3 border-t pt-3">
            <h3 id={titleId} className="text-[18px]">
                {t(club.documents.length === 0 ? 'club_documents.send.first_title' : 'club_documents.send.title')}
            </h3>
            <p className="text-mute">
                {t(club.verification === 'rejected' ? 'club_documents.send.intro_refused' : 'club_documents.send.intro', {
                    club: `\u2068${club.name}\u2069`,
                })}
            </p>
            {full ? (
                <p className="font-semibold">{t('club_documents.errors.too_many')}</p>
            ) : (
                <>
                    <label className={cn(fieldLabel, 'max-w-[420px]')}>
                        {t('club_documents.send.type')}
                        <select value={form.data.type} onChange={(e) => form.setData('type', e.target.value)} required className={inputClass}>
                            <option value="">{t('club_documents.send.choose_type')}</option>
                            {options.documentTypes.map((type) => (
                                <option key={type} value={type}>
                                    {t(`club_document_types.${type}`)}
                                </option>
                            ))}
                        </select>
                        <FieldError message={errors.type} />
                    </label>
                    <label className={fieldLabel}>
                        {t('club_documents.send.file', { mb: number(Math.round(options.maxDocumentKb / 1024)) })}
                        <input
                            ref={file}
                            type="file"
                            required
                            accept="application/pdf,image/jpeg,image/png,.pdf,.jpg,.jpeg,.png"
                            onChange={(e) => form.setData('file', e.target.files?.[0] ?? null)}
                            className="file:border-line min-w-0 text-sm font-normal file:me-3 file:min-h-10 file:rounded-[10px] file:border file:bg-transparent file:px-3"
                        />
                        <FieldError message={errors.file} />
                    </label>
                    {errors.send && (
                        <p role="alert" className="text-alert font-semibold">
                            {t(errors.send)}
                        </p>
                    )}
                    <div>
                        <button type="submit" disabled={form.processing} className={btnPitch}>
                            {t('club_documents.send.submit')}
                        </button>
                    </div>
                </>
            )}
            {sent && (
                <p role="status" className="text-pitch-2 dark:text-sun font-semibold">
                    {t('club_documents.send.sent')}
                </p>
            )}
        </form>
    );
}
