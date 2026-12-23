import { linkBtn, panel } from '@/components/network/directory';
import { chip } from '@/components/news/article-meta';
import { btnGhost } from '@/components/opportunities/offer-card';
import { inputClass } from '@/components/passport/fields';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { useLocale, useT } from '@/lib/i18n';
import { pagePath } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Head } from '@inertiajs/react';
import { cleanClubName, EUR_TO_XOF, parseAmount, xofToEur } from '@shared/compareOffers';
import {
    computeTrainingRewards,
    EXAMPLE_FEE_STATE,
    EXAMPLE_ROWS,
    feeAfter,
    MAX_CLUB_NAME,
    MAX_FEE_EUR,
    MAX_ROWS,
    nextRowAges,
    readAgeText,
    type RowCheck,
    type TrainingRow,
} from '@shared/trainingRewards';
import { X } from 'lucide-react';
import { useMemo, useReducer, useRef, useState } from 'react';

interface CareerRow {
    club: string;
    from: number;
    to: number;
}

interface Props {
    stats: { open_offers: number; countries_covered: number; new_today: number };
    viewer: {
        signedIn: boolean;
        /**
         * Players only: their own "My career" club entries as ages (worked out on the server, the date of birth is never
         * sent), to fill the history in with one click. needsBirthDate: entries exist but no date of birth. Null for
         * guests and other roles.
         */
        career: { rows: CareerRow[]; needsBirthDate: boolean } | null;
    };
}

/** Currency the fee is typed in (as the salary on Compare offers): euros, or CFA francs at the fixed parity. */
type Currency = 'EUR' | 'XOF';

/** One row as typed: the ages stay text while typing (read by parseAmount, like every number on the site). */
interface RowState {
    key: number;
    club: string;
    from: string;
    to: string;
}

const MAX_FEE_XOF = Math.round(MAX_FEE_EUR * EUR_TO_XOF);

/** Official texts on training rewards: the FIFA Clearing House regulations and explanatory notes (prototype's link). */
const CLEARING_HOUSE_URL = 'https://inside.fifa.com/transfer-system/clearing-house/regulations-and-explanatory-notes';

const CARDS = ['rule', 'compensation', 'file'] as const;

/** An age typed in any script ("12", "١٢", "１２", "12 ans"): its whole number; no digit or a minus is "not typed" (B219). */
const readAge = (text: string): number | null => readAgeText(text, (s) => parseAmount(s, 999));

const typed = (row: RowState): TrainingRow => ({ club: cleanClubName(row.club), from: readAge(row.from), to: readAge(row.to) });

const toState = (row: TrainingRow, key: number): RowState => ({
    key,
    club: row.club,
    from: row.from === null ? '' : String(row.from),
    to: row.to === null ? '' : String(row.to),
});

const box = 'rounded-[10px] px-3 py-2.5 text-sm';
const th = 'border-line border-b px-2 py-2.5 text-start align-middle text-sm font-bold';
const td = 'border-line border-b px-2 py-2.5 text-start align-middle';

/** Amounts in the page language: euros with cents only when there are some, CFA francs whole. */
function useFormats() {
    const { intl, locale, number } = useLocale();
    return useMemo(() => {
        const money = (currency: string, decimals: number) => {
            try {
                return new Intl.NumberFormat(intl, { style: 'currency', currency, minimumFractionDigits: decimals, maximumFractionDigits: decimals });
            } catch {
                return new Intl.NumberFormat(intl, { maximumFractionDigits: decimals });
            }
        };
        const eur0 = money('EUR', 0);
        const eur2 = money('EUR', 2);
        const xof = money('XOF', 0);
        const pct = new Intl.NumberFormat(intl, { style: 'percent', maximumFractionDigits: 2 });
        const eur = (n: number) => (Number.isInteger(n) ? eur0 : eur2).format(n);
        // A list of ages: "22, 23"; Chinese and Arabic use their own comma.
        const sep = locale === 'zh' ? '、' : locale === 'ar' ? '، ' : ', ';
        return {
            eur,
            xof: (n: number) => xof.format(Math.round(n)),
            in: (currency: Currency, n: number) => (currency === 'XOF' ? xof.format(Math.round(n)) : eur(n)),
            pct: (n: number) => pct.format(n / 100),
            ages: (ages: number[]) => ages.map((a) => number(a)).join(sep),
        };
    }, [intl, locale, number]);
}

export default function TrainingRewards({ stats, viewer }: Props) {
    const t = useT();
    const { number } = useLocale();
    const f = useFormats();
    const nextKey = useRef(EXAMPLE_ROWS.length);
    const addRef = useRef<HTMLButtonElement>(null);
    // The fee stays the design's example until something is typed in the fee field (a currency change is not typing,
    // B217): "Fill in from My career" then empties it, so the player's real clubs never get amounts from a fee nobody
    // typed (feeAfter, trainingRewards.ts).
    const [feeState, feeEvent] = useReducer(feeAfter, EXAMPLE_FEE_STATE);
    const fee = feeState.text;
    const [currency, setCurrency] = useState<Currency>('EUR');
    const [rows, setRows] = useState<RowState[]>(() => EXAMPLE_ROWS.map(toState));
    // The design's example (fee and clubs), tagged "Example" until anything is changed.
    const [example, setExample] = useState(true);
    const [filled, setFilled] = useState(false);
    const [focusKey, setFocusKey] = useState<number | null>(null);

    const feeValue = parseAmount(fee, currency === 'XOF' ? MAX_FEE_XOF : MAX_FEE_EUR);
    const typedRows = useMemo(() => rows.map(typed), [rows]);
    const result = useMemo(
        () => computeTrainingRewards(feeValue, typedRows, { decimals: currency === 'XOF' ? 0 : 2 }),
        [feeValue, typedRows, currency],
    );

    const changed = () => {
        setExample(false);
        setFilled(false);
    };

    const updateRow = (key: number, patch: Partial<RowState>) => {
        setRows((rs) => rs.map((r) => (r.key === key ? { ...r, ...patch } : r)));
        changed();
    };

    const add = () => {
        const key = nextKey.current++;
        // The limit is read inside the update: two clicks handled together still stop at twelve rows.
        setRows((rs) => (rs.length >= MAX_ROWS ? rs : [...rs, toState({ club: '', ...nextRowAges(rs.map(typed)) }, key)]));
        setFocusKey(key);
        changed();
    };

    const remove = (key: number) => {
        setRows((rs) => rs.filter((r) => r.key !== key));
        changed();
        // The button that had the focus is gone: "Add a club" is always there after a removal.
        requestAnimationFrame(() => addRef.current?.focus());
    };

    const fillFromCareer = () => {
        const career = viewer.career?.rows ?? [];
        if (career.length === 0) return;
        setRows(career.slice(0, MAX_ROWS).map((r) => toState(r, nextKey.current++)));
        feeEvent({ type: 'fill' });
        setFocusKey(null);
        setExample(false);
        setFilled(true);
    };

    // Leaving the fee writes back the number that counts ("500 000 €" → 500000, "1.5m" → 1500000); 0 shows empty.
    const tidyFee = () => {
        if (fee.trim() === '') return;
        feeEvent({ type: 'tidy', text: feeValue > 0 ? String(feeValue) : '' });
    };

    const other = currency === 'XOF' ? `≈ ${f.eur(xofToEur(result.total))}` : f.xof(result.total * EUR_TO_XOF);

    return (
        <SiteLayout
            hero={
                <SiteHero
                    title={t('pages.training_rewards.title')}
                    subtitle={t('pages.training_rewards.subtitle')}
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
            <Head title={t('nav.training_rewards')} />

            <div className="grid grid-cols-1 items-start gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,25rem)]">
                <section className={cn(panel, 'p-5 sm:p-6')} aria-labelledby="tr-title">
                    <div className="flex flex-wrap items-center gap-2">
                        <h2 id="tr-title" className="text-[clamp(22px,2.6vw,26px)]">
                            {t('training_rewards.title')}
                        </h2>
                        {example && <span className={chip}>{t('training_rewards.example')}</span>}
                    </div>

                    <div className="mt-3 grid grid-cols-[minmax(0,1fr)_auto] gap-x-3 gap-y-1">
                        <label htmlFor="tr-fee" className="col-span-2 text-sm font-semibold">
                            {t('training_rewards.fee')}
                        </label>
                        {/* dir="auto": "1 500 000" keeps its order in an Arabic page (B215). */}
                        <input
                            id="tr-fee"
                            className={inputClass}
                            inputMode="numeric"
                            autoComplete="off"
                            dir="auto"
                            maxLength={24}
                            value={fee}
                            onChange={(e) => {
                                feeEvent({ type: 'type', text: e.target.value });
                                changed();
                            }}
                            onBlur={tidyFee}
                            aria-describedby={feeValue > 0 ? 'tr-fee-other' : undefined}
                        />
                        <select
                            className={cn(inputClass, 'w-auto px-2')}
                            aria-label={t('training_rewards.currency')}
                            value={currency}
                            onChange={(e) => {
                                setCurrency(e.target.value as Currency);
                                // B217: choosing F CFA (or € again) leaves an example fee an example.
                                feeEvent({ type: 'currency' });
                                changed();
                            }}
                        >
                            <option value="EUR">€</option>
                            <option value="XOF">F CFA</option>
                        </select>
                        {feeValue > 0 && (
                            <small id="tr-fee-other" className="text-mute col-span-2 text-[13px]">
                                ≈ {currency === 'XOF' ? f.eur(xofToEur(feeValue)) : f.xof(feeValue * EUR_TO_XOF)}
                            </small>
                        )}
                    </div>

                    <h3 className="border-line mt-5 border-b pb-2 text-[19px]">{t('training_rewards.history')}</h3>
                    <p className="text-mute mt-1.5 text-[13px]">{t('training_rewards.ages_hint')}</p>
                    {viewer.career && <CareerFill career={viewer.career} filled={filled} onFill={fillFromCareer} />}

                    <ul className="mt-1">
                        {rows.map((row, index) => (
                            <RowEditor
                                key={row.key}
                                row={row}
                                index={index}
                                check={result.rows[index]}
                                autoFocus={row.key === focusKey}
                                onChange={(patch) => updateRow(row.key, patch)}
                                onRemove={() => remove(row.key)}
                            />
                        ))}
                    </ul>
                    {rows.length < MAX_ROWS && (
                        <button ref={addRef} type="button" onClick={add} className={cn(btnGhost, 'mt-3')}>
                            {t('training_rewards.add')}
                        </button>
                    )}
                </section>

                <aside className={cn(panel, 'p-5 sm:p-6')} aria-labelledby="tr-total">
                    <p id="tr-total" className="text-mute text-sm">
                        {t('training_rewards.total')}
                    </p>
                    <p className="font-display text-pitch dark:text-sun mt-1 text-[clamp(44px,6vw,64px)] leading-none break-words">
                        {f.in(currency, result.total)}
                    </p>
                    <p className="text-mute mt-2 text-sm">
                        {other} · {t('training_rewards.of_fee', { percent: f.pct(result.totalPercent) })}
                    </p>
                    {result.fee === 0 && <p className={cn(box, 'bg-soft text-ink mt-3')}>{t('training_rewards.no_fee')}</p>}

                    {result.clubs.length > 0 ? (
                        <div className="mt-4 overflow-x-auto">
                            <table className="w-full border-collapse text-[15px]">
                                <caption className="sr-only">{t('training_rewards.table')}</caption>
                                <thead>
                                    <tr>
                                        <th scope="col" className={th}>
                                            {t('training_rewards.club')}
                                        </th>
                                        <th scope="col" className={th}>
                                            {t('training_rewards.years')}
                                        </th>
                                        <th scope="col" className={th}>
                                            {t('training_rewards.percent')}
                                        </th>
                                        <th scope="col" className={th}>
                                            {t('training_rewards.amount')}
                                        </th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {result.clubs.map((club, i) => (
                                        <tr key={`${i}-${club.name}`}>
                                            <th scope="row" className={cn(td, 'font-semibold [overflow-wrap:anywhere]')}>
                                                <bdi>{club.name}</bdi>
                                            </th>
                                            <td className={td}>{number(club.years)}</td>
                                            <td className={cn(td, 'whitespace-nowrap')}>{f.pct(club.percent)}</td>
                                            <td className={cn(td, 'whitespace-nowrap')}>{f.in(currency, club.amount)}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    ) : (
                        <p className={cn(box, 'bg-soft text-mute mt-4')}>{t('training_rewards.no_clubs')}</p>
                    )}

                    {result.overlapAges.length > 0 && (
                        <p className={cn(box, 'bg-alert/15 text-ink mt-3 font-semibold')}>
                            {t('training_rewards.overlap', { ages: f.ages(result.overlapAges) })}
                        </p>
                    )}
                    {result.missingAges.length > 0 && (
                        <div className={cn(box, 'bg-sun/25 text-ink mt-3 space-y-1')}>
                            <p>{t('training_rewards.missing', { ages: f.ages(result.missingAges) })}</p>
                            <p>
                                {t('training_rewards.missing_share', {
                                    percent: f.pct(result.missingPercent),
                                    amount: f.in(currency, result.missingAmount),
                                })}
                            </p>
                        </div>
                    )}

                    {/* B216: who pays, and the site's never-pay line (as Compare offers, Trial days and Protect). */}
                    <div className="border-sun bg-sun/15 text-ink mt-4 space-y-1.5 rounded-[10px] border px-3 py-2.5 text-sm">
                        <p className="font-semibold">{t('training_rewards.never_pay')}</p>
                        <p>
                            {t('training_rewards.report')}{' '}
                            <a href={pagePath('protect')} target="_blank" rel="noopener noreferrer" className={cn(linkBtn, 'text-sm')}>
                                {t('nav.protect')}
                                <span className="sr-only"> {t('training_rewards.new_tab')}</span>
                            </a>
                        </p>
                    </div>
                </aside>
            </div>

            <ol className="mt-6 grid gap-4 md:grid-cols-3">
                {CARDS.map((card, i) => (
                    <li key={card} className={cn(panel, 'flex flex-col gap-1.5 p-4')}>
                        <span aria-hidden className="bg-pitch grid size-9 shrink-0 place-items-center rounded-full font-extrabold text-white">
                            {number(i + 1)}
                        </span>
                        <h3 className="mt-1 font-sans text-base font-bold">{t(`training_rewards.cards.${card}.title`)}</h3>
                        <p className="text-mute text-sm">{t(`training_rewards.cards.${card}.text`)}</p>
                    </li>
                ))}
            </ol>

            <p className="text-mute mt-4 text-[13px]">
                {t('training_rewards.note')}{' '}
                <a
                    href={CLEARING_HOUSE_URL}
                    target="_blank"
                    rel="noopener noreferrer"
                    className="text-pitch-2 dark:text-sun font-semibold whitespace-nowrap underline underline-offset-2"
                >
                    {t('training_rewards.clearing_house')}
                    <span className="sr-only"> {t('training_rewards.new_tab')}</span>
                </a>
            </p>
            <div className="border-line text-mute mt-4 space-y-1.5 border-t pt-3 text-[13px]">
                <p>{t('training_rewards.example_note')}</p>
                <p>{t('training_rewards.private')}</p>
            </div>
        </SiteLayout>
    );
}

/** Players: fill the history in from their own "My career" (nothing is saved), or why it can't be done yet. */
function CareerFill({ career, filled, onFill }: { career: NonNullable<Props['viewer']['career']>; filled: boolean; onFill: () => void }) {
    const t = useT();
    if (career.rows.length > 0) {
        return (
            <div className="mt-2 flex flex-wrap items-center gap-x-3 gap-y-1">
                <button type="button" onClick={onFill} className={btnGhost}>
                    {t('training_rewards.career.fill')}
                </button>
                <p className="text-mute max-w-[60ch] text-[13px]" role="status">
                    {filled ? t('training_rewards.career.done') : t('training_rewards.career.help')}
                </p>
            </div>
        );
    }
    if (!career.needsBirthDate) return null;
    // A link to another page opens in a new tab, so what was typed here stays (nothing is kept on leaving, B208).
    return (
        <p className="text-mute mt-2 text-[13px]">
            {t('training_rewards.career.no_birth_date')}{' '}
            <a href={pagePath('passport')} target="_blank" rel="noopener noreferrer" className={cn(linkBtn, 'text-[13px]')}>
                {t('nav.passport')}
                <span className="sr-only"> {t('training_rewards.new_tab')}</span>
            </a>
        </p>
    );
}

function RowEditor({
    row,
    index,
    check,
    autoFocus,
    onChange,
    onRemove,
}: {
    row: RowState;
    index: number;
    check: RowCheck;
    autoFocus: boolean;
    onChange: (patch: Partial<RowState>) => void;
    onRemove: () => void;
}) {
    const t = useT();
    const id = `tr-row-${row.key}`;
    const name = cleanClubName(row.club).trim() || t('training_rewards.row', { n: index + 1 });
    const issue = check.issue;
    const agesWrong = issue === 'reversed' || issue === 'out_of_range' || issue === 'overlap';
    const described = [issue ? `${id}-issue` : '', check.partlyOutside ? `${id}-outside` : ''].filter(Boolean).join(' ') || undefined;

    // Leaving an age writes back the whole number that counts ("١٢" → 12, "12.5" → 12).
    const tidy = (field: 'from' | 'to') => {
        const age = readAge(row[field]);
        if (age !== null && String(age) !== row[field]) onChange({ [field]: String(age) });
    };

    const ageInput = (field: 'from' | 'to') => (
        <label className="text-mute flex items-center gap-1.5 text-sm">
            {t(`training_rewards.${field}`)}
            <input
                className={cn(inputClass, 'w-16 px-2 text-center')}
                inputMode="numeric"
                autoComplete="off"
                dir="auto"
                maxLength={6}
                value={row[field]}
                aria-label={`${name}: ${t(`training_rewards.${field}`)}`}
                aria-invalid={agesWrong || (issue === 'incomplete' && readAge(row[field]) === null) || undefined}
                aria-describedby={described}
                onChange={(e) => onChange({ [field]: e.target.value })}
                onBlur={() => tidy(field)}
            />
        </label>
    );

    return (
        <li className="border-line border-b py-2.5">
            <div className="flex flex-wrap items-center gap-x-2.5 gap-y-2">
                <input
                    className={cn(inputClass, 'min-w-0 basis-full sm:flex-1 sm:basis-48')}
                    value={row.club}
                    maxLength={MAX_CLUB_NAME}
                    autoComplete="off"
                    dir="auto"
                    // Only the row just added with "Add a club" (focus on mount).
                    autoFocus={autoFocus}
                    aria-label={`${t('training_rewards.club')} (${t('training_rewards.row', { n: index + 1 })})`}
                    aria-invalid={issue === 'no_club' || undefined}
                    aria-describedby={described}
                    onChange={(e) => onChange({ club: e.target.value })}
                />
                <div className="flex items-center gap-2">
                    {ageInput('from')}
                    {ageInput('to')}
                    <span className="text-mute text-sm">{t('training_rewards.yrs')}</span>
                    <button
                        type="button"
                        onClick={onRemove}
                        className="text-pitch-2 dark:text-sun hover:bg-soft grid size-11 shrink-0 place-items-center rounded-[10px]"
                        aria-label={`${t('training_rewards.remove')}: ${name}`}
                    >
                        <X className="size-5" aria-hidden />
                    </button>
                </div>
            </div>
            {issue && (
                <p id={`${id}-issue`} className="text-alert mt-1 text-[13px] font-semibold">
                    {t(`training_rewards.issues.${issue}`)}
                </p>
            )}
            {check.partlyOutside && (
                <p id={`${id}-outside`} className="text-mute mt-1 text-[13px]">
                    {t('training_rewards.issues.partly_outside')}
                </p>
            )}
        </li>
    );
}
