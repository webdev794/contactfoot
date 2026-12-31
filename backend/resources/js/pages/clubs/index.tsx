import { SaverVideo, type Playback } from '@/components/media/saver-video';
import { DirectoryDialog, fieldLabel, linkBtn, panel } from '@/components/network/directory';
import { PlayerAvatar } from '@/components/network/player-avatar';
import { TeamHiddenNote } from '@/components/network/profile-report';
import { btnGhost, btnPitch, btnSun } from '@/components/opportunities/offer-card';
import { FieldError, inputClass } from '@/components/passport/fields';
import { openAuthDialog } from '@/components/site/account-menu';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { pagePath } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Head, Link, router, useForm } from '@inertiajs/react';
import * as Dialog from '@radix-ui/react-dialog';
import { Play, Star } from 'lucide-react';
import { FormEvent, useEffect, useMemo, useState } from 'react';

/** What a verified club sees of a player: never email, phone or date of birth (the age is computed by the server). */
interface Player {
    id: number;
    /** Passport id, for the Compare button (Compare players picks passports, never user ids). */
    profile: number;
    name: string;
    /** Profile photo: the viewer's short-lived link (ProfilePhoto::urlFor), null = initials. */
    photo: string | null;
    position: string | null;
    age: number | null;
    minor: boolean;
    /** Country of origin. */
    country: string | null;
    second_nationality: string | null;
    /** codes/player_sexes.json */
    sex: string | null;
    strong_foot: string | null;
    height_cm: number | null;
    current_club: string | null;
    completeness: number;
    has_video: boolean;
    /** Latest video the club may watch (short-lived link, data saver playback), null when none. */
    video: ({ title: string | null } & Playback) | null;
    shortlisted: boolean;
    /** Latest trial date this club invited the player for (Y-m-d). */
    invited_for: string | null;
    /** Why the club can't invite now (translation key), null when it can. */
    inviteBlock: string | null;
}

interface Filters {
    position: string | null;
    region: string | null;
    country: string | null;
    sex: string | null;
    video: boolean;
    dual: boolean;
    shortlist: boolean;
    /** null = any age. */
    max_age: number | null;
}

interface Search {
    players: Player[];
    total: number;
    shortlistCount: number;
    regionCounts: Record<string, number>;
    countryCounts: Record<string, number>;
}

interface Note {
    id: number;
    /** False: the player is no longer in the talent search (hidden, or an under-18 without a consenting guardian). */
    available: boolean;
    /** Null when not available. */
    player: string | null;
    rating: number;
    body: string;
    author: string | null;
    at: string | null;
}

interface AcademyRow {
    id: number;
    name: string;
    category: string;
    goal: string;
    progress: number;
}

interface ClubOffer {
    id: number;
    position: string | null;
    type: string;
    country: string | null;
    closes_at: string | null;
    applications: number;
}

interface Options {
    positions: string[];
    regions: string[];
    sexes: string[];
    categories: string[];
    ageMin: number;
    ageMax: number;
    maxNote: number;
    maxMessage: number;
    inviteFrom: string;
    inviteTo: string;
}

type Mode = 'guest' | 'player' | 'club_unverified' | 'recruiter' | 'other';

interface Props {
    stats: { open_offers: number; countries_covered: number; new_today: number };
    mode: Mode;
    myListing: {
        hasProfile: boolean;
        inSearch: boolean;
        hasBirthDate: boolean;
        /** Q18: under 18, and whether a guardian has given consent (needed to be found). */
        minor: boolean;
        hasGuardian: boolean;
        suspended: boolean;
        shown: boolean;
        /** Hidden by the Contactfoot team after a report, with its reason (decisions.md 2026-12-31). */
        teamHidden: { reason: string | null } | null;
    } | null;
    clubName: string | null;
    filters?: Filters;
    search?: Search;
    notes?: Note[];
    notePlayers?: { id: number; name: string }[];
    academy?: AcademyRow[];
    clubOffers?: ClubOffer[];
    options?: Options;
}

const tag = 'inline-flex items-center rounded-full bg-soft px-2.5 py-0.5 text-[13px] font-semibold';

function useDate() {
    const { intl } = useLocale();
    return useMemo(() => {
        const f = new Intl.DateTimeFormat(intl, { day: 'numeric', month: 'short', year: 'numeric' });
        return (d: string | null) => (d ? f.format(new Date(d.length === 10 ? `${d}T12:00:00` : d)) : '');
    }, [intl]);
}

export default function Clubs(props: Props) {
    const t = useT();
    const { number } = useLocale();
    const { stats, mode } = props;

    return (
        <SiteLayout
            hero={
                <SiteHero
                    title={t('talent.hero.title')}
                    subtitle={t('talent.hero.subtitle')}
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
            <Head title={t('nav.clubs')} />
            {mode === 'recruiter' && props.filters && props.search && props.options ? (
                <Recruiter {...props} filters={props.filters} search={props.search} options={props.options} />
            ) : (
                <AccessPanel mode={mode} myListing={props.myListing} />
            )}
        </SiteLayout>
    );
}

// ---- Not a verified club: what the page is for, and the player's own choice ------------------------------------

function AccessPanel({ mode, myListing }: { mode: Mode; myListing: Props['myListing'] }) {
    const t = useT();
    return (
        <div className="flex flex-col gap-4">
            {mode === 'player' && <MyListingPanel listing={myListing} />}
            <section className="border-line bg-mint/60 rounded-[14px] border p-[18px] dark:bg-transparent">
                <h2 className="text-[22px] leading-tight">{t('talent.access.title')}</h2>
                <p className="text-mute mt-1.5 text-sm">{t('talent.access.text')}</p>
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
                {mode === 'other' && <p className="mt-3 text-sm font-semibold">{t('talent.access.other')}</p>}
            </section>
        </div>
    );
}

/** A player's own choice: found by verified clubs or not (also in My passport). Saved at once (limiter "passport"). */
function MyListingPanel({ listing }: { listing: Props['myListing'] }) {
    const t = useT();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    if (!listing || listing.suspended) return null;

    const text = !listing.hasProfile
        ? t('talent.mine.no_profile')
        : !listing.hasBirthDate
          ? t('talent.mine.no_birth_date')
          : listing.shown
            ? t('talent.mine.shown')
            : listing.inSearch && listing.minor && !listing.hasGuardian
              ? t('talent.mine.needs_guardian')
              : t('talent.mine.hidden');

    const toggle = () => {
        setBusy(true);
        setError(null);
        router.put(
            route('clubs.listing'),
            { in_talent_search: !listing.inSearch },
            {
                preserveScroll: true,
                onError: (errs) => setError(errs.in_talent_search ?? Object.values(errs)[0] ?? 'clubs.errors.invalid'),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <section className={cn(panel, 'flex flex-wrap items-center justify-between gap-3')}>
            <div className="min-w-0 flex-1 basis-80">
                <h2 className="text-[22px] leading-tight">{t('talent.mine.title')}</h2>
                {listing.teamHidden ? <TeamHiddenNote hidden={listing.teamHidden} /> : <p className="text-mute mt-1 text-sm">{text}</p>}
                <FieldError message={error ?? undefined} />
            </div>
            <div className="flex flex-wrap gap-2.5">
                <Link href={`${pagePath('passport')}?edit=1`} className={listing.hasProfile && listing.hasBirthDate ? btnGhost : btnSun}>
                    {t('talent.mine.edit')}
                </Link>
                {listing.inSearch && listing.minor && !listing.hasGuardian && (
                    <Link href={`${pagePath('passport')}?guardian=1`} className={btnSun}>
                        {t('home.steps.link_guardian')}
                    </Link>
                )}
                {listing.hasProfile && (
                    <button type="button" onClick={toggle} disabled={busy} className={listing.inSearch ? btnGhost : btnSun}>
                        {listing.inSearch ? t('talent.mine.hide') : t('talent.mine.show')}
                    </button>
                )}
            </div>
        </section>
    );
}

// ---- Verified club: search, cards, tools ---------------------------------------------------------------------------

type RecruiterProps = Props & { filters: Filters; search: Search; options: Options };

function Recruiter({ filters, search, options, notes = [], notePlayers = [], academy = [], clubOffers = [] }: RecruiterProps) {
    const t = useT();
    const { number, intl } = useLocale();
    const label = useLabels();
    const [inviting, setInviting] = useState<Player | null>(null);
    const [age, setAge] = useState(filters.max_age ?? options.ageMax);

    const apply = (next: Partial<Filters>) => {
        const f = { ...filters, ...next };
        // A new region resets a country of another region.
        if (next.region !== undefined && next.country === undefined) f.country = null;
        const query: Record<string, string | number> = {};
        (['position', 'region', 'country', 'sex'] as const).forEach((k) => f[k] && (query[k] = f[k] as string));
        (['video', 'dual', 'shortlist'] as const).forEach((k) => f[k] && (query[k] = 1));
        if (f.max_age !== null) query.max_age = f.max_age;
        router.get(route('clubs'), query, { only: ['search', 'filters'], preserveState: true, preserveScroll: true, replace: true });
    };

    // The age slider asks the server once the club stops moving it.
    useEffect(() => {
        const wanted = age >= options.ageMax ? null : age;
        if (wanted === filters.max_age) return;
        const id = window.setTimeout(() => apply({ max_age: wanted }), 350);
        return () => window.clearTimeout(id);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [age]);

    const countries = useMemo(() => {
        const collator = new Intl.Collator(intl);
        const list = Object.entries(search.countryCounts).map(([code, count]) => ({ code, count, name: label.country(code) }));
        if (filters.country && !search.countryCounts[filters.country])
            list.push({ code: filters.country, count: 0, name: label.country(filters.country) });
        return list.sort((a, b) => collator.compare(a.name, b.name));
    }, [search.countryCounts, filters.country, label, intl]);

    const segBtn = (on: boolean) => cn('min-h-11 px-3.5 font-semibold', on ? 'bg-pitch text-white' : 'text-ink hover:text-pitch-2 bg-transparent');
    const check = 'flex min-h-11 items-center gap-2 text-[15px] font-semibold';
    const shown = search.players.length;

    return (
        <>
            <div className="flex flex-wrap items-center gap-2.5">
                <select
                    className={cn(inputClass, 'w-auto min-w-44 flex-1 sm:flex-none')}
                    value={filters.position ?? ''}
                    onChange={(e) => apply({ position: e.target.value || null })}
                    aria-label={t('talent.filters.position')}
                >
                    <option value="">{t('talent.filters.all_positions')}</option>
                    {options.positions.map((p) => (
                        <option key={p} value={p}>
                            {label.position(p)}
                        </option>
                    ))}
                </select>
                <select
                    className={cn(inputClass, 'w-auto min-w-44 flex-1 sm:flex-none')}
                    value={filters.region ?? ''}
                    onChange={(e) => apply({ region: e.target.value || null })}
                    aria-label={t('talent.filters.region')}
                >
                    <option value="">{t('talent.filters.all_regions')}</option>
                    {options.regions.map((r) => (
                        <option key={r} value={r} disabled={!search.regionCounts[r] && filters.region !== r}>
                            {`${t(`african_regions.${r}`)} (${number(search.regionCounts[r] ?? 0)})`}
                        </option>
                    ))}
                </select>
                <select
                    className={cn(inputClass, 'w-auto min-w-44 flex-1 sm:flex-none')}
                    value={filters.country ?? ''}
                    onChange={(e) => apply({ country: e.target.value || null })}
                    aria-label={t('talent.filters.country')}
                >
                    <option value="">{t('talent.filters.all_countries')}</option>
                    {countries.map((c) => (
                        <option key={c.code} value={c.code}>
                            {`${c.name} (${number(c.count)})`}
                        </option>
                    ))}
                </select>
                <div
                    role="group"
                    aria-label={t('talent.filters.sex')}
                    className="border-line bg-surface focus-inset flex flex-wrap overflow-hidden rounded-[10px] border"
                >
                    {[
                        [null, t('talent.filters.all')],
                        ['male', t('talent.filters.men')],
                        ['female', t('talent.filters.women')],
                    ].map(([value, text]) => (
                        <button
                            key={value ?? 'all'}
                            type="button"
                            aria-pressed={filters.sex === value}
                            onClick={() => apply({ sex: value })}
                            className={segBtn(filters.sex === value)}
                        >
                            {text}
                        </button>
                    ))}
                </div>
                <label className={check}>
                    <input type="checkbox" className="size-5" checked={filters.video} onChange={(e) => apply({ video: e.target.checked })} />
                    {t('talent.filters.video')}
                </label>
                <label className={check}>
                    <input type="checkbox" className="size-5" checked={filters.dual} onChange={(e) => apply({ dual: e.target.checked })} />
                    {t('talent.filters.dual')}
                </label>
                <label className={check}>
                    <input type="checkbox" className="size-5" checked={filters.shortlist} onChange={(e) => apply({ shortlist: e.target.checked })} />
                    {t('talent.filters.shortlist')}
                </label>
            </div>
            <label className="mt-3 flex max-w-sm items-center gap-3 text-[15px] font-semibold">
                <span className="shrink-0">{t('talent.filters.max_age')}</span>
                <input
                    type="range"
                    min={options.ageMin}
                    max={options.ageMax}
                    value={age}
                    onChange={(e) => setAge(Number(e.target.value))}
                    className="accent-pitch-2 min-w-0 flex-1"
                    aria-valuetext={age >= options.ageMax ? t('talent.filters.any_age', { age: number(options.ageMax) }) : number(age)}
                />
                <b className="w-16 shrink-0" aria-hidden>
                    {age >= options.ageMax ? t('talent.filters.any_age', { age: number(options.ageMax) }) : number(age)}
                </b>
            </label>

            <p className="text-mute mt-3 text-sm" aria-live="polite">
                {`${t('talent.count.profiles', { count: search.total })} · ${t('talent.count.shortlist', { count: search.shortlistCount })}`}
                {search.total > shown && ` · ${t('talent.count.first', { shown: number(shown) })}`}
            </p>

            <div className="mt-3">
                {shown === 0 ? (
                    <p className={cn(panel, 'text-mute text-center')}>
                        {search.total === 0 && Object.values(search.regionCounts).every((n) => n === 0) && !filters.shortlist
                            ? t('talent.empty.none')
                            : t('talent.empty.filtered')}
                    </p>
                ) : (
                    // grid-cols-1: on a phone the column may shrink, so a long word in a name wraps in its card (B140).
                    <ul className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                        {search.players.map((p) => (
                            <li key={p.id}>
                                <PlayerCard player={p} onInvite={() => setInviting(p)} />
                            </li>
                        ))}
                    </ul>
                )}
            </div>
            <p className="text-mute mt-4 text-[13px]">{t('talent.note')}</p>

            <Tools
                notes={notes}
                notePlayers={notePlayers}
                searchPlayers={search.players}
                academy={academy}
                clubOffers={clubOffers}
                options={options}
            />

            <InviteDialog player={inviting} options={options} onClose={() => setInviting(null)} />
        </>
    );
}

function useMetaLine() {
    const t = useT();
    const label = useLabels();
    return (p: Player) =>
        [label.position(p.position), p.age !== null ? t('talent.card.age', { count: p.age }) : '', label.country(p.country)]
            .filter(Boolean)
            .join(' · ');
}

function PlayerCard({ player: p, onInvite }: { player: Player; onInvite: () => void }) {
    const t = useT();
    const label = useLabels();
    const { intl, number } = useLocale();
    const date = useDate();
    const metaLine = useMetaLine();
    const [watching, setWatching] = useState(false);
    const [busy, setBusy] = useState(false);
    const height = p.height_cm ? new Intl.NumberFormat(intl, { minimumFractionDigits: 2, maximumFractionDigits: 2 }).format(p.height_cm / 100) : null;

    const toggleShortlist = () => {
        setBusy(true);
        const opts = { preserveScroll: true, preserveState: true, onFinish: () => setBusy(false) };
        if (p.shortlisted) router.delete(route('clubs.unshortlist', p.id), opts);
        else router.post(route('clubs.shortlist', p.id), {}, opts);
    };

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
                {p.has_video && (
                    <li>
                        <span className={tag}>{t('talent.card.video')}</span>
                    </li>
                )}
                {p.strong_foot && (
                    <li>
                        <span className={tag}>{t('talent.card.foot', { foot: label.foot(p.strong_foot).toLocaleLowerCase(intl) })}</span>
                    </li>
                )}
                {height && (
                    <li>
                        <span className={tag}>{t('talent.card.height', { height })}</span>
                    </li>
                )}
                {p.second_nationality && (
                    <li>
                        <span className={cn(tag, 'bg-sun text-[#2b2000]')}>
                            {t('talent.card.dual', { country: label.country(p.second_nationality) })}
                        </span>
                    </li>
                )}
                {p.sex === 'female' && (
                    <li>
                        <span className={tag}>{t('talent.card.womens')}</span>
                    </li>
                )}
                {p.minor && (
                    <li>
                        <span className={cn(tag, 'bg-[#d93a2b] text-white')}>{t('talent.card.minor')}</span>
                    </li>
                )}
            </ul>
            {p.current_club && (
                <p className="text-mute mt-2 text-sm break-words">
                    {t('talent.card.club', { club: '' })}
                    <span dir="auto">{p.current_club}</span>
                </p>
            )}
            <div className="mt-auto pt-3">
                <div className="flex flex-wrap items-center justify-between gap-2">
                    <div className="leading-none">
                        <span className="font-display text-pitch-2 dark:text-sun text-[30px] font-extrabold">{number(p.completeness)}%</span>
                        <small className="text-mute block text-xs">{t('home.counters.passport_complete')}</small>
                    </div>
                    <div className="flex flex-wrap items-center justify-end gap-2">
                        <button
                            type="button"
                            onClick={toggleShortlist}
                            disabled={busy}
                            aria-pressed={p.shortlisted}
                            aria-label={
                                p.shortlisted ? t('talent.card.shortlist_remove', { name: p.name }) : t('talent.card.shortlist_add', { name: p.name })
                            }
                            title={
                                p.shortlisted ? t('talent.card.shortlist_remove', { name: p.name }) : t('talent.card.shortlist_add', { name: p.name })
                            }
                            className={cn(
                                'flex size-11 items-center justify-center rounded-[10px] border',
                                p.shortlisted ? 'bg-sun border-sun text-[#2b2000]' : 'border-line text-mute hover:border-pitch-2',
                            )}
                        >
                            <Star className={cn('size-5', p.shortlisted && 'fill-current')} aria-hidden />
                        </button>
                        <Link
                            href={route('compare_players', { player: p.profile })}
                            className={btnGhost}
                            aria-label={t('talent.card.compare_label', { name: p.name })}
                            title={t('talent.card.compare_label', { name: p.name })}
                        >
                            {t('talent.card.compare')}
                        </Link>
                        <button type="button" onClick={onInvite} className={btnPitch}>
                            {t('talent.card.invite')}
                        </button>
                    </div>
                </div>
                {p.invited_for && (
                    <p className="text-pitch-2 dark:text-sun mt-2 text-sm font-semibold">{t('talent.card.invited', { date: date(p.invited_for) })}</p>
                )}
                {p.video?.url && (
                    <button type="button" onClick={() => setWatching((v) => !v)} className={cn(linkBtn, 'mt-2')} aria-expanded={watching}>
                        <Play className="me-1 inline size-3.5" aria-hidden />
                        {t('passport.watch_video')}
                    </button>
                )}
                {watching && p.video?.url && (
                    <SaverVideo video={p.video} label={p.video.title || p.name} className="mt-2 aspect-video w-full rounded-[10px]" />
                )}
            </div>
        </article>
    );
}

/** forclubsinvite_popup.png: trial date and message, sent as the first message of a conversation in Messages. */
function InviteDialog({ player, options, onClose }: { player: Player | null; options: Options; onClose: () => void }) {
    const t = useT();
    const metaLine = useMetaLine();
    const defaultDate = () => {
        const d = new Date();
        d.setDate(d.getDate() + 30);
        const iso = `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
        return iso < options.inviteFrom ? options.inviteFrom : iso;
    };
    const [date, setDate] = useState('');
    const [message, setMessage] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    const [sentTo, setSentTo] = useState<string | null>(null);
    // A new player gets a fresh form (a text meant for one player never goes to another, B67).
    const [formFor, setFormFor] = useState<number | null>(null);
    if (player && player.id !== formFor) {
        setFormFor(player.id);
        setDate(defaultDate());
        setMessage(t('talent.invite.default'));
        setError(null);
        setSentTo(null);
    }
    // Closed after a sent invitation: the next opening (same player too) starts a new invitation (B73).
    if (!player && sentTo !== null) {
        setSentTo(null);
        setFormFor(null);
    }

    const send = (e: FormEvent) => {
        e.preventDefault();
        if (!player) return;
        if (!date) return setError('clubs.errors.date_required');
        if (message.trim() === '') return setError('clubs.errors.message_required');
        setBusy(true);
        setError(null);
        router.post(
            route('clubs.invite', player.id),
            { trial_date: date, message: message.trim() },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => setSentTo(player.name),
                onError: (errs) => setError(errs.invite ?? errs.trial_date ?? errs.message ?? Object.values(errs)[0] ?? 'clubs.errors.invalid'),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <DirectoryDialog open={player !== null} onClose={onClose} title={player ? t('talent.invite.title', { name: player.name }) : ''}>
            {player && (
                <>
                    <p className="text-mute mt-1.5 text-sm">{metaLine(player)}</p>
                    {sentTo ? (
                        <>
                            <p role="status" className="bg-mint mt-4 rounded-[10px] p-3 text-sm font-semibold dark:bg-transparent">
                                {t('talent.invite.sent', { name: sentTo })}
                            </p>
                            <div className="mt-5 flex flex-wrap justify-end gap-2.5">
                                <Link href={pagePath('messages')} className={btnGhost}>
                                    {t('talent.invite.open_messages')}
                                </Link>
                                <Dialog.Close type="button" className={btnPitch}>
                                    {t('agents.contact.close')}
                                </Dialog.Close>
                            </div>
                        </>
                    ) : player.inviteBlock ? (
                        <>
                            <p role="alert" className="bg-sun/30 mt-4 rounded-[10px] p-3 text-sm">
                                {t('talent.invite.blocked')} {t(player.inviteBlock)}
                            </p>
                            <div className="mt-5 flex justify-end">
                                <Dialog.Close type="button" className={btnGhost}>
                                    {t('agents.contact.close')}
                                </Dialog.Close>
                            </div>
                        </>
                    ) : (
                        <form onSubmit={send} className="mt-4 flex flex-col gap-3" noValidate>
                            <label className={fieldLabel}>
                                {t('talent.invite.date')}
                                <input
                                    type="date"
                                    className={inputClass}
                                    value={date}
                                    min={options.inviteFrom}
                                    max={options.inviteTo}
                                    onChange={(e) => {
                                        setDate(e.target.value);
                                        setError(null);
                                    }}
                                    required
                                />
                            </label>
                            <label className={fieldLabel}>
                                {t('talent.invite.message')}
                                <textarea
                                    className={cn(inputClass, 'min-h-28')}
                                    value={message}
                                    onChange={(e) => {
                                        setMessage(e.target.value);
                                        setError(null);
                                    }}
                                    maxLength={options.maxMessage}
                                    rows={4}
                                    required
                                    dir="auto"
                                />
                            </label>
                            {player.minor && <p className="bg-soft rounded-[10px] p-2.5 text-sm">{t('talent.invite.minor')}</p>}
                            <p className="text-mute text-[13px]">{t('talent.invite.how')}</p>
                            <FieldError message={error ?? undefined} />
                            <div className="mt-2 flex flex-wrap justify-end gap-2.5">
                                <Dialog.Close type="button" className={btnGhost}>
                                    {t('passport.edit.cancel')}
                                </Dialog.Close>
                                <button type="submit" disabled={busy} className={btnPitch}>
                                    {t('talent.invite.send')}
                                </button>
                            </div>
                        </form>
                    )}
                </>
            )}
        </DirectoryDialog>
    );
}

// ---- Recruiter tools: my posted offers, scouting notes, my academy ---------------------------------------------------

type Tab = 'offers' | 'notes' | 'academy';

function Tools({
    notes,
    notePlayers,
    searchPlayers,
    academy,
    clubOffers,
    options,
}: {
    notes: Note[];
    notePlayers: { id: number; name: string }[];
    searchPlayers: Player[];
    academy: AcademyRow[];
    clubOffers: ClubOffer[];
    options: Options;
}) {
    const t = useT();
    const [tab, setTab] = useState<Tab>('offers');
    const tabs: [Tab, string][] = [
        ['offers', t('talent.tools.offers')],
        ['notes', t('talent.tools.notes')],
        ['academy', t('talent.tools.academy')],
    ];

    return (
        <section className="mt-8" aria-labelledby="tools-title">
            <h2 id="tools-title" className="text-[26px] leading-tight">
                {t('talent.tools.title')}
            </h2>
            <div
                role="tablist"
                className="border-line bg-surface focus-inset mt-3 inline-flex max-w-full flex-wrap overflow-hidden rounded-[10px] border"
            >
                {tabs.map(([id, text]) => (
                    <button
                        key={id}
                        type="button"
                        role="tab"
                        id={`tab-${id}`}
                        aria-selected={tab === id}
                        aria-controls={`panel-${id}`}
                        onClick={() => setTab(id)}
                        className={cn('min-h-11 px-4 font-semibold', tab === id ? 'bg-pitch text-white' : 'text-ink hover:text-pitch-2')}
                    >
                        {text}
                    </button>
                ))}
            </div>
            <p className="text-mute mt-2 text-[13px]">{t('talent.tools.private')}</p>
            <div role="tabpanel" id={`panel-${tab}`} aria-labelledby={`tab-${tab}`} className="mt-4">
                {tab === 'offers' && <OffersTab offers={clubOffers} />}
                {tab === 'notes' && <NotesTab notes={notes} notePlayers={notePlayers} searchPlayers={searchPlayers} options={options} />}
                {tab === 'academy' && <AcademyTab rows={academy} options={options} />}
            </div>
        </section>
    );
}

function OffersTab({ offers }: { offers: ClubOffer[] }) {
    const t = useT();
    const label = useLabels();
    const date = useDate();
    return (
        <div className="flex flex-col gap-3">
            {offers.length === 0 ? (
                <p className="text-mute text-sm">{t('talent.offers.empty')}</p>
            ) : (
                <ul className="flex flex-col gap-2">
                    {offers.map((o) => (
                        <li key={o.id} className={cn(panel, 'flex flex-wrap items-center justify-between gap-2 py-3')}>
                            <div className="min-w-0">
                                <b>{[label.position(o.position), label.offerType(o.type)].filter(Boolean).join(' · ')}</b>
                                <p className="text-mute text-sm">
                                    {[label.country(o.country), o.closes_at ? `${t('home.closes')} ${date(o.closes_at)}` : '']
                                        .filter(Boolean)
                                        .join(' · ')}
                                </p>
                            </div>
                            <Link href={route('club_offers', { offer: o.id })} className={linkBtn}>
                                {t('talent.offers.applications', { count: o.applications })}
                            </Link>
                        </li>
                    ))}
                </ul>
            )}
            <div className="flex flex-wrap gap-2.5">
                <Link href={pagePath('club_offers')} className={btnGhost}>
                    {t('talent.offers.manage')}
                </Link>
                <Link href={`${pagePath('club_offers')}?new=1`} className={btnSun}>
                    {t('club_offers.new')}
                </Link>
            </div>
        </div>
    );
}

const stars = (n: number) => '★'.repeat(n) + '☆'.repeat(5 - n);

function NotesTab({
    notes,
    notePlayers,
    searchPlayers,
    options,
}: {
    notes: Note[];
    notePlayers: { id: number; name: string }[];
    searchPlayers: Player[];
    options: Options;
}) {
    const t = useT();
    const date = useDate();
    const form = useForm({ player_id: '', rating: '5', body: '' });
    const errors = form.errors as Record<string, string | undefined>;
    const shortlistIds = new Set(notePlayers.map((p) => p.id));
    const others = searchPlayers.filter((p) => !shortlistIds.has(p.id));

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('clubs.notes.store'), { preserveScroll: true, preserveState: true, onSuccess: () => form.reset('body') });
    };
    const remove = (id: number) => {
        if (window.confirm(t('talent.notes.delete_confirm')))
            router.delete(route('clubs.notes.destroy', id), { preserveScroll: true, preserveState: true });
    };

    return (
        // grid-cols-1 and min-w-0 break-words: a long word in a player's name wraps in the note on a phone (B140).
        <div className="grid grid-cols-1 items-start gap-4 min-[900px]:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)]">
            <div className="flex flex-col gap-2.5">
                {notes.length === 0 ? (
                    <p className="text-mute text-sm">{t('talent.notes.empty')}</p>
                ) : (
                    notes.map((n) => (
                        <article key={n.id} className={panel}>
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                {n.available ? (
                                    <b className="min-w-0 break-words" dir="auto">
                                        {n.player ?? t('messages.deleted_user')}
                                    </b>
                                ) : (
                                    <b className="text-mute">{t('talent.notes.unavailable')}</b>
                                )}
                                <span
                                    className="dark:text-sun text-lg tracking-wider text-[#b38600]"
                                    role="img"
                                    aria-label={t('talent.notes.stars', { count: n.rating })}
                                >
                                    {stars(n.rating)}
                                </span>
                            </div>
                            <p className="mt-1.5 break-words whitespace-pre-line" dir="auto">
                                {n.body}
                            </p>
                            <div className="mt-1.5 flex flex-wrap items-center justify-between gap-2">
                                <span className="text-mute min-w-0 text-sm break-words">
                                    {t('talent.notes.by', { author: n.author ?? t('messages.deleted_user'), date: date(n.at) })}
                                </span>
                                <button type="button" onClick={() => remove(n.id)} className={linkBtn}>
                                    {t('career.delete')}
                                </button>
                            </div>
                        </article>
                    ))
                )}
            </div>
            <form onSubmit={submit} className={cn(panel, 'flex flex-col gap-3')} noValidate>
                <h3 className="text-[20px]">{t('talent.notes.new')}</h3>
                {notePlayers.length === 0 && others.length === 0 ? (
                    <p className="text-mute text-sm">{t('talent.notes.no_players')}</p>
                ) : (
                    <>
                        <label className={fieldLabel}>
                            {t('talent.notes.player')}
                            <select
                                className={inputClass}
                                value={form.data.player_id}
                                onChange={(e) => form.setData('player_id', e.target.value)}
                                required
                            >
                                <option value="">{t('talent.notes.choose')}</option>
                                {notePlayers.length > 0 && (
                                    <optgroup label={t('talent.notes.shortlisted')}>
                                        {notePlayers.map((p) => (
                                            <option key={p.id} value={p.id}>
                                                {p.name}
                                            </option>
                                        ))}
                                    </optgroup>
                                )}
                                {others.length > 0 && (
                                    <optgroup label={t('talent.notes.results')}>
                                        {others.map((p) => (
                                            <option key={p.id} value={p.id}>
                                                {p.name}
                                            </option>
                                        ))}
                                    </optgroup>
                                )}
                            </select>
                            <FieldError message={errors.player_id} />
                        </label>
                        <label className={fieldLabel}>
                            {t('talent.notes.rating')}
                            <select className={inputClass} value={form.data.rating} onChange={(e) => form.setData('rating', e.target.value)}>
                                {[5, 4, 3, 2, 1].map((r) => (
                                    <option key={r} value={r} aria-label={t('talent.notes.stars', { count: r })}>
                                        {'★'.repeat(r)}
                                    </option>
                                ))}
                            </select>
                            <FieldError message={errors.rating} />
                        </label>
                        <label className={fieldLabel}>
                            {t('talent.notes.observation')}
                            <textarea
                                className={cn(inputClass, 'min-h-24')}
                                value={form.data.body}
                                onChange={(e) => form.setData('body', e.target.value)}
                                maxLength={options.maxNote}
                                rows={4}
                                required
                                dir="auto"
                            />
                            <FieldError message={errors.body} />
                        </label>
                        <button type="submit" disabled={form.processing} className={cn(btnPitch, 'w-full')}>
                            {t('talent.notes.save')}
                        </button>
                    </>
                )}
            </form>
        </div>
    );
}

function AcademyTab({ rows, options }: { rows: AcademyRow[]; options: Options }) {
    const t = useT();
    const form = useForm({ name: '', category: options.categories[0] ?? 'U17', goal: '' });
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('clubs.academy.store'), { preserveScroll: true, preserveState: true, onSuccess: () => form.reset('name', 'goal') });
    };

    return (
        <div className="flex flex-col gap-3">
            {rows.length === 0 ? (
                <p className="text-mute text-sm">{t('talent.academy.empty')}</p>
            ) : (
                <div className={cn(panel, 'p-0')}>
                    <div className="text-mute hidden grid-cols-[1.3fr_.6fr_2fr_1.6fr_auto] gap-3 border-b px-[18px] py-2.5 text-sm font-semibold md:grid">
                        <span>{t('talent.academy.player')}</span>
                        <span>{t('talent.academy.category')}</span>
                        <span>{t('talent.academy.goal')}</span>
                        <span>{t('talent.academy.progress')}</span>
                        <span className="w-16" />
                    </div>
                    <ul>
                        {rows.map((r) => (
                            <AcademyRowView key={r.id} row={r} />
                        ))}
                    </ul>
                </div>
            )}
            <form onSubmit={submit} className="flex flex-wrap items-start gap-2.5" noValidate>
                <label className="min-w-48 flex-1">
                    <input
                        className={inputClass}
                        value={form.data.name}
                        onChange={(e) => form.setData('name', e.target.value)}
                        placeholder={t('talent.academy.name')}
                        aria-label={t('talent.academy.name')}
                        maxLength={100}
                        required
                        dir="auto"
                    />
                    <FieldError message={errors.name} />
                </label>
                <label>
                    <select
                        className={cn(inputClass, 'w-auto')}
                        value={form.data.category}
                        onChange={(e) => form.setData('category', e.target.value)}
                        aria-label={t('talent.academy.category')}
                    >
                        {options.categories.map((c) => (
                            <option key={c} value={c}>
                                {c}
                            </option>
                        ))}
                    </select>
                    <FieldError message={errors.category} />
                </label>
                <label className="min-w-56 flex-[2]">
                    <input
                        className={inputClass}
                        value={form.data.goal}
                        onChange={(e) => form.setData('goal', e.target.value)}
                        placeholder={t('talent.academy.development_goal')}
                        aria-label={t('talent.academy.development_goal')}
                        maxLength={200}
                        required
                        dir="auto"
                    />
                    <FieldError message={errors.goal} />
                </label>
                <button type="submit" disabled={form.processing} className={btnPitch}>
                    {t('talent.academy.add')}
                </button>
            </form>
        </div>
    );
}

/** One academy player; the progress is saved shortly after the slider stops moving. */
function AcademyRowView({ row }: { row: AcademyRow }) {
    const t = useT();
    const { percent } = useLocale();
    const [progress, setProgress] = useState(row.progress);
    const [error, setError] = useState<string | null>(null);

    useEffect(() => {
        if (progress === row.progress) return;
        const id = window.setTimeout(
            () =>
                router.patch(
                    route('clubs.academy.update', row.id),
                    { progress },
                    { preserveScroll: true, preserveState: true, onError: (errs) => setError(Object.values(errs)[0] ?? 'clubs.errors.invalid') },
                ),
            500,
        );
        return () => window.clearTimeout(id);
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [progress]);

    const remove = () => {
        if (window.confirm(t('talent.academy.remove_confirm', { name: row.name })))
            router.delete(route('clubs.academy.destroy', row.id), { preserveScroll: true, preserveState: true });
    };

    return (
        <li className="border-line grid grid-cols-[1fr_auto] items-center gap-x-3 gap-y-1 border-b px-[18px] py-3 last:border-b-0 md:grid-cols-[1.3fr_.6fr_2fr_1.6fr_auto]">
            <b className="break-words" dir="auto">
                {row.name}
            </b>
            <span className="text-mute text-sm md:text-base md:text-inherit">{row.category}</span>
            <span className="col-span-2 break-words md:col-span-1" dir="auto">
                {row.goal}
            </span>
            <span className="col-span-2 flex items-center gap-2 md:col-span-1">
                <input
                    type="range"
                    min={0}
                    max={100}
                    step={5}
                    value={progress}
                    onChange={(e) => setProgress(Number(e.target.value))}
                    className="accent-pitch-2 min-w-0 flex-1"
                    aria-label={`${t('talent.academy.progress')} ${row.name}`}
                    aria-valuetext={percent(progress)}
                />
                <b className="w-12 shrink-0 text-end">{percent(progress)}</b>
            </span>
            <button
                type="button"
                onClick={remove}
                className={cn(linkBtn, 'justify-self-start md:justify-self-end')}
                aria-label={t('talent.academy.remove', { name: row.name })}
            >
                {t('virtual_trials.remove')}
            </button>
            <span className="col-span-2 md:col-span-5">
                <FieldError message={error ?? undefined} />
            </span>
        </li>
    );
}
