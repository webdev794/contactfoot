import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { FieldError, inputClass } from '@/components/passport/fields';
import { openAuthDialog } from '@/components/site/account-menu';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { useLocale, useT } from '@/lib/i18n';
import { pagePath } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { FormEvent, useEffect, useRef, useState } from 'react';

type Mode = 'guest' | 'player' | 'coach' | 'other';
type Level = 'declared' | 'trial_day' | 'club_confirmed';

interface Entry {
    id: number;
    year: number;
    end_year: number | null;
    type: string;
    club_name: string;
    details: string | null;
    matches: number | null;
    goals: number | null;
    assists: number | null;
    /** Set only by a club or a Contactfoot trial day, never by the player. */
    level: Level;
    check_requested: boolean;
}

interface Options {
    types: string[];
    minYear: number;
    maxYear: number;
    maxEndYear: number;
    maxEntries: number;
}

interface Props {
    stats: { open_offers: number; countries_covered: number; new_today: number };
    mode: Mode;
    role: string | null;
    entries: Entry[];
    options: Options;
}

const panel = 'rounded-[14px] border border-line bg-surface p-[18px]';
const tag = 'inline-flex items-center rounded-full bg-mint px-2.5 py-0.5 text-[13px] font-semibold text-pitch';
const soon = 'rounded-full bg-sun px-2 py-0.5 text-[12px] font-semibold text-[#3a2a00]';
const link = 'text-pitch-2 min-h-10 px-1 text-sm font-semibold underline underline-offset-2 disabled:opacity-60';
const fieldLabel = 'flex flex-col gap-1 text-sm font-semibold';

export default function Career(props: Props) {
    const { stats, mode } = props;
    const t = useT();
    const { number } = useLocale();

    return (
        <SiteLayout
            hero={
                <SiteHero
                    title={t('pages.career.title')}
                    subtitle={t('pages.career.subtitle')}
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
            <Head title={t('nav.career')} />
            {mode === 'player' ? <PlayerCareer entries={props.entries} options={props.options} /> : <NoCareer mode={mode} role={props.role} />}
        </SiteLayout>
    );
}

/** Guests: sign in. Coaches: their experience is in the passport for now. Other roles: a message. */
function NoCareer({ mode, role }: { mode: Mode; role: string | null }) {
    const t = useT();
    return (
        <section className={cn(panel, 'mx-auto max-w-2xl px-6 py-10 text-center')}>
            <h2 className="text-[clamp(26px,3vw,34px)]">{t('nav.career')}</h2>
            {mode === 'guest' && (
                <>
                    <p className="text-mute mx-auto mt-2 max-w-[52ch]">{t('career.guest')}</p>
                    <button type="button" onClick={() => openAuthDialog('signin')} className={cn(btnPitch, 'mt-4')}>
                        {t('opportunities.card.sign_in')}
                    </button>
                </>
            )}
            {mode === 'coach' && (
                <>
                    <p className="text-mute mx-auto mt-2 max-w-[52ch]">
                        {t('career.coach')} <span className={soon}>{t('coming_soon.badge')}</span>
                    </p>
                    <Link href={pagePath('passport')} className={cn(btnPitch, 'mt-4')}>
                        {t('nav.passport')}
                    </Link>
                </>
            )}
            {mode === 'other' && (
                <>
                    <p className="text-mute mx-auto mt-2 max-w-[52ch]">{t('career.other_role', { role: role ? t(`roles.${role}`) : '' })}</p>
                    <Link href={pagePath('home')} className={cn(btnPitch, 'mt-4')}>
                        {t('coming_soon.back')}
                    </Link>
                </>
            )}
        </section>
    );
}

function PlayerCareer({ entries, options }: { entries: Entry[]; options: Options }) {
    const t = useT();
    const { number } = useLocale();
    const [editing, setEditing] = useState<Entry | null>(null);
    const sum = (k: 'matches' | 'goals' | 'assists') => entries.reduce((s, e) => s + (e[k] ?? 0), 0);
    const kpis: [string, number][] = [
        ['career.kpi.matches', sum('matches')],
        ['career.kpi.goals', sum('goals')],
        ['career.kpi.assists', sum('assists')],
        ['career.kpi.entries', entries.length],
    ];

    return (
        <>
            <ul className="grid grid-cols-2 gap-3 lg:grid-cols-4">
                {kpis.map(([key, value]) => (
                    <li key={key} className={panel}>
                        <b className="font-display text-pitch block text-[34px] leading-none">{number(value)}</b>
                        <span className="text-mute text-sm">{t(key)}</span>
                    </li>
                ))}
            </ul>

            <div className="mt-4 grid gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,390px)]">
                <section className={panel}>
                    <h2 className="text-[24px]">{t('career.path')}</h2>
                    {entries.length === 0 ? (
                        <p className="text-mute mt-3">{t('career.empty')}</p>
                    ) : (
                        <ol className="mt-2">
                            {entries.map((e) => (
                                <EntryRow key={e.id} entry={e} onEdit={() => setEditing(e)} editing={editing?.id === e.id} />
                            ))}
                        </ol>
                    )}
                    {entries.some((e) => e.check_requested) && (
                        <p className="text-mute mt-3 text-[13px]">
                            <span className={soon}>{t('coming_soon.badge')}</span> {t('career.check_note')}
                        </p>
                    )}
                </section>

                <aside className={cn(panel, 'self-start')}>
                    <EntryForm
                        key={editing?.id ?? 'new'}
                        entry={editing}
                        options={options}
                        full={!editing && entries.length >= options.maxEntries}
                        onDone={() => setEditing(null)}
                    />
                    <p className="text-mute mt-3 text-[13px]">{t('career.note')}</p>
                </aside>
            </div>
        </>
    );
}

function yearLabel(e: Pick<Entry, 'year' | 'end_year'>): string {
    if (!e.end_year || e.end_year === e.year) return String(e.year);
    return e.end_year === e.year + 1 ? `${e.year}/${String(e.end_year).slice(-2)}` : `${e.year}–${e.end_year}`;
}

function EntryRow({ entry: e, onEdit, editing }: { entry: Entry; onEdit: () => void; editing: boolean }) {
    const t = useT();
    const { number } = useLocale();
    const [busy, setBusy] = useState(false);
    const opts = { preserveScroll: true, preserveState: true, onFinish: () => setBusy(false) };
    const remove = () => {
        if (!window.confirm(t('career.confirm_delete'))) return;
        setBusy(true);
        router.delete(route('career.destroy', e.id), opts);
    };
    const requestCheck = () => {
        setBusy(true);
        router.post(route('career.check', e.id), {}, opts);
    };
    const stats = (
        [
            ['matches', 'career.kpi.matches'],
            ['goals', 'career.kpi.goals'],
            ['assists', 'career.kpi.assists'],
        ] as const
    ).filter(([k]) => e[k] != null);

    return (
        <li
            className={cn(
                'border-line grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 border-b py-4 last:border-b-0',
                editing && 'bg-mint/40 -mx-2 rounded-lg px-2',
            )}
        >
            <span dir="ltr" className="font-display text-pitch min-w-[72px] text-[28px] leading-none font-extrabold">
                {yearLabel(e)}
            </span>
            <div>
                <p className="flex flex-wrap items-center gap-1.5">
                    <b className="me-1">{e.club_name}</b>
                    <span className={tag}>{t(`career_types.${e.type}`)}</span>
                    <span className={e.level === 'declared' ? tag : cn(tag, 'bg-sun text-[#3a2a00]')}>{t(`verification_levels.${e.level}`)}</span>
                    {e.level === 'declared' &&
                        (e.check_requested ? (
                            <span className={cn(tag, 'bg-line text-ink')}>{t('career.check_requested')}</span>
                        ) : (
                            <button type="button" onClick={requestCheck} disabled={busy} className={link}>
                                {t('career.request_check')}
                            </button>
                        ))}
                </p>
                {stats.length > 0 && (
                    <p className="text-mute mt-1 flex flex-wrap gap-x-3 text-sm">
                        {stats.map(([k, label]) => (
                            <span key={k}>{`${number(e[k] ?? 0)} ${t(label)}`}</span>
                        ))}
                    </p>
                )}
                {e.details && <p className="mt-1.5 whitespace-pre-line">{e.details}</p>}
                <p className="mt-1 flex gap-3">
                    <button type="button" onClick={onEdit} disabled={busy} className={link}>
                        {t('career.edit')}
                    </button>
                    <button type="button" onClick={remove} disabled={busy} className={link}>
                        {t('career.delete')}
                    </button>
                </p>
            </div>
        </li>
    );
}

type FormData = {
    year: string;
    end_year: string;
    type: string;
    club_name: string;
    matches: string;
    goals: string;
    assists: string;
    details: string;
};

const str = (n: number | null | undefined) => (n == null ? '' : String(n));

/** Add an entry, or edit the one chosen in the list (same form; key resets it). */
function EntryForm({ entry, options, full, onDone }: { entry: Entry | null; options: Options; full: boolean; onDone: () => void }) {
    const t = useT();
    const heading = useRef<HTMLHeadingElement>(null);
    const form = useForm<FormData>({
        year: entry ? String(entry.year) : String(options.maxYear),
        end_year: str(entry?.end_year),
        type: entry?.type ?? options.types[0] ?? '',
        club_name: entry?.club_name ?? '',
        matches: str(entry?.matches),
        goals: str(entry?.goals),
        assists: str(entry?.assists),
        details: entry?.details ?? '',
    });
    const errors = form.errors as Record<string, string | undefined>;

    useEffect(() => {
        if (entry) heading.current?.focus();
    }, [entry]);

    const submit = (ev: FormEvent) => {
        ev.preventDefault();
        const opts = {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                if (entry) onDone();
                else form.reset();
            },
        };
        if (entry) form.put(route('career.update', entry.id), opts);
        else form.post(route('career.store'), opts);
    };

    const num = (field: 'matches' | 'goals' | 'assists') => (
        <label className={fieldLabel}>
            {t(`career.${field}`)}
            <input
                type="number"
                inputMode="numeric"
                min={0}
                max={999}
                value={form.data[field]}
                onChange={(e) => form.setData(field, e.target.value)}
                // mt-auto: a label that wraps (e.g. Arabic "Assists" on a phone) keeps the three inputs in line
                className={cn(inputClass, 'mt-auto')}
            />
            <FieldError message={errors[field]} />
        </label>
    );

    return (
        <form onSubmit={submit} noValidate>
            <h2 ref={heading} tabIndex={-1} className="text-[24px] outline-none">
                {entry ? t('career.edit_title') : t('career.add_title')}
            </h2>
            <div className="mt-3 grid grid-cols-2 gap-3">
                <label className={fieldLabel}>
                    {t('career.year')}
                    <input
                        type="number"
                        inputMode="numeric"
                        min={options.minYear}
                        max={options.maxYear}
                        value={form.data.year}
                        onChange={(e) => form.setData('year', e.target.value)}
                        required
                        className={inputClass}
                    />
                    <FieldError message={errors.year} />
                </label>
                <label className={fieldLabel}>
                    {t('career.end_year')}
                    <input
                        type="number"
                        inputMode="numeric"
                        min={Number(form.data.year) || options.minYear}
                        max={options.maxEndYear}
                        value={form.data.end_year}
                        onChange={(e) => form.setData('end_year', e.target.value)}
                        className={inputClass}
                    />
                    <FieldError message={errors.end_year} />
                </label>
                <label className={cn(fieldLabel, 'col-span-2')}>
                    {t('career.type')}
                    <select value={form.data.type} onChange={(e) => form.setData('type', e.target.value)} className={inputClass}>
                        {options.types.map((type) => (
                            <option key={type} value={type}>
                                {t(`career_types.${type}`)}
                            </option>
                        ))}
                    </select>
                    <FieldError message={errors.type} />
                </label>
                <label className={cn(fieldLabel, 'col-span-2')}>
                    {t('career.club')}
                    <input
                        value={form.data.club_name}
                        onChange={(e) => form.setData('club_name', e.target.value)}
                        maxLength={120}
                        required
                        className={inputClass}
                    />
                    <FieldError message={errors.club_name} />
                </label>
            </div>
            <div className="mt-3 grid grid-cols-3 gap-3">
                {num('matches')}
                {num('goals')}
                {num('assists')}
            </div>
            <label className={cn(fieldLabel, 'mt-3')}>
                {t('career.details')}
                <input value={form.data.details} onChange={(e) => form.setData('details', e.target.value)} maxLength={200} className={inputClass} />
                <FieldError message={errors.details} />
            </label>
            {entry && entry.level !== 'declared' && <p className="text-mute mt-3 text-[13px]">{t('career.edit_resets')}</p>}
            {full && <FieldError message="career.errors.too_many" />}
            <div className="mt-4 flex gap-2.5">
                {entry && (
                    <button type="button" onClick={onDone} className={cn(btnGhost, 'flex-1')}>
                        {t('career.cancel')}
                    </button>
                )}
                <button type="submit" disabled={form.processing || full} className={cn(btnPitch, 'flex-1')}>
                    {entry ? t('career.save') : t('career.add')}
                </button>
            </div>
        </form>
    );
}
