import { linkBtn, panel } from '@/components/network/directory';
import { PlayerAvatar } from '@/components/network/player-avatar';
import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { FieldError, inputClass } from '@/components/passport/fields';
import { openAuthDialog } from '@/components/site/account-menu';
import { MessageButton } from '@/components/site/message-button';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { pagePath } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Head, Link, router } from '@inertiajs/react';
import { shortDate } from '@shared/i18n';
import { Star } from 'lucide-react';
import { useState } from 'react';

type Mode = 'guest' | 'recruiter' | 'self' | 'club_unverified' | 'other';
type Filter = 'all' | 'free' | 'soon' | 'later';
type SelfState =
    | 'no_profile'
    | 'no_birth_date'
    | 'minor'
    | 'not_in_search'
    | 'not_shared'
    | 'not_given'
    | 'out_of_date'
    | 'no_club'
    | 'club_not_found'
    | 'club_ambiguous'
    | 'pending'
    | 'rejected'
    | 'confirmed'
    // Administration part 3b: decided by the Contactfoot team (the club is not on Contactfoot).
    | 'team_confirmed'
    | 'team_rejected';

/**
 * A listed player as verified clubs see them (FreeAgentsController::cards): never email, phone, the date of birth or the
 * estimated value. `id` is the user id, as on Network › For clubs cards (shortlist star, Contact through Messages).
 */
interface Card {
    id: number;
    name: string;
    /** Profile photo: the viewer's short-lived link (ProfilePhoto::urlFor), null = initials. */
    photo: string | null;
    position: string | null;
    age: number | null;
    /** Country of origin, and its African region (region filter). */
    country: string | null;
    region: string | null;
    sex: string | null;
    has_video: boolean;
    shortlisted: boolean;
    /** Confirmed by the player's current club (ContractStatus::forClubs): free agent, or months left to the confirmed end. */
    contract: { state: 'free_agent' | 'months'; months: number | null; club: string | null; confirmed_on: string | null; by_team: boolean };
    /** Level of the confirming club (offer_levels). */
    club_level: string | null;
}

/** A player who names the viewer's club on their latest season (Contract confirmations). */
interface Confirmation {
    id: number;
    name: string;
    position: string | null;
    age: number | null;
    state: 'pending' | 'confirmed' | 'rejected';
    free_agent: boolean;
    /** What the player typed on declared_on (sent back with the decision, never applied to a newer declaration). */
    declared_months: number;
    declared_on: string;
    decided_on: string | null;
}

interface Me {
    state: SelfState;
    free_agent: boolean;
    /** Months the player typed on declared_on (null for a free agent or nothing declared). */
    declared_months: number | null;
    /** Current club (for club_not_found and club_ambiguous, the name typed in My career). */
    club: string | null;
    declared_on: string | null;
    decided_on: string | null;
    /** The reason the Contactfoot team gave for a rejection (team_rejected). */
    team_reason: string | null;
}

interface Props {
    stats: { open_offers: number; countries_covered: number; new_today: number };
    mode: Mode;
    clubName: string | null;
    // Verified clubs
    players?: Card[];
    total?: number;
    counts?: { free: number; soon: number; shortlist: number };
    confirmations?: Confirmation[];
    /** Players waiting for the club's answer, and rows before the list was cut (the server sends at most 100). */
    confirmationsWaiting?: number;
    confirmationsTotal?: number;
    options?: { positions: string[]; regions: string[] };
    // Players
    me?: Me;
    card?: Card | null;
}

/** The design's four filters; "within 6 / 12 months" never include free agents (they have their own filter). */
const FILTERS: { id: Filter; label: string; test: (c: Card['contract']) => boolean }[] = [
    { id: 'all', label: 'free_agents.filters.all', test: () => true },
    { id: 'free', label: 'free_agents.filters.free', test: (c) => c.state === 'free_agent' },
    { id: 'soon', label: 'free_agents.filters.soon', test: (c) => c.state === 'months' && (c.months ?? 0) <= 6 },
    { id: 'later', label: 'free_agents.filters.later', test: (c) => c.state === 'months' && (c.months ?? 0) <= 12 },
];

const tag = 'inline-flex items-center rounded-full bg-soft px-2.5 py-0.5 text-[13px] font-semibold';
const sub = 'font-display text-[22px] leading-tight';
const link = 'text-pitch-2 dark:text-sun font-semibold underline underline-offset-2';
/** Names typed by players and clubs, isolated inside translated sentences (the server leaves direction controls out). */
const isolate = (text: string) => `\u2068${text}\u2069`;

export default function FreeAgents(props: Props) {
    const t = useT();
    const { number } = useLocale();
    const { stats, mode } = props;

    return (
        <SiteLayout
            hero={
                <SiteHero
                    title={t('pages.free_agents.title')}
                    subtitle={t('pages.free_agents.subtitle')}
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
            <Head title={t('nav.free_agents')} />
            {mode === 'recruiter' && props.players && props.counts && props.options ? (
                <Recruiter
                    players={props.players}
                    total={props.total ?? props.players.length}
                    counts={props.counts}
                    confirmations={props.confirmations ?? []}
                    waiting={props.confirmationsWaiting ?? 0}
                    confirmationsTotal={props.confirmationsTotal ?? 0}
                    options={props.options}
                    clubName={props.clubName ?? ''}
                />
            ) : mode === 'self' && props.me ? (
                <SelfView me={props.me} card={props.card ?? null} />
            ) : (
                <AccessPanel mode={mode} />
            )}
        </SiteLayout>
    );
}

// ---- Not a verified club and not a player: what the page is for (as Network › For clubs) ------------------------

function AccessPanel({ mode }: { mode: Mode }) {
    const t = useT();
    return (
        <section className="border-line bg-mint/60 rounded-[14px] border p-[18px] dark:bg-transparent">
            <h2 className="text-[22px] leading-tight">{t('talent.access.title')}</h2>
            <p className="text-mute mt-1.5 text-sm">{t('free_agents.access.text')}</p>
            {mode === 'guest' && (
                <>
                    <p className="mt-3 text-sm font-semibold">{t('talent.access.guest')}</p>
                    <div className="mt-3 flex flex-wrap gap-2.5">
                        <button type="button" onClick={() => openAuthDialog('signin')} className={btnPitch}>
                            {t('opportunities.card.sign_in')}
                        </button>
                        <button type="button" onClick={() => openAuthDialog('create')} className={btnGhost}>
                            {t('home.create_account')}
                        </button>
                    </div>
                </>
            )}
            {mode === 'club_unverified' && (
                <>
                    <p role="status" className="bg-sun/30 mt-3 rounded-[10px] p-3 text-sm">
                        {t('talent.access.unverified')}
                    </p>
                    <Link href={pagePath('club_offers')} className={cn(btnGhost, 'mt-3')}>
                        {t('nav.club_offers')}
                    </Link>
                </>
            )}
            {mode === 'other' && <p className="mt-3 text-sm font-semibold">{t('free_agents.access.other')}</p>}
        </section>
    );
}

// ---- Verified club: the list, its filters and the club's contract confirmations ---------------------------------

function Recruiter({
    players,
    total,
    counts,
    confirmations,
    waiting,
    confirmationsTotal,
    options,
    clubName,
}: {
    players: Card[];
    total: number;
    counts: NonNullable<Props['counts']>;
    confirmations: Confirmation[];
    /** Counted by the server before the list is cut (B147). */
    waiting: number;
    confirmationsTotal: number;
    options: NonNullable<Props['options']>;
    clubName: string;
}) {
    const t = useT();
    const label = useLabels();
    const { number } = useLocale();
    const [filter, setFilter] = useState<Filter>('all');
    const [region, setRegion] = useState('');
    const [position, setPosition] = useState('');
    const test = FILTERS.find((f) => f.id === filter)?.test ?? (() => true);
    const shown = players.filter((p) => test(p.contract) && (!region || p.region === region) && (!position || p.position === position));

    const segBtn = (on: boolean) =>
        cn('min-h-11 px-3.5 py-2 text-center leading-tight font-semibold', on ? 'bg-pitch text-white' : 'text-ink hover:text-pitch-2 bg-transparent');
    const kpis: [string, number][] = [
        ['free', counts.free],
        ['soon', counts.soon],
        ['shortlist', counts.shortlist],
    ];

    return (
        <>
            {waiting > 0 && (
                <p role="status" className="bg-sun/30 mb-4 rounded-[10px] p-3 text-sm font-semibold">
                    <a href="#contract-confirmations" className={cn(link, 'inline-flex min-h-11 items-center md:min-h-6')}>
                        {t('free_agents.confirm.waiting', { count: waiting })}
                    </a>
                </p>
            )}
            <ul className="grid grid-cols-1 gap-3 sm:grid-cols-3 sm:gap-4">
                {kpis.map(([key, value]) => (
                    <li key={key} className={cn(panel, 'flex items-baseline gap-3 sm:block')}>
                        <b className="font-display text-pitch-2 dark:text-sun text-[34px] leading-none font-extrabold">{number(value)}</b>
                        <span className="text-mute text-sm sm:mt-1.5 sm:block">{t(`free_agents.kpi.${key}`)}</span>
                    </li>
                ))}
            </ul>

            <div className="mt-5 flex flex-wrap items-center gap-2.5">
                <div
                    role="group"
                    aria-label={t('free_agents.filters.label')}
                    className="border-line bg-surface focus-inset grid w-full grid-cols-2 overflow-hidden rounded-[10px] border sm:flex sm:w-auto"
                >
                    {FILTERS.map((f) => (
                        <button
                            key={f.id}
                            type="button"
                            aria-pressed={filter === f.id}
                            onClick={() => setFilter(f.id)}
                            className={segBtn(filter === f.id)}
                        >
                            {t(f.label)}
                        </button>
                    ))}
                </div>
                <select
                    className={cn(inputClass, 'w-auto min-w-44 flex-1 sm:flex-none')}
                    value={region}
                    onChange={(e) => setRegion(e.target.value)}
                    aria-label={t('talent.filters.region')}
                >
                    <option value="">{t('talent.filters.all_regions')}</option>
                    {options.regions.map((r) => (
                        <option key={r} value={r}>
                            {t(`african_regions.${r}`)}
                        </option>
                    ))}
                </select>
                <select
                    className={cn(inputClass, 'w-auto min-w-44 flex-1 sm:flex-none')}
                    value={position}
                    onChange={(e) => setPosition(e.target.value)}
                    aria-label={t('talent.filters.position')}
                >
                    <option value="">{t('talent.filters.all_positions')}</option>
                    {options.positions.map((p) => (
                        <option key={p} value={p}>
                            {label.position(p)}
                        </option>
                    ))}
                </select>
            </div>

            <p className="text-mute mt-3 text-sm" aria-live="polite">
                {t('talent.count.profiles', { count: shown.length })}
                {total > players.length && ` · ${t('free_agents.count.first', { shown: number(players.length) })}`}
            </p>

            <div className="mt-3">
                {shown.length === 0 ? (
                    <p className={cn(panel, 'text-mute text-center')}>
                        {players.length === 0 ? t('free_agents.empty.none') : t('free_agents.empty.filtered')}
                    </p>
                ) : (
                    // grid-cols-1: on a phone the column may shrink, so a long word in a name wraps in its card (B140).
                    <ul className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                        {shown.map((p) => (
                            <li key={p.id}>
                                <PlayerCard player={p} />
                            </li>
                        ))}
                    </ul>
                )}
            </div>
            <Notes />

            <Confirmations rows={confirmations} total={confirmationsTotal} clubName={clubName} />
        </>
    );
}

function useMetaLine() {
    const t = useT();
    const label = useLabels();
    return (p: { position: string | null; age: number | null; country?: string | null }) =>
        [label.position(p.position), p.age !== null ? t('talent.card.age', { count: p.age }) : '', label.country(p.country)]
            .filter(Boolean)
            .join(' · ');
}

/** data_freeagents.png card. `preview`: the player's own card (no star, no Contact). */
function PlayerCard({ player: p, preview = false }: { player: Card; preview?: boolean }) {
    const t = useT();
    const label = useLabels();
    const { intl } = useLocale();
    const metaLine = useMetaLine();
    const [busy, setBusy] = useState(false);
    const free = p.contract.state === 'free_agent';

    const toggleShortlist = () => {
        setBusy(true);
        const opts = { preserveScroll: true, preserveState: true, onFinish: () => setBusy(false) };
        if (p.shortlisted) router.delete(route('clubs.unshortlist', p.id), opts);
        else router.post(route('clubs.shortlist', p.id), {}, opts);
    };
    const star = p.shortlisted ? t('talent.card.shortlist_remove', { name: p.name }) : t('talent.card.shortlist_add', { name: p.name });

    return (
        <article className={cn(panel, 'flex h-full flex-col')}>
            <div className="flex items-center gap-3">
                <PlayerAvatar url={p.photo} name={p.name} decorative className="size-14 text-[22px]" />
                <div className="min-w-0">
                    <h2 className="text-[22px] leading-tight break-words" dir="auto">
                        {p.name}
                    </h2>
                    <p className="text-mute text-sm break-words">{metaLine(p)}</p>
                </div>
            </div>
            <ul className="mt-3 flex flex-wrap gap-1.5">
                <li>
                    <span className={cn(tag, free ? 'bg-sun text-[#2b2000]' : 'bg-[#d93a2b] text-white')}>
                        {free ? t('free_agents.card.free_now') : t('free_agents.card.ends_in', { count: p.contract.months ?? 0 })}
                    </span>
                </li>
                {p.club_level && (
                    <li>
                        <span className={tag}>{label.level(p.club_level)}</span>
                    </li>
                )}
                {p.has_video && (
                    <li>
                        <span className={tag}>{t('talent.card.video')}</span>
                    </li>
                )}
                {p.sex === 'female' && (
                    <li>
                        <span className={tag}>{t('talent.card.womens')}</span>
                    </li>
                )}
            </ul>
            {p.contract.club && p.contract.confirmed_on && (
                <p className="text-mute mt-2 text-sm break-words">
                    {t(p.contract.by_team ? 'free_agents.card.confirmed_by_team' : 'free_agents.card.confirmed_by', {
                        club: isolate(p.contract.club),
                        date: shortDate(p.contract.confirmed_on, intl),
                    })}
                </p>
            )}
            {!preview && (
                <div className="mt-auto flex flex-wrap items-start justify-end gap-2 pt-3">
                    <button
                        type="button"
                        onClick={toggleShortlist}
                        disabled={busy}
                        aria-pressed={p.shortlisted}
                        aria-label={star}
                        title={star}
                        className={cn(
                            'flex size-11 shrink-0 items-center justify-center rounded-[10px] border',
                            p.shortlisted ? 'bg-sun border-sun text-[#2b2000]' : 'border-line text-mute hover:border-pitch-2',
                        )}
                    >
                        <Star className={cn('size-5', p.shortlisted && 'fill-current')} aria-hidden />
                    </button>
                    {/* Opens (or reuses) a conversation in Messages, with its safety rules (B50); refusals show under it. */}
                    <MessageButton
                        url={route('messages.contact', p.id)}
                        label={t('free_agents.card.contact')}
                        className={cn(btnPitch, 'min-h-11 text-[15px] no-underline dark:text-white')}
                    />
                </div>
            )}
        </article>
    );
}

/**
 * The club confirms or rejects what players naming it declared; the declaration shown is sent back with the answer.
 * `total`: rows before the server cut the list (waiting ones come first, so answering brings up the next ones).
 */
function Confirmations({ rows, total, clubName }: { rows: Confirmation[]; total: number; clubName: string }) {
    const t = useT();
    const { intl, number } = useLocale();
    const metaLine = useMetaLine();
    const [busy, setBusy] = useState<number | null>(null);
    const [errors, setErrors] = useState<Record<number, string>>({});
    const date = (d: string | null) => (d ? shortDate(d, intl) : '');

    const decide = (row: Confirmation, decision: 'confirm' | 'reject') => {
        setBusy(row.id);
        setErrors((e) => ({ ...e, [row.id]: '' }));
        router.post(
            route('free_agents.decide', row.id),
            { decision, declared_on: row.declared_on, months: row.declared_months },
            {
                preserveScroll: true,
                preserveState: true,
                onError: (e) =>
                    setErrors((all) => ({
                        ...all,
                        [row.id]: e.decision ?? e.declared_on ?? e.months ?? Object.values(e)[0] ?? 'free_agents.errors.changed',
                    })),
                onFinish: () => setBusy(null),
            },
        );
    };

    return (
        <section id="contract-confirmations" className={cn(panel, 'mt-6 scroll-mt-24')} aria-labelledby="contract-confirmations-title">
            <h2 id="contract-confirmations-title" className={sub}>
                {t('free_agents.confirm.title')}
            </h2>
            <p className="text-mute mt-1 text-sm">{t('free_agents.confirm.text', { club: isolate(clubName) })}</p>
            {rows.length === 0 ? (
                <p className="bg-soft mt-3 rounded-[10px] px-3 py-2.5 text-[15px]">{t('free_agents.confirm.empty')}</p>
            ) : (
                <ul className="mt-2">
                    {rows.map((row) => (
                        <li key={row.id} className="border-line flex flex-wrap items-center justify-between gap-3 border-t py-3 first:border-t-0">
                            <div className="min-w-0 flex-1 basis-64">
                                <p id={`free-agent-${row.id}`} className="font-semibold break-words">
                                    <span dir="auto">{row.name}</span>
                                </p>
                                <p className="text-mute text-sm break-words">{metaLine(row)}</p>
                                <p className="mt-1 text-sm">
                                    {row.free_agent
                                        ? t('free_agents.confirm.declared_free', { date: date(row.declared_on) })
                                        : t('free_agents.confirm.declared_months', { count: row.declared_months, date: date(row.declared_on) })}
                                </p>
                                <p
                                    className={cn(
                                        tag,
                                        'mt-1.5',
                                        row.state === 'pending' && 'bg-sun text-[#2b2000]',
                                        row.state === 'confirmed' && 'bg-pitch text-white',
                                    )}
                                >
                                    {row.state === 'pending'
                                        ? t('free_agents.confirm.pending')
                                        : t(`free_agents.confirm.${row.state}`, { date: date(row.decided_on) })}
                                </p>
                                <FieldError message={errors[row.id] || undefined} />
                            </div>
                            <div className="flex flex-wrap gap-2">
                                {row.state !== 'confirmed' && (
                                    <button
                                        type="button"
                                        className={btnPitch}
                                        disabled={busy !== null}
                                        aria-describedby={`free-agent-${row.id}`}
                                        onClick={() => decide(row, 'confirm')}
                                    >
                                        {t('free_agents.confirm.confirm')}
                                    </button>
                                )}
                                {row.state !== 'rejected' && (
                                    <button
                                        type="button"
                                        className={btnGhost}
                                        disabled={busy !== null}
                                        aria-describedby={`free-agent-${row.id}`}
                                        onClick={() => decide(row, 'reject')}
                                    >
                                        {t('free_agents.confirm.reject')}
                                    </button>
                                )}
                            </div>
                        </li>
                    ))}
                </ul>
            )}
            {total > rows.length && <p className="text-mute mt-3 text-sm">{t('free_agents.confirm.first', { shown: number(rows.length) })}</p>}
            <p className="text-mute mt-3 text-[13px]">{t('free_agents.confirm.hint')}</p>
        </section>
    );
}

// ---- A player: where their own contract status stands -----------------------------------------------------------

/** Where each state sends the player to act (none: nothing to do there). */
const SELF_LINKS: Partial<Record<SelfState, { page: 'passport' | 'clubs' | 'value' | 'career'; edit?: boolean }>> = {
    no_profile: { page: 'passport', edit: true },
    no_birth_date: { page: 'passport', edit: true },
    not_in_search: { page: 'clubs' },
    not_shared: { page: 'value' },
    not_given: { page: 'value' },
    out_of_date: { page: 'value' },
    no_club: { page: 'career' },
    club_not_found: { page: 'career' },
    rejected: { page: 'value' },
    team_rejected: { page: 'value' },
};

/** States with a declaration to show (the months or "free agent" and the day). */
const DECLARED: SelfState[] = ['no_club', 'club_not_found', 'club_ambiguous', 'pending', 'rejected', 'confirmed', 'team_confirmed', 'team_rejected'];

/** No contract status can be declared yet (no passport, no date of birth, under 18): no link to My estimated value. */
const NO_VALUE_LINK: SelfState[] = ['no_profile', 'no_birth_date', 'minor'];

function SelfView({ me, card }: { me: Me; card: Card | null }) {
    const t = useT();
    const { intl } = useLocale();
    const target = SELF_LINKS[me.state];
    const date = (d: string | null) => (d ? shortDate(d, intl) : '');

    return (
        <>
            <section className={cn(panel, 'mb-5')}>
                <h2 className={sub}>{t('free_agents.self.title')}</h2>
                <p className="text-mute mt-1 text-sm">{t('free_agents.self.text')}</p>
                <p className="mt-3 text-[15px]" role="status">
                    {t(`free_agents.self.state.${me.state}`, { club: isolate(me.club ?? ''), date: date(me.decided_on) })}
                    {target && (
                        <>
                            {' '}
                            <Link href={target.edit ? `${pagePath(target.page)}?edit=1` : pagePath(target.page)} className={link}>
                                {t(`nav.${target.page}`)}
                            </Link>
                        </>
                    )}
                </p>
                {DECLARED.includes(me.state) && me.declared_on && (
                    <p className="text-mute mt-2 text-sm">
                        {me.free_agent || me.declared_months === null
                            ? t('free_agents.confirm.declared_free', { date: date(me.declared_on) })
                            : t('free_agents.confirm.declared_months', { count: me.declared_months, date: date(me.declared_on) })}
                        {me.state === 'rejected' && me.decided_on && ` · ${t('free_agents.confirm.rejected', { date: date(me.decided_on) })}`}
                    </p>
                )}
                {me.state === 'team_rejected' && me.team_reason && (
                    <p className="mt-2 text-sm [overflow-wrap:anywhere]">
                        {t('free_agents.self.team_reason')} <span dir="auto">{me.team_reason}</span>
                    </p>
                )}
                {/* The declaration itself lives in My estimated value (months left, shown to clubs or not). */}
                {target?.page !== 'value' && !NO_VALUE_LINK.includes(me.state) && (
                    <p className="mt-2">
                        <Link href={pagePath('value')} className={linkBtn}>
                            {t('nav.value')}
                        </Link>
                    </p>
                )}
            </section>
            {card && (
                <div className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                    <PlayerCard player={card} preview />
                </div>
            )}
            <Notes />
        </>
    );
}

function Notes() {
    const t = useT();
    return (
        <div className="text-mute mt-4 space-y-1.5 text-[13px]">
            <p>{t('free_agents.note')}</p>
            <p>{t('compare.notes.value')}</p>
        </div>
    );
}
