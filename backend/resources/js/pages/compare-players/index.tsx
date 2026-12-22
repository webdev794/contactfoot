import { panel } from '@/components/network/directory';
import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { openAuthDialog } from '@/components/site/account-menu';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { pagePath } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Head, Link, router } from '@inertiajs/react';
import { ReactNode, useMemo, useState } from 'react';

type Mode = 'guest' | 'recruiter' | 'self' | 'club_unverified' | 'other';
type Reliability = 'declared' | 'trial_day' | 'club_confirmed';
type ContractState = 'months' | 'not_given' | 'not_shared' | 'minor';

/**
 * One column: what a verified club may see (ComparePlayersController::columns). Never email, phone, the date of birth,
 * user ids or the estimated value; `key` is the passport id used to pick players.
 */
interface Column {
    key: number;
    name: string;
    position: string | null;
    age: number | null;
    minor: boolean;
    /** Country of origin. */
    country: string | null;
    height_cm: number | null;
    strong_foot: string | null;
    sex: string | null;
    /** Months left, only when the player chose to show them to clubs (never for under-18s). 0 = free agent. */
    contract: { state: ContractState; months: number | null };
    /** Latest season / academy year with matches in My career. */
    season: { matches: number; goals: number; assists: number; year: number; end_year: number | null; club: string; level: Reliability } | null;
    completeness: number;
    /** Best check level of all the player's career entries (as My estimated value). */
    reliability: Reliability;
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
    selected?: number[];
    players?: Column[];
    maxSelected?: number;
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

const tagBase = 'inline-flex items-center rounded-full px-2.5 py-0.5 text-[13px] font-semibold';
const sub = 'font-display text-[22px] leading-tight';
const link = 'text-pitch-2 dark:text-sun font-semibold underline underline-offset-2';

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
                <Recruiter pool={props.pool} players={props.players} selected={props.selected} max={props.maxSelected ?? 3} />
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

function Recruiter({ pool, players, selected, max }: { pool: PoolEntry[]; players: Column[]; selected: number[]; max: number }) {
    const t = useT();
    const label = useLabels();
    const [busy, setBusy] = useState(false);
    const slots = Array.from({ length: max }, (_, i) => selected[i] ?? null);
    const shortlist = pool.filter((p) => p.shortlisted);
    const others = pool.filter((p) => !p.shortlisted);

    const choose = (slot: number, value: string) => {
        const next = slots.map((k, i) => (i === slot ? (value === '' ? null : Number(value)) : k)).filter((k): k is number => k !== null);
        setBusy(true);
        router.get(
            route('compare_players'),
            { players: next.join(',') },
            { preserveScroll: true, preserveState: true, replace: true, onFinish: () => setBusy(false) },
        );
    };

    if (pool.length === 0) {
        return (
            <section className={cn(panel, 'mx-auto max-w-2xl px-6 py-10 text-center')}>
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
            {p.name}
            {p.position ? ` · ${label.position(p.position)}` : ''}
        </option>
    );

    return (
        <>
            <div className="mb-4 flex flex-wrap gap-3" aria-busy={busy}>
                {slots.map((key, slot) => (
                    <label key={slot} className="flex min-w-0 flex-1 basis-56 flex-col gap-1 text-sm font-semibold sm:max-w-[19rem] sm:flex-none">
                        <span className="sr-only">{t('compare.slot', { n: slot + 1 })}</span>
                        <select
                            value={key ?? ''}
                            onChange={(ev) => choose(slot, ev.target.value)}
                            disabled={busy}
                            className={cn(
                                'border-line bg-surface text-ink min-h-11 w-full rounded-[10px] border border-s-[6px] px-3 py-2 text-[15px] font-normal',
                                COLOURS[slot].border,
                            )}
                        >
                            {slot > 0 && <option value="">{t('compare.none')}</option>}
                            {shortlist.length > 0 && (
                                <optgroup label={t('compare.group.shortlist')}>{shortlist.map((p) => option(p, slot))}</optgroup>
                            )}
                            {others.length > 0 && <optgroup label={t('compare.group.search')}>{others.map((p) => option(p, slot))}</optgroup>}
                        </select>
                    </label>
                ))}
            </div>

            <div className="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,22rem)]">
                <section className={cn(panel, 'p-3 sm:p-5')} aria-label={t('compare.table_label')}>
                    {players.length > 0 ? <CompareTable players={players} /> : <p className="text-mute p-2 text-sm">{t('compare.none_selected')}</p>}
                </section>
                <aside className="grid gap-5">
                    <AttributesLater />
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
            <Notes />
        </>
    );
}

// ---- A player: their own column, as clubs see it ---------------------------------------------------------------

function SelfView({ me, status }: { me: Column | null; status: NonNullable<Props['myStatus']> }) {
    const t = useT();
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
                                {t(`compare.self.contract.${status.contract}`)}
                                {status.contract !== 'minor' && (
                                    <>
                                        {' '}
                                        <Link href={pagePath('value')} className={link}>
                                            {t('nav.value')}
                                        </Link>
                                    </>
                                )}
                            </li>
                        </>
                    )}
                </ul>
            </section>
            {me && (
                <div className="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,22rem)]">
                    <section className={cn(panel, 'p-3 sm:p-5')} aria-label={t('compare.table_label')}>
                        <CompareTable players={[me]} />
                    </section>
                    <aside className="grid gap-5">
                        <AttributesLater />
                    </aside>
                </div>
            )}
            <Notes />
        </>
    );
}

// ---- The table ---------------------------------------------------------------------------------------------------

/** "2025/26" for one season, "2019–2022" across years, as on My career. */
function seasonLabel(year: number, end: number | null): string {
    if (!end) return String(year);
    return end === year + 1 ? `${year}/${String(end).slice(-2)}` : `${year}–${end}`;
}

function CompareTable({ players }: { players: Column[] }) {
    const t = useT();
    const label = useLabels();
    const { intl, number, percent } = useLocale();
    const metres = useMemo(() => new Intl.NumberFormat(intl, { minimumFractionDigits: 2, maximumFractionDigits: 2 }), [intl]);
    const dash = <span className="text-mute">—</span>;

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
        if (c.state !== 'months' || c.months === null) return <span className="text-mute">{t(`compare.contract.${c.state}`)}</span>;
        return c.months === 0 ? t('compare.contract.free_agent') : t('compare.contract.months', { count: c.months });
    };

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
                    <span dir="auto">
                        {seasonLabel(p.season.year, p.season.end_year)} · {p.season.club}
                    </span>
                    <small className="text-mute block text-[13px] font-normal">{t(`verification_levels.${p.season.level}`)}</small>
                </>
            ) : (
                <span className="text-mute">{t('compare.season.none')}</span>
            ),
        ),
        numeric('matches', (p) => p.season?.matches ?? null, number),
        numeric('goals', (p) => p.season?.goals ?? null, number),
        numeric('assists', (p) => p.season?.assists ?? null, number),
        numeric('completeness', (p) => p.completeness, percent),
        text('data', (p) => (
            <span
                className={cn(
                    'inline-block rounded-[10px] px-2.5 py-0.5 text-[13px] leading-snug font-semibold',
                    p.reliability === 'declared' ? 'bg-soft text-ink' : 'bg-sun text-[#2b2000]',
                )}
            >
                {t(`verification_levels.${p.reliability}`)}
            </span>
        )),
        text('video', (p) => (p.has_video ? t('compare.yes') : <span className="text-mute">{t('compare.no')}</span>)),
    ];

    return (
        <div className="overflow-x-auto">
            <table className="w-full border-collapse text-start text-[15px]">
                <caption className="sr-only">{t('compare.table_label')}</caption>
                <thead>
                    <tr>
                        <td className="w-[7.5rem] sm:w-36" />
                        {players.map((p, i) => (
                            <th key={p.key} scope="col" className={cn('px-2 pb-3 text-start align-bottom font-bold', COLOURS[i].text)}>
                                <span className="block text-[17px] leading-tight break-words" dir="auto">
                                    {p.name}
                                </span>
                                {p.minor && <span className={cn(tagBase, 'bg-soft text-ink mt-1 text-xs')}>{t('talent.card.minor')}</span>}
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
                        <li key={p.key} className={cn(tagBase, COLOURS[i].chip)} dir="auto">
                            {p.name}
                        </li>
                    ))}
                </ul>
            )}
        </div>
    );
}

/** Q15: the design's radar and Pace … Physical ratings are AI ratings from video: not built, said so (no made-up numbers). */
function AttributesLater() {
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
            <p className="text-mute mt-2 text-[13px]">{t('compare.attributes.no_made_up')}</p>
        </section>
    );
}

function Notes() {
    const t = useT();
    return (
        <div className="text-mute mt-5 space-y-1.5 text-[13px]">
            <p>{t('compare.notes.real_data')}</p>
            <p>{t('compare.notes.contract')}</p>
            <p>{t('compare.notes.value')}</p>
        </div>
    );
}
