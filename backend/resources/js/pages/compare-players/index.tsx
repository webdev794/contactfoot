import { panel } from '@/components/network/directory';
import { PlayerAvatar } from '@/components/network/player-avatar';
import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { openAuthDialog } from '@/components/site/account-menu';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { pagePath } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Head, Link, router } from '@inertiajs/react';
import { shortDate } from '@shared/i18n';
import { Fragment, ReactNode, useEffect, useMemo, useRef, useState } from 'react';

type Mode = 'guest' | 'recruiter' | 'self' | 'club_unverified' | 'other';
type Reliability = 'declared' | 'trial_day' | 'club_confirmed';
type ContractState = 'months' | 'free_agent' | 'unconfirmed' | 'not_given' | 'not_shared' | 'out_of_date' | 'minor';

/**
 * One column: what a verified club may see (ComparePlayersController::columns). Never email, phone, the date of birth,
 * user ids or the estimated value; `key` is the passport id used to pick players.
 */
interface Column {
    key: number;
    name: string;
    /** Profile photo: the viewer's short-lived link (ProfilePhoto::urlFor), null = initials. */
    photo: string | null;
    position: string | null;
    age: number | null;
    minor: boolean;
    /** Country of origin. */
    country: string | null;
    height_cm: number | null;
    strong_foot: string | null;
    sex: string | null;
    /**
     * Contract status (App\Services\ContractStatus::forClubs), only when the player chose to show it to clubs and the
     * player's current club confirmed it: "free_agent" or "months" (left to the confirmed end), with that club's name
     * and the day; "unconfirmed" otherwise (never says why). Never for under-18s or without a date of birth ("minor");
     * "out_of_date" when the months have run out or a free agent status is more than 6 months old.
     */
    contract: { state: ContractState; months: number | null; club: string | null; confirmed_on: string | null; by_team?: boolean };
    /** Latest season / academy year with matches in My career; goals and assists null when left blank (B125). */
    season: {
        matches: number;
        goals: number | null;
        assists: number | null;
        year: number;
        end_year: number | null;
        club: string;
        level: Reliability;
    } | null;
    completeness: number;
    /** Best check level of all the player's career entries (as My estimated value); "none" without any entry (B135). */
    reliability: Reliability | 'none';
    has_video: boolean;
}

interface PoolEntry {
    key: number;
    name: string;
    position: string | null;
    shortlisted: boolean;
}

interface Props {
    stats: { open_offers: number; countries_covered: number; new_today: number };
    mode: Mode;
    clubName: string | null;
    // Verified clubs
    pool?: PoolEntry[];
    /** Passport id per picker (null = empty picker, B128); `players` has one column per picked player, in this order. */
    selected?: (number | null)[];
    players?: Column[];
    maxSelected?: number;
    /** Translation key when a player in the link can't be compared (never says why), null otherwise. */
    notice?: string | null;
    // A player's own column
    me?: Column | null;
    myStatus?: { hasProfile: boolean; listed: boolean; contract: ContractState };
}

/** Column colours of the design (green, gold, red), also on the pickers' inline-start border. */
const COLOURS = [
    { border: 'border-s-pitch-2', text: 'text-pitch-2 dark:text-chalk', chip: 'bg-pitch-2 text-white' },
    { border: 'border-s-sun', text: 'text-[#8a5a00] dark:text-sun', chip: 'bg-sun text-[#2b2000]' },
    { border: 'border-s-alert', text: 'text-alert', chip: 'bg-alert text-white' },
];

const ATTRIBUTES = ['pace', 'shooting', 'passing', 'dribbling', 'defending', 'physical'] as const;

/** B126: picker changes are sent once the user pauses (keyboard arrows change a closed picker at each press). */
const PICK_DELAY_MS = 350;

const tagBase = 'inline-flex items-center rounded-full px-2.5 py-0.5 text-[13px] font-semibold';
/** Check level chip ("Data" row and under the season, B139: typed club names can't pass for a check level). */
const levelChip = 'inline-block rounded-[10px] px-2.5 py-0.5 text-[13px] leading-snug font-semibold';
/** B124: words in names and club names longer than this (in characters) get break points, see Typed. */
const LONG_WORD = 16;
const segmenter = typeof Intl.Segmenter === 'function' ? new Intl.Segmenter(undefined, { granularity: 'grapheme' }) : null;
const sub = 'font-display text-[22px] leading-tight';
const link = 'text-pitch-2 dark:text-sun font-semibold underline underline-offset-2';
/** Below lg one column that may shrink under the table's width, so the table scrolls inside its card (B124). */
const layoutGrid = 'grid grid-cols-1 items-start gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,22rem)]';

export default function ComparePlayers(props: Props) {
    const t = useT();
    const { number } = useLocale();
    const { stats, mode } = props;

    return (
        <SiteLayout
            hero={
                <SiteHero
                    title={t('pages.compare_players.title')}
                    subtitle={t('compare.subtitle')}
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
            <Head title={t('nav.compare_players')} />
            {mode === 'recruiter' && props.pool && props.players && props.selected ? (
                <Recruiter
                    pool={props.pool}
                    players={props.players}
                    selected={props.selected}
                    max={props.maxSelected ?? 3}
                    notice={props.notice ?? null}
                />
            ) : mode === 'self' && props.myStatus ? (
                <SelfView me={props.me ?? null} status={props.myStatus} />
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
            <p className="text-mute mt-1.5 text-sm">{t('compare.access.text')}</p>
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
            {mode === 'other' && <p className="mt-3 text-sm font-semibold">{t('compare.access.other')}</p>}
        </section>
    );
}

// ---- Verified club: pick up to three players of the talent search -----------------------------------------------

function Recruiter({
    pool,
    players,
    selected,
    max,
    notice,
}: {
    pool: PoolEntry[];
    players: Column[];
    selected: (number | null)[];
    max: number;
    notice: string | null;
}) {
    const t = useT();
    const label = useLabels();
    const shown = Array.from({ length: max }, (_, i) => selected[i] ?? null);
    // B126: the pickers are never disabled (that dropped the keyboard focus to the page): a choice shows at once in its
    // picker, is sent when the user pauses, and is dropped if the visit fails (e.g. too many actions), so the pickers
    // go back to the players shown in the table.
    const [pending, setPending] = useState<(number | null)[] | null>(null);
    const timer = useRef<number | undefined>(undefined);
    const latest = useRef(0);
    const slots = pending ?? shown;
    const busy = pending !== null;
    const shortlist = pool.filter((p) => p.shortlisted);
    const others = pool.filter((p) => !p.shortlisted);

    useEffect(() => () => window.clearTimeout(timer.current), []);

    const choose = (slot: number, value: string) => {
        const next = slots.map((k, i) => (i === slot ? (value === '' ? null : Number(value)) : k));
        const mine = ++latest.current;
        setPending(next);
        window.clearTimeout(timer.current);
        timer.current = window.setTimeout(() => {
            // B128: each picker keeps its place ("8,,10" = picker 2 empty); empty pickers at the end are left out.
            const parts = next.map((k) => (k === null ? '' : String(k)));
            while (parts.length > 0 && parts[parts.length - 1] === '') parts.pop();
            router.get(
                route('compare_players'),
                { players: parts.join(',') },
                {
                    preserveScroll: true,
                    preserveState: true,
                    replace: true,
                    // A newer choice is on its way: keep showing it.
                    onFinish: () => latest.current === mine && setPending(null),
                },
            );
        }, PICK_DELAY_MS);
    };

    // A link with a player the club can't compare (Compare button, old link): the picker stays empty, with this note.
    const noticeBox = notice && !busy && (
        <p role="status" className="bg-sun/30 mb-4 rounded-[10px] p-3 text-sm">
            {t(notice)}
        </p>
    );

    if (pool.length === 0) {
        return (
            <section className={cn(panel, 'mx-auto max-w-2xl px-6 py-10 text-center')}>
                {noticeBox}
                <h2 className={sub}>{t('nav.compare_players')}</h2>
                <p className="text-mute mx-auto mt-2 max-w-[52ch]">{t('compare.empty')}</p>
                <Link href={pagePath('clubs')} className={cn(btnPitch, 'mt-4')}>
                    {t('compare.open_talent')}
                </Link>
            </section>
        );
    }

    const option = (p: PoolEntry, slot: number) => (
        <option key={p.key} value={p.key} disabled={slots.some((k, i) => i !== slot && k === p.key)}>
            {/* B138: the name is isolated (FSI … PDI) so right-to-left marks typed in it can't turn the position around; the
                server leaves direction-control characters out of names (a typed PDI would close the isolate early). */}
            {`\u2068${p.name}\u2069`}
            {p.position ? ` · ${label.position(p.position)}` : ''}
        </option>
    );

    return (
        <>
            {noticeBox}
            <div className="mb-4 flex flex-wrap gap-3">
                {slots.map((key, slot) => (
                    <label key={slot} className="flex min-w-0 flex-1 basis-56 flex-col gap-1 text-sm font-semibold sm:max-w-[19rem] sm:flex-none">
                        <span className="sr-only">{t('compare.slot', { n: slot + 1 })}</span>
                        <select
                            value={key ?? ''}
                            onChange={(ev) => choose(slot, ev.target.value)}
                            className={cn(
                                'border-line bg-surface text-ink min-h-11 w-full rounded-[10px] border border-s-[6px] px-3 py-2 text-[15px] font-normal',
                                COLOURS[slot].border,
                            )}
                        >
                            {slot > 0 ? (
                                <option value="">{t('compare.none')}</option>
                            ) : (
                                // B127: nothing picked yet (e.g. an old link whose players left the talent search).
                                key === null && (
                                    <option value="" disabled>
                                        {t('compare.choose')}
                                    </option>
                                )
                            )}
                            {shortlist.length > 0 && (
                                <optgroup label={t('compare.group.shortlist')}>{shortlist.map((p) => option(p, slot))}</optgroup>
                            )}
                            {others.length > 0 && <optgroup label={t('compare.group.search')}>{others.map((p) => option(p, slot))}</optgroup>}
                        </select>
                    </label>
                ))}
            </div>

            <div className={layoutGrid}>
                <section
                    className={cn(panel, 'p-3 transition-opacity sm:p-5', busy && 'opacity-60')}
                    aria-label={t('compare.table_label')}
                    aria-busy={busy}
                >
                    {players.length > 0 ? (
                        <CompareTable players={players} colours={players.map((p) => Math.max(0, selected.indexOf(p.key)))} />
                    ) : (
                        <p className="text-mute p-2 text-sm">{t('compare.none_selected')}</p>
                    )}
                </section>
                <aside className="grid gap-5">
                    <AttributesLater self={false} />
                    <section className={panel}>
                        <h2 className={sub}>{t('compare.how.title')}</h2>
                        <p className="text-mute mt-1 text-sm">
                            {t('compare.how.shortlist')}{' '}
                            <Link href={pagePath('clubs')} className={link}>
                                {t('compare.open_talent')}
                            </Link>
                        </p>
                    </section>
                </aside>
            </div>
            <Notes highest />
        </>
    );
}

// ---- A player: their own column, as clubs see it ---------------------------------------------------------------

function SelfView({ me, status }: { me: Column | null; status: NonNullable<Props['myStatus']> }) {
    const t = useT();
    // B131: "minor" also covers a passport without a date of birth; tell that player what to add, and where.
    const noBirthDate = status.contract === 'minor' && me !== null && me.age === null;
    return (
        <>
            <section className={cn(panel, 'mb-5')}>
                <h2 className={sub}>{t('compare.self.title')}</h2>
                <p className="text-mute mt-1 text-sm">{t('compare.self.text')}</p>
                <ul className="mt-3 list-disc space-y-1.5 ps-5 text-[15px]">
                    {!status.hasProfile ? (
                        <li>
                            {t('compare.self.no_profile')}{' '}
                            <Link href={`${pagePath('passport')}?edit=1`} className={link}>
                                {t('nav.passport')}
                            </Link>
                        </li>
                    ) : (
                        <>
                            <li>
                                {status.listed ? t('compare.self.listed') : t('compare.self.not_listed')}{' '}
                                <Link href={pagePath('clubs')} className={link}>
                                    {t('nav.clubs')}
                                </Link>
                            </li>
                            <li>
                                {noBirthDate ? (
                                    <>
                                        {t('compare.self.contract.no_birth_date')}{' '}
                                        <Link href={`${pagePath('passport')}?edit=1`} className={link}>
                                            {t('nav.passport')}
                                        </Link>
                                    </>
                                ) : (
                                    <>
                                        {t(`compare.self.contract.${status.contract}`)}
                                        {/* Not confirmed yet: Free agents says where it stands (pending, club not on Contactfoot…). */}
                                        {status.contract !== 'minor' && (
                                            <>
                                                {' '}
                                                <Link href={pagePath(status.contract === 'unconfirmed' ? 'free_agents' : 'value')} className={link}>
                                                    {t(status.contract === 'unconfirmed' ? 'nav.free_agents' : 'nav.value')}
                                                </Link>
                                            </>
                                        )}
                                    </>
                                )}
                            </li>
                        </>
                    )}
                </ul>
            </section>
            {me && (
                <div className={layoutGrid}>
                    <section className={cn(panel, 'p-3 sm:p-5')} aria-label={t('compare.table_label')}>
                        <CompareTable players={[me]} colours={[0]} />
                    </section>
                    <aside className="grid gap-5">
                        <AttributesLater self />
                    </aside>
                </div>
            )}
            <Notes highest={false} />
        </>
    );
}

// ---- The table ---------------------------------------------------------------------------------------------------

/** "2025/26" for one season, "2019–2022" across years, as on My career. */
function seasonLabel(year: number, end: number | null): string {
    if (!end) return String(year);
    return end === year + 1 ? `${year}/${String(end).slice(-2)}` : `${year}–${end}`;
}

/**
 * Text typed by players (names, club names). B124: a word longer than LONG_WORD characters gets a break point (<wbr>)
 * every LONG_WORD characters, so it wraps inside its cell instead of widening the table; shorter words are never cut
 * (overflow-wrap: anywhere cut ordinary names in narrow columns).
 */
function Typed({ text }: { text: string }) {
    return text.split(/(\s+)/).map((part, i) => {
        if (part.length <= LONG_WORD) return <Fragment key={i}>{part}</Fragment>;
        const chars = segmenter ? Array.from(segmenter.segment(part), (s) => s.segment) : Array.from(part);
        const chunks: string[] = [];
        for (let j = 0; j < chars.length; j += LONG_WORD) chunks.push(chars.slice(j, j + LONG_WORD).join(''));
        return (
            <Fragment key={i}>
                {chunks.map((chunk, j) => (
                    <Fragment key={j}>
                        {j > 0 && <wbr />}
                        {chunk}
                    </Fragment>
                ))}
            </Fragment>
        );
    });
}

/** `colours`: the picker (colour) of each column, so a player keeps their colour when another picker is emptied (B128). */
function CompareTable({ players, colours }: { players: Column[]; colours: number[] }) {
    const t = useT();
    const label = useLabels();
    const { intl, number, percent } = useLocale();
    const metres = useMemo(() => new Intl.NumberFormat(intl, { minimumFractionDigits: 2, maximumFractionDigits: 2 }), [intl]);
    const dash = <span className="text-mute">—</span>;
    const colour = (i: number) => COLOURS[colours[i] ?? i] ?? COLOURS[0];

    const text = (rowKey: string, cell: (p: Column) => ReactNode) => ({ rowKey, cells: players.map(cell), best: null as number[] | null });
    /** Numbers: the highest is green when the players differ (as in the design). Missing numbers are left out. */
    const numeric = (rowKey: string, value: (p: Column) => number | null, format: (n: number) => string) => {
        const values = players.map(value);
        const known = values.filter((v): v is number => v !== null);
        const top = known.length > 1 && new Set(known).size > 1 ? Math.max(...known) : null;
        return {
            rowKey,
            cells: values.map((v) => (v === null ? dash : format(v))),
            best: values.map((v, i) => (top !== null && v === top ? i : -1)).filter((i) => i >= 0),
        };
    };

    const contract = (p: Column) => {
        const c = p.contract;
        // B131: "minor" also covers a passport without a date of birth (only the player's own column can show that).
        if (c.state === 'minor' && p.age === null) return <span className="text-mute">{t('compare.contract.no_birth_date')}</span>;
        if (c.state !== 'free_agent' && (c.state !== 'months' || c.months === null)) {
            return <span className="text-mute">{t(`compare.contract.${c.state}`)}</span>;
        }
        // Free agents: only a status the player's current club confirmed, with the club and the day.
        return (
            <>
                <span className="block">
                    {c.state === 'free_agent' ? t('compare.contract.free_agent') : t('compare.contract.months', { count: c.months ?? 0 })}
                </span>
                {c.club && c.confirmed_on && (
                    <span className="text-mute mt-0.5 block text-[13px]">
                        {t(c.by_team ? 'free_agents.card.confirmed_by_team' : 'free_agents.card.confirmed_by', {
                            club: `\u2068${c.club}\u2069`,
                            date: shortDate(c.confirmed_on, intl),
                        })}
                    </span>
                )}
            </>
        );
    };

    const levelTag = (level: Reliability) => (
        <span className={cn(levelChip, level === 'declared' ? 'bg-soft text-ink' : 'bg-sun text-[#2b2000]')}>
            {t(`verification_levels.${level}`)}
        </span>
    );

    const rows = [
        text('position', (p) => label.position(p.position) || dash),
        text('age', (p) => (p.age !== null ? t('talent.card.age', { count: p.age }) : dash)),
        text('country', (p) => label.country(p.country) || dash),
        text('height', (p) => (p.height_cm ? t('talent.card.height', { height: metres.format(p.height_cm / 100) }) : dash)),
        text('foot', (p) => label.foot(p.strong_foot) || dash),
        text('football', (p) => (p.sex ? t(`player_sexes.${p.sex}`) : dash)),
        text('contract', contract),
        text('season', (p) =>
            p.season ? (
                <>
                    <span dir="auto" className="block">
                        {seasonLabel(p.season.year, p.season.end_year)} · <Typed text={p.season.club} />
                    </span>
                    {/* B139: the entry's check level as a chip, so a club name typed like a level can't pass for one. */}
                    <span className="mt-1 block">{levelTag(p.season.level)}</span>
                </>
            ) : (
                <span className="text-mute">{t('compare.season.none')}</span>
            ),
        ),
        // Goals / assists left blank in My career: "—", and out of the "highest" comparison (B125).
        numeric('matches', (p) => p.season?.matches ?? null, number),
        numeric('goals', (p) => p.season?.goals ?? null, number),
        numeric('assists', (p) => p.season?.assists ?? null, number),
        numeric('completeness', (p) => p.completeness, percent),
        // B135: no career entries at all is not "Declared" (the note defines it as entered by the player).
        text('data', (p) => (p.reliability === 'none' ? <span className="text-mute">{t('compare.data.none')}</span> : levelTag(p.reliability))),
        text('video', (p) => (p.has_video ? t('compare.yes') : <span className="text-mute">{t('compare.no')}</span>)),
    ];

    return (
        // relative: the hidden "(highest)" texts (sr-only, absolute) scroll with the table instead of widening the page (B124).
        // A named, focusable box so keyboard users can scroll it sideways (accessibility pass).
        <div className="relative overflow-x-auto" tabIndex={0} role="region" aria-label={t('compare.table_label')}>
            <table className="w-full border-collapse text-start text-[15px]">
                <caption className="sr-only">{t('compare.table_label')}</caption>
                <thead>
                    <tr>
                        <td className="w-[7.5rem] sm:w-36" />
                        {players.map((p, i) => (
                            <th key={p.key} scope="col" className={cn('px-2 pb-3 text-start align-bottom font-bold', colour(i).text)}>
                                {/* alt="": the name follows in the same column header, which would else read it twice. */}
                                <PlayerAvatar url={p.photo} name={p.name} decorative className="mb-1.5 size-12 text-[19px]" />
                                <span className="block text-[17px] leading-tight break-words" dir="auto">
                                    <Typed text={p.name} />
                                </span>
                                {/* Same red tag as Network › For clubs and Women's football (B132). */}
                                {p.minor && <span className={cn(tagBase, 'bg-alert mt-1 text-xs text-white')}>{t('talent.card.minor')}</span>}
                            </th>
                        ))}
                    </tr>
                </thead>
                <tbody>
                    {rows.map((row) => (
                        <tr key={row.rowKey} className="border-line border-t">
                            <th scope="row" className="text-mute py-2.5 pe-2 text-start align-top text-[13px] font-normal">
                                {t(`compare.rows.${row.rowKey}`)}
                            </th>
                            {row.cells.map((cell, i) => {
                                const best = row.best?.includes(i) ?? false;
                                return (
                                    <td
                                        key={players[i].key}
                                        className={cn('px-2 py-2.5 align-top break-words', best && 'text-pitch-2 dark:text-sun font-bold')}
                                    >
                                        {cell}
                                        {best && <span className="sr-only"> ({t('compare.highest')})</span>}
                                    </td>
                                );
                            })}
                        </tr>
                    ))}
                </tbody>
            </table>
            {players.length > 1 && (
                <ul className="mt-3 flex flex-wrap justify-center gap-2" aria-hidden>
                    {players.map((p, i) => (
                        <li key={p.key} className={cn(tagBase, 'max-w-full', colour(i).chip)} dir="auto">
                            {/* One flex item, so the break points of a long name (Typed) wrap inside the chip. */}
                            <span className="min-w-0 break-words">
                                <Typed text={p.name} />
                            </span>
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

/**
 * Q15: the design's radar and Pace … Physical ratings are AI ratings from video: not built, said so (no made-up numbers).
 * `self`: the player's own view (B131: no "watch their videos in the talent search", players can't open it).
 */
function AttributesLater({ self }: { self: boolean }) {
    const t = useT();
    return (
        <section className={panel} aria-labelledby="compare-attributes">
            <h2 id="compare-attributes" className={sub}>
                {t('compare.attributes.title')}
            </h2>
            <ul className="mt-2 flex flex-wrap gap-1.5">
                {ATTRIBUTES.map((a) => (
                    <li key={a} className={cn(tagBase, 'bg-soft text-mute')}>
                        {t(`compare.attributes.${a}`)}
                    </li>
                ))}
            </ul>
            <p className="bg-soft mt-3 rounded-[10px] px-3 py-2.5 text-[15px]">{t('compare.attributes.later')}</p>
            <p className="text-mute mt-2 text-[13px]">{t(self ? 'compare.attributes.no_made_up_self' : 'compare.attributes.no_made_up')}</p>
        </section>
    );
}

/** `highest`: say that the highest number is green (not in the player's own single column, B131). */
function Notes({ highest }: { highest: boolean }) {
    const t = useT();
    return (
        <div className="text-mute mt-5 space-y-1.5 text-[13px]">
            <p>{t('compare.notes.real_data')}</p>
            {highest && <p>{t('compare.notes.highest')}</p>}
            <p>{t('compare.notes.contract')}</p>
            <p>{t('compare.notes.value')}</p>
        </div>
    );
}
