import { panel } from '@/components/network/directory';
import { btnPitch } from '@/components/opportunities/offer-card';
import { inputClass } from '@/components/passport/fields';
import { openAuthDialog } from '@/components/site/account-menu';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { useLocale, useT } from '@/lib/i18n';
import { pagePath } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Head, Link, router } from '@inertiajs/react';
import { useEffect, useMemo, useState } from 'react';

type Mode = 'guest' | 'player' | 'guardian' | 'other';
type Reliability = 'declared' | 'trial_day' | 'club_confirmed';
type FactorKey = 'league' | 'age' | 'playing_time' | 'goals_assists' | 'contract' | 'reliability' | 'virtual_trial';

/** One line of "How this figure is calculated" (App\Services\EstimatedValue). */
interface Factor {
    key: FactorKey;
    /** data = from real data; neutral = no data (×1, said so); missing = league level not chosen; goalkeeper = not counted. */
    state: 'data' | 'neutral' | 'missing' | 'goalkeeper';
    /** Multiplier (null for the league level line, which is the base value). */
    value: number | null;
    params: Record<string, string | number | null>;
}

interface Estimate {
    /** A figure in euros / CFA francs is shown (adult with a date of birth and a league level). */
    money: boolean;
    /** Why no money figure: under 18, or no date of birth. */
    money_hidden: 'minor' | 'no_birth_date' | null;
    level: string | null;
    base_eur: number | null;
    factors: Factor[];
    mid_eur: number | null;
    low_eur: number | null;
    high_eur: number | null;
    mid_xof: number | null;
    range_pct: number;
    reliability: Reliability;
    projection: { years: number; eur: number }[] | null;
    tips: { key: string; params: Record<string, string | number> }[];
}

interface Settings {
    league_level: string | null;
    playing_time_pct: number | null;
    /** Months left today (counted down); null when not given, or when the months given have run out (`contract_ran_out`). */
    contract_months: number | null;
    /** B136: the months given have all been counted down; the box is empty and asks for the months left now. */
    contract_ran_out: boolean;
    /** Data › Compare players: show the months left to verified clubs (the player's choice, off by default). */
    contract_visible_to_clubs: boolean;
    /** False for an under-18 or without a date of birth: the contract is never shown to clubs, no box. */
    contract_shareable: boolean;
}

interface Props {
    stats: { open_offers: number; countries_covered: number; new_today: number };
    mode: Mode;
    role: string | null;
    name: string | null;
    estimate: Estimate | null;
    settings: Settings | null;
    children: { id: number; name: string; current: boolean }[];
    options: { levels: string[]; maxMonths: number; step: number };
}

const tagBase = 'inline-flex items-center rounded-full px-2.5 py-0.5 text-[13px] font-semibold';
const sub = 'font-display text-[22px]';
const barTrack = 'bg-soft mt-1.5 block h-1.5 w-full overflow-hidden rounded-full';

/** Money and multiplier formats in the page language. */
function useFormats() {
    const { intl } = useLocale();
    return useMemo(() => {
        const money = (currency: string, compact: boolean) => {
            try {
                // Compact: the browser's compact rounding ("€1.2m", "€48k", "€4.8万"); maximumFractionDigits 0 there
                // turned a €1.4m – €1.9m range into "€1m – €2m" or "€2m – €2m" (B122).
                return new Intl.NumberFormat(intl, {
                    style: 'currency',
                    currency,
                    ...(compact ? { notation: 'compact' as const } : { maximumFractionDigits: 0 }),
                });
            } catch {
                return new Intl.NumberFormat(intl, { maximumFractionDigits: 0 });
            }
        };
        const eurCompact = money('EUR', true);
        const xof = money('XOF', false);
        const factor = new Intl.NumberFormat(intl, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
        const pct = new Intl.NumberFormat(intl, { style: 'percent', maximumFractionDigits: 0 });
        const plain = new Intl.NumberFormat(intl, { maximumFractionDigits: 2 });
        return {
            eur: (n: number) => eurCompact.format(n),
            xof: (n: number) => xof.format(n),
            times: (n: number) => `×${factor.format(n)}`,
            pct: (n: number) => pct.format(n / 100),
            num: (n: number) => plain.format(n),
        };
    }, [intl]);
}

export default function Value(props: Props) {
    const { stats, mode } = props;
    const t = useT();
    const { number } = useLocale();

    return (
        <SiteLayout
            hero={
                <SiteHero
                    title={t('pages.value.title')}
                    subtitle={t('pages.value.subtitle')}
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
            <Head title={t('nav.value')} />
            {props.estimate && props.name ? (
                <EstimatePage {...props} estimate={props.estimate} name={props.name} />
            ) : (
                <NoEstimate mode={mode} role={props.role} />
            )}
        </SiteLayout>
    );
}

/** Guests: sign in. Other roles (no child linked): the estimate is for players. */
function NoEstimate({ mode, role }: { mode: Mode; role: string | null }) {
    const t = useT();
    return (
        <section className={cn(panel, 'mx-auto max-w-2xl px-6 py-10 text-center')}>
            <h2 className="text-[clamp(26px,3vw,34px)]">{t('nav.value')}</h2>
            {mode === 'guest' ? (
                <>
                    <p className="text-mute mx-auto mt-2 max-w-[52ch]">{t('value.guest')}</p>
                    <button type="button" onClick={() => openAuthDialog('signin')} className={cn(btnPitch, 'mt-4')}>
                        {t('opportunities.card.sign_in')}
                    </button>
                </>
            ) : (
                <>
                    <p className="text-mute mx-auto mt-2 max-w-[52ch]">{t('value.other_role', { role: role ? t(`roles.${role}`) : '' })}</p>
                    <Link href={pagePath('home')} className={cn(btnPitch, 'mt-4')}>
                        {t('coming_soon.back')}
                    </Link>
                </>
            )}
        </section>
    );
}

function EstimatePage({ mode, role, name, estimate, settings, children, options }: Props & { estimate: Estimate; name: string }) {
    const t = useT();
    const f = useFormats();
    const e = estimate;
    const guardian = mode === 'guardian';

    return (
        <>
            {children.length > 0 && <ChildrenSwitch mode={mode} ownTab={role === 'player'} items={children} />}

            <div className="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,25rem)]">
                <section className={cn(panel, 'p-5 sm:p-6')} aria-labelledby="value-figure">
                    <p className="text-mute text-sm" id="value-figure">
                        {t('value.estimated')} · <span className="text-ink font-semibold">{name}</span>
                    </p>
                    {e.money && e.mid_eur !== null ? (
                        <>
                            <p className="font-display text-pitch dark:text-sun mt-1 text-[clamp(44px,6vw,64px)] leading-none">{f.eur(e.mid_eur)}</p>
                            <p className="text-mute mt-2 text-sm">
                                {t('value.range_line', {
                                    low: f.eur(e.low_eur ?? 0),
                                    high: f.eur(e.high_eur ?? 0),
                                    xof: f.xof(e.mid_xof ?? 0),
                                })}
                            </p>
                        </>
                    ) : (
                        <p className="bg-soft mt-2 rounded-[10px] px-3 py-2.5 text-[15px]">
                            {t(e.money_hidden ? `value.money_hidden.${e.money_hidden}` : 'value.money_hidden.no_league')}
                        </p>
                    )}
                    <div className="mt-2 flex flex-wrap gap-2">
                        <span className={cn(tagBase, e.reliability === 'declared' ? 'bg-soft text-ink' : 'bg-sun text-[#2b2000]')}>
                            {t(`verification_levels.${e.reliability}`)}
                        </span>
                        <span className={cn(tagBase, 'bg-mint text-pitch')}>{t('value.not_ai')}</span>
                    </div>

                    <h3 className="mt-5 text-[19px]">{t('value.how')}</h3>
                    <ul className="mt-1">
                        {e.factors.map((factor) => (
                            <FactorLine key={factor.key} factor={factor} estimate={e} />
                        ))}
                    </ul>
                    {e.money && <p className="text-mute mt-3 text-[13px]">{t('value.range_note', { pct: f.pct(e.range_pct) })}</p>}

                    <div className="border-line mt-4 space-y-2 border-t pt-3 text-[13px]">
                        <p className="text-mute">{t('value.note')}</p>
                        <p className="text-alert font-semibold">
                            {t('value.no_pay')}{' '}
                            <Link href={pagePath('protect')} className="underline underline-offset-2">
                                {t('nav.protect')}
                            </Link>
                        </p>
                        <p className="text-mute">{guardian ? t('value.private_guardian', { name }) : t('value.private')}</p>
                    </div>
                </section>

                <aside className="grid gap-5">
                    {mode === 'player' && settings ? (
                        <SettingsPanel settings={settings} options={options} />
                    ) : (
                        <section className={panel}>
                            <h2 className={sub}>{t('value.settings.title')}</h2>
                            <p className="text-mute mt-1 text-sm">{t('value.guardian.readonly', { name })}</p>
                        </section>
                    )}
                    {e.projection && <Projection rows={e.projection} />}
                    {e.tips.length > 0 && (
                        <section className={panel} aria-labelledby="value-tips">
                            <h2 id="value-tips" className={sub}>
                                {t('value.tips.title')}
                            </h2>
                            <ul className="mt-2 list-disc space-y-1.5 ps-5 text-[15px]">
                                {e.tips.map((tip) => (
                                    <li key={tip.key}>
                                        {t(
                                            `value.tips.${tip.key}`,
                                            tip.key === 'passport' ? { pct: f.pct(Number(tip.params.pct ?? 0)) } : tip.params,
                                        )}
                                        {!guardian && <TipLink tip={tip.key} />}
                                    </li>
                                ))}
                            </ul>
                        </section>
                    )}
                </aside>
            </div>
        </>
    );
}

/** Where to fix a weak factor (only for players on their own page; a guardian sees the text only). */
function TipLink({ tip }: { tip: string }) {
    const t = useT();
    const target: Record<string, 'passport' | 'career'> = {
        birth_date: 'passport',
        passport: 'passport',
        career_stats: 'career',
        check: 'career',
        check_no_entries: 'career',
    };
    const page = target[tip];
    if (!page) return null;
    return (
        <>
            {' '}
            <Link href={pagePath(page)} className="text-pitch-2 dark:text-sun font-semibold underline underline-offset-2">
                {t(`nav.${page}`)}
            </Link>
        </>
    );
}

function FactorLine({ factor, estimate }: { factor: Factor; estimate: Estimate }) {
    const t = useT();
    const f = useFormats();
    const p = factor.params;

    let right = '';
    let width = 0;
    let tone: 'up' | 'down' | 'neutral' = 'neutral';
    if (factor.key === 'league') {
        right = estimate.base_eur !== null ? f.eur(estimate.base_eur) : estimate.level ? t(`value_league_levels.${estimate.level}`) : '—';
        width = factor.state === 'data' ? 100 : 0;
        tone = factor.state === 'data' ? 'up' : 'neutral';
    } else if (factor.value !== null) {
        right = f.times(factor.value);
        width = Math.min(100, (factor.value / 1.4) * 100);
        tone = factor.state !== 'data' || factor.value === 1 ? 'neutral' : factor.value > 1 ? 'up' : 'down';
    }

    const detail = (() => {
        const key = `value.detail.${factor.key}.${factor.state}`;
        switch (factor.key) {
            case 'league':
                return factor.state === 'data' ? t(`value_league_levels.${p.level}`) : t(key);
            case 'age':
                return t(key, { age: f.num(Number(p.age ?? 0)) });
            case 'playing_time':
                return t(key, { pct: f.pct(Number(p.pct ?? 0)) });
            case 'goals_assists':
                return t(key, {
                    per_match: f.num(Number(p.per_match ?? 0)),
                    goals: f.num(Number(p.goals ?? 0)),
                    assists: f.num(Number(p.assists ?? 0)),
                    matches: f.num(Number(p.matches ?? 0)),
                    // As on My career: "2025/26" for one season, "2019–2022" across years.
                    season: !p.end_year
                        ? String(p.year ?? '')
                        : Number(p.end_year) === Number(p.year) + 1
                          ? `${p.year}/${String(p.end_year).slice(-2)}`
                          : `${p.year}–${p.end_year}`,
                    club: String(p.club ?? ''),
                });
            case 'contract':
                return t(key, { months: f.num(Number(p.months ?? 0)) });
            case 'reliability':
                return t(key, {
                    level: t(`verification_levels.${p.level}`),
                    checked: f.num(Number(p.checked ?? 0)),
                    entries: f.num(Number(p.entries ?? 0)),
                    pct: f.pct(Number(p.completeness ?? 0)),
                });
            default:
                return t(key);
        }
    })();

    return (
        <li className="border-line border-t py-2.5">
            <div className="flex items-baseline justify-between gap-3">
                <span className="text-[15px]">{t(`value.factors.${factor.key}`)}</span>
                <b
                    className={cn(
                        'shrink-0 tabular-nums',
                        tone === 'up' && 'text-pitch-2 dark:text-sun',
                        tone === 'down' && 'text-alert',
                        tone === 'neutral' && 'text-mute',
                    )}
                >
                    {right}
                </b>
            </div>
            <span className={barTrack} aria-hidden>
                <i
                    className={cn(
                        'block h-full rounded-full',
                        tone === 'up' && 'bg-pitch-2',
                        tone === 'down' && 'bg-sun',
                        tone === 'neutral' && 'bg-line',
                    )}
                    style={{ width: `${width}%` }}
                />
            </span>
            <small className="text-mute mt-1 block text-[13px]">{detail}</small>
        </li>
    );
}

/** The player's own settings: each change is saved at once (league, slider on release, months on leaving the box). */
function SettingsPanel({ settings, options }: { settings: Settings; options: Props['options'] }) {
    const t = useT();
    const f = useFormats();
    const [playing, setPlaying] = useState<number | null>(settings.playing_time_pct);
    const [months, setMonths] = useState<string>(settings.contract_months === null ? '' : String(settings.contract_months));
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    // B129: the "show my contract" box ticks at once; while it saves, more clicks are ignored (not "disabled", which
    // would drop the keyboard focus), and it goes back to the saved choice if the save fails.
    const [share, setShare] = useState(settings.contract_visible_to_clubs);
    const [sharing, setSharing] = useState(false);

    useEffect(() => setPlaying(settings.playing_time_pct), [settings.playing_time_pct]);
    useEffect(() => setMonths(settings.contract_months === null ? '' : String(settings.contract_months)), [settings.contract_months]);
    useEffect(() => setShare(settings.contract_visible_to_clubs), [settings.contract_visible_to_clubs]);

    const save = (data: Partial<Omit<Settings, 'contract_shareable' | 'contract_ran_out'>>) => {
        setBusy(true);
        setError(null);
        router.put(route('value.settings'), data, {
            preserveScroll: true,
            onError: (errs) => setError(Object.values(errs)[0] ?? 'value.errors.number'),
            onFinish: () => setBusy(false),
        });
    };

    const saveShare = (value: boolean) => {
        if (sharing) return;
        const saved = settings.contract_visible_to_clubs;
        let ok = false;
        setShare(value);
        setSharing(true);
        setError(null);
        router.put(
            route('value.settings'),
            { contract_visible_to_clubs: value },
            {
                preserveScroll: true,
                onSuccess: () => {
                    ok = true;
                },
                onError: (errs) => setError(Object.values(errs)[0] ?? 'value.errors.invalid_choice'),
                onFinish: () => {
                    setSharing(false);
                    if (!ok) setShare(saved);
                },
            },
        );
    };

    const commitPlaying = (value: number) => {
        if (value !== settings.playing_time_pct) save({ playing_time_pct: value });
    };

    const saveMonths = () => {
        const value = months.trim() === '' ? null : Number(months);
        if (value === settings.contract_months) return;
        if (value !== null && (!Number.isInteger(value) || value < 0 || value > options.maxMonths)) {
            setError('value.errors.number');
            return;
        }
        save({ contract_months: value });
    };

    return (
        <section className={panel} aria-labelledby="value-settings" aria-busy={busy || sharing}>
            <h2 id="value-settings" className={sub}>
                {t('value.settings.title')}
            </h2>
            <label className="mt-3 flex flex-col gap-1 text-sm font-semibold">
                {t('value.settings.league')}
                <select className={inputClass} value={settings.league_level ?? ''} onChange={(ev) => save({ league_level: ev.target.value || null })}>
                    <option value="">{t('value.settings.choose')}</option>
                    {options.levels.map((code) => (
                        <option key={code} value={code}>
                            {t(`value_league_levels.${code}`)}
                        </option>
                    ))}
                </select>
            </label>

            <div className="mt-4 text-sm font-semibold">
                <label htmlFor="value-playing">{t('value.settings.playing_time')}</label>
                <div className="mt-1 flex items-center justify-between gap-3">
                    <b aria-hidden>{playing === null ? t('value.settings.not_set') : f.pct(playing)}</b>
                    {playing !== null && (
                        <button
                            type="button"
                            className="text-pitch-2 dark:text-sun text-sm underline underline-offset-2"
                            onClick={() => save({ playing_time_pct: null })}
                        >
                            {t('value.settings.clear')}
                        </button>
                    )}
                </div>
                <input
                    id="value-playing"
                    type="range"
                    min={0}
                    max={100}
                    step={options.step}
                    value={playing ?? 50}
                    onChange={(ev) => setPlaying(Number(ev.target.value))}
                    onPointerUp={(ev) => commitPlaying(Number(ev.currentTarget.value))}
                    // Only after a key moved the slider (B123): tabbing onto an empty slider must not save its 50 %.
                    onKeyUp={(ev) => playing !== null && commitPlaying(Number(ev.currentTarget.value))}
                    className={cn('accent-pitch-2 mt-2 w-full', playing === null && 'opacity-50')}
                    aria-valuetext={playing === null ? t('value.settings.not_set') : f.pct(playing)}
                />
            </div>

            <label className="mt-4 flex flex-col gap-1 text-sm font-semibold">
                {t('value.settings.contract')}
                <input
                    type="number"
                    inputMode="numeric"
                    min={0}
                    max={options.maxMonths}
                    className={inputClass}
                    value={months}
                    placeholder={t('value.settings.not_set')}
                    onChange={(ev) => setMonths(ev.target.value)}
                    onBlur={saveMonths}
                    onKeyDown={(ev) => ev.key === 'Enter' && saveMonths()}
                />
                {/* B136: the months given have run out (clubs see "Out of date"): ask for the months left now. */}
                {settings.contract_ran_out && <small className="text-alert font-semibold">{t('value.settings.months_ran_out')}</small>}
                <small className="text-mute font-normal">{t('value.settings.months_hint')}</small>
            </label>
            {settings.contract_shareable ? (
                <>
                    <label className="mt-3 flex items-start gap-2.5 text-sm">
                        <input
                            type="checkbox"
                            className={cn('accent-pitch-2 mt-0.5 size-5 shrink-0', sharing && 'cursor-wait opacity-60')}
                            checked={share}
                            onChange={(ev) => saveShare(ev.target.checked)}
                        />
                        <span>
                            <span className="font-semibold">{t('value.settings.share_contract')}</span>
                            <small className="text-mute block">{t('value.settings.share_contract_hint')}</small>
                        </span>
                    </label>
                    {/* Free agents: the club confirms the status before clubs see it; that page says where it stands. */}
                    {share && (
                        <p className="text-mute mt-1.5 ps-[1.875rem] text-[13px]">
                            {t('free_agents.value_link')}{' '}
                            <Link href={pagePath('free_agents')} className="text-pitch-2 dark:text-sun font-semibold underline underline-offset-2">
                                {t('nav.free_agents')}
                            </Link>
                        </p>
                    )}
                </>
            ) : (
                <p className="text-mute mt-3 text-[13px]">{t('value.settings.share_contract_minor')}</p>
            )}
            {error && (
                <p className="text-alert mt-2 text-sm" role="alert">
                    {t(error)}
                </p>
            )}
            <p className="text-mute mt-3 text-[13px]">{t('value.settings.from_passport')}</p>
        </section>
    );
}

function Projection({ rows }: { rows: { years: number; eur: number }[] }) {
    const t = useT();
    const f = useFormats();
    const max = Math.max(...rows.map((r) => r.eur), 1);
    return (
        <section className={panel} aria-labelledby="value-projection">
            <h2 id="value-projection" className={sub}>
                {t('value.projection.title')}
            </h2>
            <ul className="mt-1">
                {rows.map((r) => (
                    <li key={r.years} className="border-line border-t py-2 first:border-t-0">
                        <div className="flex items-baseline justify-between gap-3">
                            <span>{r.years === 0 ? t('value.projection.today') : t('value.projection.years', { years: f.num(r.years) })}</span>
                            <b className="tabular-nums">{f.eur(r.eur)}</b>
                        </div>
                        <span className={barTrack} aria-hidden>
                            <i className="bg-pitch-2 block h-full rounded-full" style={{ width: `${(r.eur / max) * 100}%` }} />
                        </span>
                    </li>
                ))}
            </ul>
            <p className="text-mute mt-2 text-[13px]">{t('value.projection.note')}</p>
        </section>
    );
}

/** A parent or guardian switches between their children's estimates (and their own, when they are a player). */
function ChildrenSwitch({ mode, ownTab, items }: { mode: Mode; ownTab: boolean; items: Props['children'] }) {
    const t = useT();
    const chip = 'inline-flex min-h-10 items-center rounded-full border px-3.5 text-sm font-semibold';
    const on = 'border-pitch-2 bg-pitch-2 text-white';
    const off = 'border-line hover:border-pitch-2';
    return (
        <nav className="mb-4 flex flex-wrap items-center gap-2" aria-label={t('value.children.title')}>
            <span className="text-mute text-sm font-semibold">{t('value.children.title')}</span>
            {ownTab && (
                <Link href={route('value')} className={cn(chip, mode === 'player' ? on : off)} aria-current={mode === 'player' ? 'page' : undefined}>
                    {t('value.children.mine')}
                </Link>
            )}
            {items.map((c) => (
                <Link
                    key={c.id}
                    href={route('value', { child: c.id })}
                    className={cn(chip, c.current ? on : off)}
                    aria-current={c.current ? 'page' : undefined}
                >
                    {c.name}
                </Link>
            ))}
        </nav>
    );
}
