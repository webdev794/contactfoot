import { fieldLabel, linkBtn, panel } from '@/components/network/directory';
import { chip } from '@/components/news/article-meta';
import { btnGhost } from '@/components/opportunities/offer-card';
import { CountryOptions, inputClass } from '@/components/passport/fields';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { useLocale, useT } from '@/lib/i18n';
import { pagePath } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Head, Link } from '@inertiajs/react';
import {
    compareOffers,
    eurToXof,
    EXAMPLE_OFFERS,
    isFilled,
    MAX_MONTHS,
    MAX_OFFERS,
    MAX_SALARY_EUR,
    newOffer,
    parseWholeNumber,
    SCORE_RULES,
    type ComparedOffer,
    type OfferResult,
} from '@shared/compareOffers';
import { checkMessage } from '@shared/offerChecker';
import { useMemo, useRef, useState } from 'react';

interface Props {
    stats: { open_offers: number; countries_covered: number; new_today: number };
    viewer: {
        signedIn: boolean;
        /** Under 18 by the date of birth in the account's passport: "I am under 18" is ticked and locked. */
        minor: boolean;
        /** A player or coach without a date of birth: the box is theirs to tick. */
        noBirthDate: boolean;
        /** Own country (passport residence, else origin): under 18, offers elsewhere get the FIFA warning. */
        homeCountry: string | null;
    };
    options: { levels: string[]; countries: { code: string; continent: string }[]; continents: string[] };
}

/** One column as the player types it: the numbers stay text while typing (read by parseWholeNumber). */
interface Column {
    key: number;
    /** One of the design's starting offers, not changed yet: tagged "Example". */
    example: boolean;
    club: string;
    country: string;
    salary: string;
    months: string;
    level: string;
    housing: boolean;
    flights: boolean;
    writtenContract: boolean;
    askedForMoney: boolean;
}

type Flag = 'housing' | 'flights' | 'writtenContract' | 'askedForMoney';

const FLAGS: [Flag, string][] = [
    ['housing', 'compare_offers.housing'],
    ['flights', 'compare_offers.flights'],
    ['writtenContract', 'compare_offers.written_contract'],
    ['askedForMoney', 'compare_offers.asked_for_money'],
];

/** Longest club name typed (the scam checker reads it as the player types). */
const MAX_CLUB = 80;

const toColumn = (offer: ComparedOffer, key: number, example: boolean): Column => ({
    ...offer,
    key,
    example,
    salary: offer.salary > 0 ? String(offer.salary) : '',
    months: offer.months > 0 ? String(offer.months) : '',
});

const toOffer = (c: Column): ComparedOffer => ({
    club: c.club,
    country: c.country,
    salary: parseWholeNumber(c.salary, MAX_SALARY_EUR),
    months: parseWholeNumber(c.months, MAX_MONTHS),
    level: c.level,
    housing: c.housing,
    flights: c.flights,
    writtenContract: c.writtenContract,
    askedForMoney: c.askedForMoney,
});

/** A club name typed in Latin letters stays whole inside an Arabic sentence (Unicode first-strong isolate). */
const isolate = (text: string) => `\u2068${text}\u2069`;

const tagBase = 'inline-flex items-center rounded-full px-2.5 py-0.5 text-[13px] font-semibold';
const box = 'rounded-[10px] px-3 py-2.5 text-sm';
const redBox = 'bg-alert/15 text-ink font-semibold';
const amberBox = 'bg-sun/25 text-ink';
const okBox = 'bg-mint text-pitch';

/** Euros and CFA francs in the page language, without decimals. */
function useMoney() {
    const { intl } = useLocale();
    return useMemo(() => {
        const make = (currency: string) => {
            try {
                return new Intl.NumberFormat(intl, { style: 'currency', currency, minimumFractionDigits: 0, maximumFractionDigits: 0 });
            } catch {
                return new Intl.NumberFormat(intl, { maximumFractionDigits: 0 });
            }
        };
        const eur = make('EUR');
        const xof = make('XOF');
        return { eur: (n: number) => eur.format(n), xof: (n: number) => xof.format(n) };
    }, [intl]);
}

export default function CompareOffers({ stats, viewer, options }: Props) {
    const t = useT();
    const { number } = useLocale();
    const money = useMoney();
    const nextKey = useRef(EXAMPLE_OFFERS.length);
    const addRef = useRef<HTMLButtonElement>(null);
    const [columns, setColumns] = useState<Column[]>(() => EXAMPLE_OFFERS.map((offer, i) => toColumn(offer, i, true)));
    const [ticked, setTicked] = useState(viewer.minor);
    const [focusKey, setFocusKey] = useState<number | null>(null);
    // An account under 18 by date of birth can't untick the box (FIFA rules on minors always apply to it).
    const minor = viewer.minor || ticked;

    const offers = useMemo(() => columns.map(toOffer), [columns]);
    const { results, strongest } = useMemo(
        () => compareOffers(offers, { minor, homeCountry: viewer.homeCountry }),
        [offers, minor, viewer.homeCountry],
    );

    const labelOf = (index: number) => `${t('compare_offers.offer')} ${String.fromCharCode(65 + index)}`;

    // Any change makes the column the player's own: the "Example" tag goes.
    const update = (key: number, patch: Partial<Column>) =>
        setColumns((cs) => cs.map((c) => (c.key === key ? { ...c, ...patch, example: false } : c)));

    const add = () => {
        if (columns.length >= MAX_OFFERS) return;
        const key = nextKey.current++;
        setColumns((cs) => [...cs, toColumn(newOffer(), key, false)]);
        setFocusKey(key);
    };

    const remove = (key: number) => {
        setColumns((cs) => (cs.length > 1 ? cs.filter((c) => c.key !== key) : cs));
        // The button that had the focus is gone: "Add an offer" is always there after a removal.
        requestAnimationFrame(() => addRef.current?.focus());
    };

    return (
        <SiteLayout
            hero={
                <SiteHero
                    title={t('pages.compare_offers.title')}
                    subtitle={t('pages.compare_offers.subtitle')}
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
            <Head title={t('nav.compare_offers')} />

            <div className="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
                <div className="min-w-0">
                    <label className="flex min-h-11 items-center gap-2.5 text-[15px] font-semibold">
                        <input
                            type="checkbox"
                            className="accent-pitch size-5 shrink-0"
                            checked={minor}
                            disabled={viewer.minor}
                            onChange={(e) => setTicked(e.target.checked)}
                            aria-describedby={viewer.minor || viewer.noBirthDate ? 'co-minor-note' : undefined}
                        />
                        {t('compare_offers.under_18')}
                    </label>
                    {viewer.minor ? (
                        <p id="co-minor-note" className="text-mute text-[13px]">
                            {t('compare_offers.minor_locked')}
                        </p>
                    ) : (
                        viewer.noBirthDate && (
                            <p id="co-minor-note" className="text-mute max-w-[60ch] text-[13px]">
                                {t('compare_offers.no_birth_date')}{' '}
                                <Link href={pagePath('passport')} className={cn(linkBtn, 'text-[13px]')}>
                                    {t('nav.passport')}
                                </Link>
                            </p>
                        )
                    )}
                </div>
                <div className="flex flex-wrap items-center gap-2.5">
                    <span className={cn(tagBase, 'bg-mint text-pitch')}>{t('compare_offers.not_ai')}</span>
                    {columns.length < MAX_OFFERS && (
                        <button ref={addRef} type="button" onClick={add} className={btnGhost}>
                            {t('compare_offers.add')}
                        </button>
                    )}
                </div>
            </div>

            {minor && <MinorRules />}

            <div className={cn('mt-4 grid gap-4 md:grid-cols-2', columns.length > 2 && 'lg:grid-cols-3')}>
                {columns.map((column, index) => (
                    <OfferColumn
                        key={column.key}
                        column={column}
                        label={labelOf(index)}
                        result={results[index]}
                        offer={offers[index]}
                        canRemove={columns.length > 1}
                        autoFocus={column.key === focusKey}
                        options={options}
                        onChange={(patch) => update(column.key, patch)}
                        onRemove={() => remove(column.key)}
                    />
                ))}
            </div>

            <p
                role="status"
                className={cn(
                    'mt-4 rounded-[12px] px-4 py-3 font-semibold',
                    strongest.kind === 'offer' ? 'bg-mint text-pitch' : strongest.kind === 'all_red' ? 'bg-alert/15 text-ink' : 'bg-soft text-mute',
                )}
            >
                {strongest.kind === 'offer'
                    ? t('compare_offers.strongest', {
                          offer: labelOf(strongest.index),
                          club: isolate(columns[strongest.index].club.trim() || '—'),
                          score: strongest.score,
                      })
                    : strongest.kind === 'all_red'
                      ? t('compare_offers.all_red')
                      : t('compare_offers.none_filled')}
            </p>

            <details className="mt-3 text-sm">
                <summary className="text-pitch-2 dark:text-sun cursor-pointer font-semibold">{t('compare_offers.how.title')}</summary>
                <p className="text-mute mt-1.5 max-w-[95ch]">{t('compare_offers.how.text', { salary: money.eur(SCORE_RULES.salaryCap) })}</p>
            </details>

            <div className="border-line text-mute mt-4 space-y-1.5 border-t pt-3 text-[13px]">
                <p>{t('compare_offers.private')}</p>
                <p>{t('compare_offers.note')}</p>
            </div>
        </SiteLayout>
    );
}

/** Under 18 (box ticked): the FIFA rules on minors (RSTP art. 18 and 19) and Contactfoot Protect's safety rules. */
function MinorRules() {
    const t = useT();
    return (
        <section className="border-sun bg-sun/15 mt-4 rounded-[14px] border p-4 sm:p-5" aria-labelledby="co-minor-title">
            <h2 id="co-minor-title" className="text-[22px]">
                {t('compare_offers.minor.title')}
            </h2>
            <ul className="mt-2 list-disc space-y-1.5 ps-5 text-[15px]">
                {['abroad', 'contract', 'travel', 'guardian', 'pay'].map((key) => (
                    <li key={key}>{t(`compare_offers.minor.${key}`)}</li>
                ))}
            </ul>
            <p className="mt-3 text-sm font-semibold">
                {t('compare_offers.minor.help')}{' '}
                <Link href={pagePath('protect')} className={linkBtn}>
                    {t('nav.protect')}
                </Link>
            </p>
        </section>
    );
}

function OfferColumn({
    column,
    label,
    result,
    offer,
    canRemove,
    autoFocus,
    options,
    onChange,
    onRemove,
}: {
    column: Column;
    label: string;
    result: OfferResult;
    offer: ComparedOffer;
    canRemove: boolean;
    autoFocus: boolean;
    options: Props['options'];
    onChange: (patch: Partial<Column>) => void;
    onRemove: () => void;
}) {
    const t = useT();
    const money = useMoney();
    const id = `co-${column.key}`;
    const filled = isFilled(offer);
    // The club name is the page's only free text: the shared scam checker reads it, as on Contactfoot Protect.
    const signs = useMemo(() => (column.club.trim() ? checkMessage(column.club) : null), [column.club]);
    const signKeys = signs
        ? [...signs.flags.map((f) => `opportunities.checker.flags.${f}`), ...(signs.outsideContact ? ['messages.warn.outside_contact'] : [])]
        : [];

    // Leaving a number field writes back the number that counts ("1 800 €" → 1800, 99 months → 72).
    const tidy = (field: 'salary' | 'months', max: number) => {
        const text = column[field];
        if (text.trim() === '') return;
        const value = String(parseWholeNumber(text, max));
        if (value !== text) onChange({ [field]: value === '0' ? '' : value } as Partial<Column>);
    };

    return (
        <section className={cn(panel, 'p-4 sm:p-5')} aria-labelledby={`${id}-title`}>
            <div className="flex items-start justify-between gap-3">
                <h2 id={`${id}-title`} className="flex flex-wrap items-center gap-2 font-sans text-base font-bold">
                    {label}
                    {column.example && <span className={chip}>{t('compare_offers.example')}</span>}
                </h2>
                {canRemove && (
                    <button type="button" onClick={onRemove} className={linkBtn} aria-label={`${t('compare_offers.remove')}: ${label}`}>
                        {t('compare_offers.remove')}
                    </button>
                )}
            </div>

            <div className="mt-3 grid gap-3">
                <label className={fieldLabel}>
                    {t('compare_offers.club')}
                    <input
                        className={inputClass}
                        value={column.club}
                        maxLength={MAX_CLUB}
                        autoComplete="off"
                        dir="auto"
                        // Only the column just added with "Add an offer" (focus on mount).
                        autoFocus={autoFocus}
                        onChange={(e) => onChange({ club: e.target.value })}
                    />
                </label>
                <label className={fieldLabel}>
                    {t('compare_offers.country')}
                    <select className={inputClass} value={column.country} onChange={(e) => onChange({ country: e.target.value })}>
                        <option value="">{t('compare_offers.country_none')}</option>
                        <CountryOptions options={options} />
                    </select>
                </label>
                <div className="grid grid-cols-2 gap-x-3 gap-y-1">
                    <label htmlFor={`${id}-salary`} className="self-end text-sm font-semibold">
                        {t('compare_offers.salary')}
                    </label>
                    <label htmlFor={`${id}-months`} className="self-end text-sm font-semibold">
                        {t('compare_offers.months')}
                    </label>
                    <input
                        id={`${id}-salary`}
                        className={inputClass}
                        inputMode="numeric"
                        autoComplete="off"
                        maxLength={12}
                        value={column.salary}
                        onChange={(e) => onChange({ salary: e.target.value })}
                        onBlur={() => tidy('salary', MAX_SALARY_EUR)}
                        aria-describedby={offer.salary > 0 ? `${id}-xof` : undefined}
                    />
                    <input
                        id={`${id}-months`}
                        className={inputClass}
                        inputMode="numeric"
                        autoComplete="off"
                        maxLength={6}
                        value={column.months}
                        onChange={(e) => onChange({ months: e.target.value })}
                        onBlur={() => tidy('months', MAX_MONTHS)}
                    />
                    {offer.salary > 0 && (
                        <small id={`${id}-xof`} className="text-mute text-[13px]">
                            ≈ {money.xof(eurToXof(offer.salary))}
                        </small>
                    )}
                </div>
                <label className={fieldLabel}>
                    {t('compare_offers.level')}
                    <select className={inputClass} value={column.level} onChange={(e) => onChange({ level: e.target.value })}>
                        {options.levels.map((code) => (
                            <option key={code} value={code}>
                                {t(`value_league_levels.${code}`)}
                            </option>
                        ))}
                    </select>
                </label>
                <div>
                    {FLAGS.map(([field, key]) => (
                        <label key={field} className="flex min-h-10 items-center gap-2.5 text-[15px]">
                            <input
                                type="checkbox"
                                className="accent-pitch size-5 shrink-0"
                                checked={column[field]}
                                onChange={(e) => onChange({ [field]: e.target.checked } as Partial<Column>)}
                            />
                            {t(key)}
                        </label>
                    ))}
                </div>
            </div>

            <div className="mt-3">
                {filled ? (
                    <>
                        <p className={cn('font-display leading-none font-extrabold', result.red ? 'text-alert' : 'text-pitch dark:text-sun')}>
                            <span aria-hidden className="text-[44px]">
                                {result.score}
                            </span>
                            <span aria-hidden className="text-lg">
                                /100
                            </span>
                            <span className="sr-only">{t('compare_offers.score', { score: result.score })}</span>
                        </p>
                        <ul className="mt-3 space-y-2">
                            {result.warnings.map((w) => (
                                <li key={w.code} className={cn(box, w.level === 'red' ? redBox : amberBox)}>
                                    {t(`compare_offers.warnings.${w.code}`)}
                                    {w.code === 'asked_for_money' && (
                                        <>
                                            {' '}
                                            <Link href={pagePath('protect')} className="underline underline-offset-2">
                                                {t('compare_offers.report')}
                                            </Link>
                                        </>
                                    )}
                                </li>
                            ))}
                            {signKeys.length > 0 && (
                                <li className={cn(box, amberBox)}>
                                    <b>{t('compare_offers.club_signs')}</b>
                                    <ul className="mt-1 list-disc ps-5">
                                        {signKeys.map((key) => (
                                            <li key={key}>{t(key)}</li>
                                        ))}
                                    </ul>
                                </li>
                            )}
                            {result.warnings.length === 0 && signKeys.length === 0 && (
                                <li className={cn(box, okBox)}>{t('compare_offers.no_warnings')}</li>
                            )}
                        </ul>
                    </>
                ) : (
                    <p className={cn(box, 'bg-soft text-mute')}>{t('compare_offers.empty_offer')}</p>
                )}
            </div>
        </section>
    );
}
