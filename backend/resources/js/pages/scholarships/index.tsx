import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { FieldError, inputClass } from '@/components/passport/fields';
import { openAuthDialog } from '@/components/site/account-menu';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { ageRangeVariant } from '@/lib/age-range';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { pagePath } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { X } from 'lucide-react';
import { FormEvent, useMemo, useState } from 'react';

type Mode = 'guest' | 'player' | 'other';

interface Scholarship {
    id: number;
    institution: string;
    initials: string;
    club: string | null;
    country: string;
    level: string;
    funding: string;
    deadline: string;
    age_min: number | null;
    age_max: number | null;
    tracked: boolean;
    /** Why "Track" is refused for this player (scholarships.errors.*), null when allowed. */
    block: string | null;
}

interface TrackedApplication {
    id: number;
    scholarship_id: number | null;
    institution: string;
    /** A level code (scholarship_levels) or the text the player typed. */
    level: string | null;
    deadline: string | null;
    days_left: number | null;
    status: string;
}

interface Props {
    stats: { open_offers: number; countries_covered: number; new_today: number };
    mode: Mode;
    scholarships: Scholarship[];
    /** The list holds the prototype's demo universities. */
    demo: boolean;
    applications: TrackedApplication[];
    /** Why adding a line by hand is refused (players), null when allowed. */
    block: string | null;
    options: { statuses: string[]; today: string; maxInstitution: number; maxLevel: number };
}

const panel = 'rounded-[14px] border border-line bg-surface p-[18px]';
const linkBtn = 'text-pitch-2 dark:text-sun min-h-10 text-sm font-semibold underline underline-offset-2';
const STEPS = ['level', 'eligibility', 'documents', 'english', 'coaches'] as const;

function useDate() {
    const { intl } = useLocale();
    return useMemo(() => {
        const f = new Intl.DateTimeFormat(intl, { day: 'numeric', month: 'short', year: 'numeric' });
        return (d: string | null | undefined) => (d ? f.format(new Date(`${d}T12:00:00`)) : '');
    }, [intl]);
}

/** Level code → "NCAA D2"; a level the player typed is shown as typed. */
function useLevel() {
    const t = useT();
    return (level: string | null) => {
        if (!level) return '';
        const key = `scholarships.levels.${level}`;
        const text = t(key);
        return text === key ? level : text;
    };
}

export default function Scholarships(props: Props) {
    const { stats, mode, scholarships, demo, applications, block, options } = props;
    const t = useT();
    const { number } = useLocale();
    const date = useDate();
    const labels = useLabels();
    const level = useLevel();
    // Error shown under one scholarship row after "Track" (rule refused, client- or server-side).
    const [rowError, setRowError] = useState<{ id: number; message: string } | null>(null);
    const [busyId, setBusyId] = useState<number | null>(null);

    const track = (s: Scholarship) => {
        setRowError(null);
        if (mode === 'guest') {
            openAuthDialog('signin');
            return;
        }
        if (s.block) {
            setRowError({ id: s.id, message: s.block });
            return;
        }
        setBusyId(s.id);
        router.post(
            route('scholarships.track', s.id),
            {},
            {
                preserveScroll: true,
                onError: (e) =>
                    setRowError({
                        id: s.id,
                        message: (e.scholarship ?? Object.values(e)[0] ?? 'scholarships.errors.scholarship_closed').replace(
                            'scholarships.errors.',
                            '',
                        ),
                    }),
                onFinish: () => setBusyId(null),
            },
        );
    };

    return (
        <SiteLayout
            hero={
                <SiteHero
                    title={t('pages.scholarships.title')}
                    subtitle={t('pages.scholarships.subtitle')}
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
            <Head title={t('nav.scholarships')} />

            <ol className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                {STEPS.map((step, i) => (
                    <li key={step} className={cn(panel, 'flex gap-3 p-[14px] lg:block lg:p-[18px]')}>
                        <span
                            aria-hidden
                            className="bg-pitch flex size-9 flex-none items-center justify-center rounded-full text-[15px] font-bold text-white"
                        >
                            {number(i + 1)}
                        </span>
                        <div className="min-w-0">
                            <h2 className="font-sans text-base leading-snug font-bold lg:mt-3">{t(`scholarships.steps.${step}.title`)}</h2>
                            <p className="text-mute mt-1 text-sm">{t(`scholarships.steps.${step}.text`)}</p>
                        </div>
                    </li>
                ))}
            </ol>

            <div className="mt-4 grid gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,400px)]">
                <section className={cn(panel, 'self-start')}>
                    <h2 className="text-[24px]">{t('scholarships.open_title')}</h2>
                    {scholarships.length === 0 ? (
                        <p className="text-mute mt-2">{t('scholarships.empty')}</p>
                    ) : (
                        <ul className="mt-1">
                            {scholarships.map((s) => {
                                const variant = ageRangeVariant(s.age_min, s.age_max);
                                const ages = variant
                                    ? t({ between: 'virtual_trials.ages', from: 'opportunities.ages_from', to: 'opportunities.ages_to' }[variant], {
                                          min: s.age_min ?? '',
                                          max: s.age_max ?? '',
                                      })
                                    : null;
                                const meta = [
                                    labels.country(s.country),
                                    level(s.level),
                                    t(`scholarships.funding.${s.funding}`),
                                    ages,
                                    t('scholarships.by', { date: date(s.deadline) }),
                                ].filter(Boolean);
                                const err = rowError?.id === s.id ? rowError.message : null;
                                return (
                                    <li key={s.id} className="border-line border-b py-3 last:border-b-0">
                                        <div className="flex items-center gap-3">
                                            <span
                                                aria-hidden
                                                className="bg-sun flex size-10 flex-none items-center justify-center rounded-full text-sm font-bold text-[#2b2000]"
                                            >
                                                {s.initials}
                                            </span>
                                            <div className="min-w-0 flex-1">
                                                <p className="font-semibold" dir="auto">
                                                    {s.institution}
                                                </p>
                                                <p className="text-mute text-sm">{meta.join(' · ')}</p>
                                                {s.club && (
                                                    <p className="text-mute text-sm" dir="auto">
                                                        {t('scholarships.posted_by', { club: s.club })}
                                                    </p>
                                                )}
                                            </div>
                                            <button
                                                type="button"
                                                onClick={() => track(s)}
                                                disabled={s.tracked || mode === 'other' || busyId === s.id}
                                                aria-label={`${s.tracked ? t('scholarships.tracked') : t('scholarships.track')}: ${s.institution}`}
                                                className={cn(btnGhost, 'flex-none')}
                                            >
                                                {s.tracked ? t('scholarships.tracked') : t('scholarships.track')}
                                            </button>
                                        </div>
                                        {err && <BlockNote reason={err} scholarship={s} />}
                                    </li>
                                );
                            })}
                        </ul>
                    )}
                    {demo && <p className="text-mute mt-3 text-[13px]">{t('scholarships.demo_note')}</p>}
                </section>

                <aside className={cn(panel, 'self-start')}>
                    <h2 className="text-[24px]">{t('scholarships.my_title')}</h2>
                    {mode === 'guest' && (
                        <>
                            <p className="text-mute mt-2">{t('scholarships.guest')}</p>
                            <button type="button" onClick={() => openAuthDialog('signin')} className={cn(btnPitch, 'mt-3 w-full')}>
                                {t('opportunities.card.sign_in')}
                            </button>
                        </>
                    )}
                    {mode === 'other' && <p className="text-mute mt-2">{t('scholarships.other')}</p>}
                    {mode === 'player' && (
                        <>
                            {applications.length === 0 ? (
                                <p className="text-mute mt-2">{t('scholarships.none')}</p>
                            ) : (
                                <ul className="mt-1">
                                    {applications.map((a) => (
                                        <TrackedRow key={a.id} app={a} statuses={options.statuses} level={level} date={date} />
                                    ))}
                                </ul>
                            )}
                            <p className="text-mute mt-2 text-[13px]">{t('scholarships.private')}</p>
                            {/* The same reason already shown under the row the player just tried to track: show it once. */}
                            {block ? rowError?.message === block ? null : <BlockNote reason={block} /> : <AddForm options={options} />}
                        </>
                    )}
                </aside>
            </div>
        </SiteLayout>
    );
}

function TrackedRow({
    app,
    statuses,
    level,
    date,
}: {
    app: TrackedApplication;
    statuses: string[];
    level: (l: string | null) => string;
    date: (d: string | null) => string;
}) {
    const t = useT();
    const { number } = useLocale();
    const [error, setError] = useState<string | undefined>();
    const [busy, setBusy] = useState(false);
    const meta = [
        level(app.level),
        date(app.deadline),
        app.days_left === null
            ? null
            : app.days_left >= 0
              ? t('scholarships.days_left', { count: number(app.days_left) })
              : t('scholarships.deadline_passed'),
    ].filter(Boolean);

    const send = (method: 'patch' | 'delete', data: Record<string, string> = {}) => {
        setError(undefined);
        setBusy(true);
        const opts = {
            preserveScroll: true,
            onError: (e: Record<string, string>) => setError(Object.values(e)[0]),
            onFinish: () => setBusy(false),
        };
        if (method === 'patch') router.patch(route('scholarships.update', app.id), data, opts);
        else router.delete(route('scholarships.destroy', app.id), opts);
    };

    return (
        <li className="border-line border-b py-3 last:border-b-0">
            <div className="flex flex-wrap items-center gap-2">
                <div className="min-w-0 flex-1 basis-40">
                    <p className="font-semibold" dir="auto">
                        {app.institution}
                    </p>
                    <p className="text-mute text-sm">{meta.join(' · ')}</p>
                </div>
                <div className="flex flex-none items-center gap-1">
                    <select
                        value={app.status}
                        disabled={busy}
                        onChange={(e) => send('patch', { status: e.target.value })}
                        aria-label={`${t('scholarships.status')}: ${app.institution}`}
                        className="border-line bg-surface text-ink min-h-10 max-w-full rounded-[8px] border px-2 py-1.5 text-sm"
                    >
                        {statuses.map((s) => (
                            <option key={s} value={s}>
                                {t(`scholarships.statuses.${s}`)}
                            </option>
                        ))}
                    </select>
                    <button
                        type="button"
                        disabled={busy}
                        onClick={() => send('delete')}
                        aria-label={t('scholarships.remove', { name: app.institution })}
                        title={t('scholarships.remove', { name: app.institution })}
                        className="text-mute hover:text-alert flex size-10 items-center justify-center rounded-[8px] disabled:opacity-60"
                    >
                        <X className="size-4" aria-hidden />
                    </button>
                </div>
            </div>
            <FieldError message={error} />
        </li>
    );
}

function AddForm({ options }: { options: Props['options'] }) {
    const t = useT();
    const form = useForm({ institution: '', level: '', deadline: '' });
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('scholarships.store'), { preserveScroll: true, onSuccess: () => form.reset() });
    };
    const errors = form.errors as Record<string, string | undefined>;

    return (
        <form onSubmit={submit} className="mt-4 flex flex-col gap-3" noValidate>
            <label className="flex flex-col gap-1 text-sm font-semibold">
                {t('scholarships.form.institution')}
                <input
                    className={inputClass}
                    value={form.data.institution}
                    onChange={(e) => form.setData('institution', e.target.value)}
                    maxLength={options.maxInstitution}
                    required
                    dir="auto"
                    aria-invalid={!!errors.institution}
                />
                <FieldError message={errors.institution} />
            </label>
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                <label className="flex flex-col gap-1 text-sm font-semibold">
                    {t('scholarships.form.level')}
                    <input
                        className={inputClass}
                        value={form.data.level}
                        onChange={(e) => form.setData('level', e.target.value)}
                        maxLength={options.maxLevel}
                        placeholder={t('scholarships.form.level_placeholder')}
                        dir="auto"
                        aria-invalid={!!errors.level}
                    />
                    <FieldError message={errors.level} />
                </label>
                <label className="flex flex-col gap-1 text-sm font-semibold">
                    {t('scholarships.form.deadline')}
                    <input
                        type="date"
                        className={inputClass}
                        value={form.data.deadline}
                        onChange={(e) => form.setData('deadline', e.target.value)}
                        required
                        aria-invalid={!!errors.deadline}
                    />
                    <FieldError message={errors.deadline} />
                </label>
            </div>
            <FieldError message={errors.scholarship} />
            <button type="submit" disabled={form.processing} className={cn(btnPitch, 'w-full')}>
                {t('scholarships.form.add')}
            </button>
        </form>
    );
}

/** Why the player cannot track (scholarships.errors.<reason>), with a link to the passport when it helps. */
function BlockNote({ reason, scholarship }: { reason: string; scholarship?: Scholarship }) {
    const t = useT();
    const toPassport = reason === 'date_of_birth_required' || reason === 'guardian_required';
    // Outside the scholarship's age range (Q16): "This scholarship is for players aged 18–23".
    const variant = reason === 'age_out_of_range' && scholarship ? ageRangeVariant(scholarship.age_min, scholarship.age_max) : null;
    return (
        <p role="note" className="bg-sun/40 mt-3 rounded-[10px] p-3 text-sm">
            {variant
                ? t(`scholarships.errors.age_${variant}`, { min: scholarship?.age_min ?? '', max: scholarship?.age_max ?? '' })
                : t(`scholarships.errors.${reason}`)}{' '}
            {toPassport && (
                <Link href={`${pagePath('passport')}${reason === 'date_of_birth_required' ? '?edit=1' : '?guardian=1'}`} className={linkBtn}>
                    {t('nav.passport')}
                </Link>
            )}
        </p>
    );
}
