import { CoachDiplomas, type CoachOwnDiploma } from '@/components/career/coach-diplomas';
import { CoachEntry, useEntryFacts } from '@/components/career/coach-entry';
import { fold } from '@/components/network/directory';
import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { CountryOptions, FieldError, inputClass } from '@/components/passport/fields';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { pagePath } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Link, router, useForm } from '@inertiajs/react';
import { FormEvent, useEffect, useRef, useState } from 'react';

/** The coach's own entry: the public data, its id (edit / delete), its check level and whether a check was asked. */
export interface CoachOwnEntry extends CoachEntry {
    id: number;
    /** declared | team_checked (Administration › Career checks, decisions.md 2026-12-30) */
    verification: string;
    check_requested: boolean;
}

/** CareerController::coachPage */
export interface CoachCareerData {
    entries: CoachOwnEntry[];
    /** Diplomas and licences beyond the main licence (CoachDiploma::ownerData). */
    diplomas: CoachOwnDiploma[];
    hasProfile: boolean;
    /** The coach passport is shown on Network › Coaches, and the career with it (never for an under-18). */
    inDirectory: boolean;
    minor: boolean;
    hasGuardian: boolean;
    /** Passport speciality and country: where the form starts. */
    speciality: string | null;
    country: string | null;
    options: {
        roles: string[];
        teamCategories: string[];
        ageGroups: string[];
        levels: string[];
        countries: { code: string; continent: string }[];
        continents: string[];
        minYear: number;
        maxYear: number;
        maxEntries: number;
        maxClub: number;
        maxAchievements: number;
        maxDiplomas: number;
        maxDiplomaText: number;
        maxDocumentKb: number;
    };
}

const panel = 'rounded-[14px] border border-line bg-surface p-[18px]';
const tag = 'inline-flex items-center rounded-full bg-mint px-2.5 py-0.5 text-[13px] font-semibold text-pitch';
// Accessibility part 2: 44 px tall on phones, yellow in the dark theme (as the players' My career).
const link = 'hit-area text-pitch-2 dark:text-sun min-h-11 px-1 text-sm font-semibold underline underline-offset-2 disabled:opacity-60';
const fieldLabel = 'flex flex-col gap-1 text-sm font-semibold';

/**
 * My space › My career for coach accounts (decisions.md 2026-12-24): the coaching career (club or team, role, team,
 * country, level, years or "still held", achievements), declared by the coach. Shown to others only with the coach's
 * card on Network › Coaches (when the coach chose to be listed there; never an under-18).
 */
export function CoachCareer({ data }: { data: CoachCareerData }) {
    const t = useT();
    const { number } = useLocale();
    const { entries, options } = data;
    const [editing, setEditing] = useState<CoachOwnEntry | null>(null);
    const since = entries.length ? Math.min(...entries.map((e) => e.start_year)) : null;
    // Counters: the label follows the number (plural forms, B248); the year is not a quantity (no plural, no separator).
    const clubs = new Set(entries.map((e) => fold(e.club_name).replace(/\s+/g, ' ').trim())).size;
    const countries = new Set(entries.map((e) => e.country)).size;
    const kpis: [string, string, string][] = [
        ['entries', number(entries.length), t('coach_career.kpi.entries_count', { count: entries.length })],
        ['clubs', number(clubs), t('coach_career.kpi.clubs_count', { count: clubs })],
        ['countries', number(countries), t('coach_career.kpi.countries_count', { count: countries })],
        ['since', since === null ? '—' : String(since), t('coach_career.kpi.since')],
    ];

    return (
        <>
            <Visibility data={data} />
            <ul className="mt-4 grid grid-cols-2 gap-3 lg:grid-cols-4">
                {kpis.map(([key, value, label]) => (
                    <li key={key} className={panel}>
                        <b className="font-display text-pitch dark:text-sun block text-[34px] leading-none">{value}</b>
                        <span className="text-mute text-sm">{label}</span>
                    </li>
                ))}
            </ul>

            <div className="mt-4 grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,390px)]">
                <section className={panel}>
                    <h2 className="text-[24px]">{t('coach_career.path')}</h2>
                    {entries.length === 0 ? (
                        <p className="text-mute mt-3">{t('coach_career.empty')}</p>
                    ) : (
                        <ol className="mt-2">
                            {entries.map((e) => (
                                <EntryRow key={e.id} entry={e} onEdit={() => setEditing(e)} editing={editing?.id === e.id} />
                            ))}
                        </ol>
                    )}
                </section>

                <aside className={cn(panel, 'self-start')}>
                    <EntryForm
                        key={editing?.id ?? 'new'}
                        entry={editing}
                        data={data}
                        full={!editing && entries.length >= options.maxEntries}
                        onDone={() => setEditing(null)}
                    />
                    <p className="text-mute mt-3 text-[13px]">{t('coach_career.note_checks')}</p>
                </aside>
            </div>
            <CoachDiplomas data={data} />
        </>
    );
}

/** Who sees the career: under-18 (private, guardian link), shown on Network › Coaches, or not shown there. */
function Visibility({ data }: { data: CoachCareerData }) {
    const t = useT();
    if (data.minor) {
        return (
            <p className="border-sun bg-surface rounded-[14px] border-2 p-4 text-sm" role="note">
                {t('coach_career.minor')}{' '}
                {!data.hasGuardian && (
                    <Link href={`${pagePath('passport')}?guardian=1`} className="text-pitch-2 dark:text-sun font-semibold underline">
                        {t('home.steps.link_guardian')}
                    </Link>
                )}
            </p>
        );
    }
    return (
        <p className="border-line bg-mint/60 rounded-[14px] border p-4 text-sm dark:bg-transparent" role="note">
            {data.inDirectory ? t('coach_career.shown') : t('coach_career.hidden')}{' '}
            <Link href={pagePath('coaches')} className="text-pitch-2 dark:text-sun font-semibold underline">
                {data.inDirectory ? t('coach_career.see_card') : t('coaches.mine.not_in_directory')}
            </Link>
        </p>
    );
}

function EntryRow({ entry: e, onEdit, editing }: { entry: CoachOwnEntry; onEdit: () => void; editing: boolean }) {
    const t = useT();
    const label = useLabels();
    const facts = useEntryFacts();
    const [busy, setBusy] = useState(false);
    const remove = () => {
        if (!window.confirm(t('career.confirm_delete'))) return;
        setBusy(true);
        router.delete(route('career.coach.destroy', e.id), { preserveScroll: true, preserveState: true, onFinish: () => setBusy(false) });
    };
    const requestCheck = () => {
        setBusy(true);
        router.post(route('career.coach.check', e.id), {}, { preserveScroll: true, preserveState: true, onFinish: () => setBusy(false) });
    };

    return (
        <li
            className={cn(
                'border-line grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 border-b py-4 last:border-b-0',
                editing && 'bg-mint/40 -mx-2 rounded-lg px-2',
            )}
        >
            <div className="min-w-[72px]">
                <span dir="ltr" className="font-display text-pitch dark:text-sun block text-[28px] leading-none font-extrabold">
                    {e.start_year}
                </span>
                {(e.is_current || e.end_year) && (
                    <span className="text-mute mt-1 block text-[13px]">
                        {e.is_current ? t('coach_career.to_date') : t('coach_career.to_year', { year: e.end_year ?? '' })}
                    </span>
                )}
            </div>
            <div className="min-w-0">
                <p className="flex flex-wrap items-center gap-1.5">
                    <b className="me-1 min-w-0 [overflow-wrap:anywhere]" dir="auto">
                        {e.club_name}
                    </b>
                    <span className={tag}>{label.position(e.role)}</span>
                    <span className={cn(tag, e.verification === 'team_checked' && 'bg-sun text-[#2b2000]')}>
                        {e.verification === 'team_checked' ? t('coach_career.level.team_checked') : t('coach_career.declared')}
                    </span>
                </p>
                <p className="text-mute mt-1 text-sm">{facts(e)}</p>
                {e.achievements && (
                    <p className="mt-1.5 [overflow-wrap:anywhere]" dir="auto">
                        {e.achievements}
                    </p>
                )}
                {e.check_requested && <p className="text-mute mt-1 text-sm">{t('coach_career.check_requested')}</p>}
                <p className="mt-1 flex flex-wrap gap-x-3">
                    <button type="button" onClick={onEdit} disabled={busy} className={link}>
                        {t('career.edit')}
                    </button>
                    {e.verification === 'declared' && !e.check_requested && (
                        <button type="button" onClick={requestCheck} disabled={busy} className={link}>
                            {t('career.request_check')}
                        </button>
                    )}
                    <button type="button" onClick={remove} disabled={busy} className={link}>
                        {t('career.delete')}
                    </button>
                </p>
            </div>
        </li>
    );
}

type FormData = {
    start_year: string;
    end_year: string;
    is_current: boolean;
    club_name: string;
    role: string;
    team_category: string;
    age_group: string;
    country: string;
    level: string;
    achievements: string;
};

/** Add an entry, or edit the one chosen in the list (same form; the key resets it). */
function EntryForm({ entry, data, full, onDone }: { entry: CoachOwnEntry | null; data: CoachCareerData; full: boolean; onDone: () => void }) {
    const t = useT();
    const label = useLabels();
    const { options } = data;
    const heading = useRef<HTMLHeadingElement>(null);
    const form = useForm<FormData>({
        start_year: entry ? String(entry.start_year) : String(options.maxYear),
        end_year: entry?.end_year ? String(entry.end_year) : '',
        is_current: entry?.is_current ?? false,
        club_name: entry?.club_name ?? '',
        role: entry?.role ?? (data.speciality && options.roles.includes(data.speciality) ? data.speciality : (options.roles[0] ?? '')),
        team_category: entry?.team_category ?? '',
        age_group: entry?.age_group ?? '',
        country: entry?.country ?? data.entries[0]?.country ?? data.country ?? '',
        level: entry?.level ?? '',
        achievements: entry?.achievements ?? '',
    });
    const errors = form.errors as Record<string, string | undefined>;
    const youth = form.data.team_category === 'youth';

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
        if (entry) form.put(route('career.coach.update', entry.id), opts);
        else form.post(route('career.coach.store'), opts);
    };

    return (
        <form onSubmit={submit} noValidate>
            <h2 ref={heading} tabIndex={-1} className="text-[24px] outline-none">
                {entry ? t('career.edit_title') : t('career.add_title')}
            </h2>
            <div className="mt-3 grid grid-cols-2 gap-3">
                <label className={fieldLabel}>
                    {t('coach_career.from')}
                    <input
                        type="number"
                        inputMode="numeric"
                        min={options.minYear}
                        max={options.maxYear}
                        value={form.data.start_year}
                        onChange={(e) => form.setData('start_year', e.target.value)}
                        required
                        className={cn(inputClass, 'mt-auto')}
                    />
                    <FieldError message={errors.start_year} />
                </label>
                <label className={fieldLabel}>
                    {t('coach_career.to')}
                    <input
                        type="number"
                        inputMode="numeric"
                        min={Number(form.data.start_year) || options.minYear}
                        max={options.maxYear}
                        value={form.data.is_current ? '' : form.data.end_year}
                        onChange={(e) => form.setData('end_year', e.target.value)}
                        disabled={form.data.is_current}
                        className={cn(inputClass, 'mt-auto disabled:opacity-60')}
                    />
                    <FieldError message={errors.end_year} />
                </label>
                <label className="col-span-2 flex items-start gap-2 text-sm">
                    <input
                        type="checkbox"
                        checked={form.data.is_current}
                        onChange={(e) => form.setData('is_current', e.target.checked)}
                        className="mt-0.5 size-4"
                    />
                    <span>{t('coach_career.current')}</span>
                </label>
                <label className={cn(fieldLabel, 'col-span-2')}>
                    {t('coach_career.role')}
                    <select value={form.data.role} onChange={(e) => form.setData('role', e.target.value)} className={inputClass}>
                        {options.roles.map((r) => (
                            <option key={r} value={r}>
                                {label.position(r)}
                            </option>
                        ))}
                    </select>
                    <FieldError message={errors.role} />
                </label>
                <label className={cn(fieldLabel, 'col-span-2')}>
                    {t('coach_career.club')}
                    <input
                        value={form.data.club_name}
                        onChange={(e) => form.setData('club_name', e.target.value)}
                        maxLength={options.maxClub}
                        required
                        dir="auto"
                        className={inputClass}
                    />
                    <FieldError message={errors.club_name} />
                </label>
                <label className={cn(fieldLabel, !youth && 'col-span-2')}>
                    {t('coach_career.team')}
                    <select
                        value={form.data.team_category}
                        onChange={(e) => form.setData('team_category', e.target.value)}
                        required
                        className={inputClass}
                    >
                        <option value="">{t('passport.edit.choose')}</option>
                        {options.teamCategories.map((c) => (
                            <option key={c} value={c}>
                                {t(`coach_team_categories.${c}`)}
                            </option>
                        ))}
                    </select>
                    <FieldError message={errors.team_category} />
                </label>
                {youth && (
                    <label className={fieldLabel}>
                        {t('coach_career.age_group')}
                        <select
                            value={form.data.age_group}
                            onChange={(e) => form.setData('age_group', e.target.value)}
                            required
                            className={inputClass}
                        >
                            <option value="">{t('passport.edit.choose')}</option>
                            {options.ageGroups.map((a) => (
                                <option key={a} value={a}>
                                    {a}
                                </option>
                            ))}
                        </select>
                        <FieldError message={errors.age_group} />
                    </label>
                )}
                <label className={fieldLabel}>
                    {t('coach_career.country')}
                    <select
                        value={form.data.country}
                        onChange={(e) => form.setData('country', e.target.value)}
                        required
                        className={cn(inputClass, 'mt-auto')}
                    >
                        <option value="">{t('passport.edit.choose')}</option>
                        <CountryOptions options={options} />
                    </select>
                    <FieldError message={errors.country} />
                </label>
                <label className={fieldLabel}>
                    {t('coach_career.level')}
                    <select value={form.data.level} onChange={(e) => form.setData('level', e.target.value)} className={cn(inputClass, 'mt-auto')}>
                        <option value="">{t('coach_career.level_none')}</option>
                        {options.levels.map((l) => (
                            <option key={l} value={l}>
                                {label.level(l)}
                            </option>
                        ))}
                    </select>
                    <FieldError message={errors.level} />
                </label>
            </div>
            <label className={cn(fieldLabel, 'mt-3')}>
                {t('coach_career.achievements')}
                <input
                    value={form.data.achievements}
                    onChange={(e) => form.setData('achievements', e.target.value)}
                    maxLength={options.maxAchievements}
                    placeholder={t('coach_career.achievements_placeholder')}
                    dir="auto"
                    className={inputClass}
                />
                <FieldError message={errors.achievements} />
            </label>
            {entry && entry.verification !== 'declared' && <p className="text-mute mt-3 text-[13px]">{t('career.edit_resets')}</p>}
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
