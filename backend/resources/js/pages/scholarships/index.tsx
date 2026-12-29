import { DirectoryDialog } from '@/components/network/directory';
import { chip } from '@/components/news/article-meta';
import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { FieldError, inputClass } from '@/components/passport/fields';
import { openAuthDialog } from '@/components/site/account-menu';
import { MessageButton } from '@/components/site/message-button';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { ageRangeVariant } from '@/lib/age-range';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { pagePath } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { shortDate } from '@shared/i18n';
import { checkMessage, type OfferCheckFlag } from '@shared/offerChecker';
import { MessageCircle, X } from 'lucide-react';
import { FormEvent, useCallback, useMemo, useState } from 'react';

type Mode = 'guest' | 'player' | 'club' | 'other';

interface Scholarship {
    id: number;
    institution: string;
    initials: string;
    /** The club or academy that posted it, null when Contactfoot lists it. */
    club: string | null;
    country: string;
    level: string;
    funding: string;
    deadline: string;
    age_min: number | null;
    age_max: number | null;
    /** Demo row ("Example" tag). */
    is_demo: boolean;
    /** Marked women's football by its club or the Contactfoot team ("Women's football" tag and filter). */
    is_womens: boolean;
    /** The Contactfoot team (an active admin) can mark or unmark this row: one Contactfoot lists. */
    can_mark: boolean;
    /** The club's own texts (null for the scholarships Contactfoot lists). */
    about: string | null;
    how_to_apply: string | null;
    tracked: boolean;
    /** This member already sent a report about it that the team has not closed yet (one open report each). */
    reported: boolean;
    /** Why "Track" is refused for this player (scholarships.errors.*), null when allowed. */
    block: string | null;
    /** "Message the club" is offered (a club's row; guests, players and coaches who are not its members). */
    message: boolean;
    /** The viewer's conversation about it in Messages, null when none yet. */
    conversation: number | null;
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
    /** Why it left the list: hidden or removed by Contactfoot after a report, closed by the club, deadline passed, or the club is no longer verified. */
    state: 'unavailable' | 'closed' | 'passed' | 'unlisted' | null;
}

/** A scholarship of the signed-in club or academy ("Our scholarships"). */
interface PostedScholarship {
    id: number;
    club_id: number;
    club: string | null;
    institution: string;
    country: string;
    level: string;
    funding: string;
    deadline: string;
    age_min: number | null;
    age_max: number | null;
    description: string | null;
    how_to_apply: string | null;
    is_demo: boolean;
    is_womens: boolean;
    /** hidden: while Contactfoot checks a report; removed: by Contactfoot (decisions.md 2026-12-29). */
    state: 'open' | 'unlisted' | 'expired' | 'closed' | 'hidden' | 'removed';
    /** How many players track it: a number only, never who. */
    trackers: number;
    closed_on: string | null;
    can_edit: boolean;
    can_close: boolean;
    can_reopen: boolean;
}

interface ClubPanelData {
    clubs: { id: number; name: string; verified: boolean }[];
    /** Why posting is refused, null when allowed. */
    block: 'suspended' | 'no_club' | 'club_not_verified' | null;
    posted: PostedScholarship[];
}

interface Options {
    statuses: string[];
    /** Reasons of the Report dialog (report_types). */
    reportTypes: string[];
    today: string;
    maxInstitution: number;
    maxLevel: number;
    /** "Deadline in N days" from this many days before the deadline. */
    remindDays: number;
    levels: { code: string; country: string | null }[];
    funding: string[];
    maxDeadline: string;
    minAge: number;
    maxAge: number;
    maxDescription: number;
    maxHowToApply: number;
}

interface Props {
    stats: { open_offers: number; countries_covered: number; new_today: number };
    mode: Mode;
    /** Opened with ?womens=1 (link from Football › Women's football): the women's football filter is on. */
    womensOnly: boolean;
    scholarships: Scholarship[];
    /** The list holds demo rows (tagged "Example"). */
    demo: boolean;
    applications: TrackedApplication[];
    /** Why adding a line by hand is refused (players), null when allowed. */
    block: string | null;
    /** Clubs and academies: "Our scholarships". */
    club: ClubPanelData | null;
    options: Options;
}

const panel = 'rounded-[14px] border border-line bg-surface p-[18px]';
const linkBtn = 'text-pitch-2 dark:text-sun min-h-10 text-sm font-semibold underline underline-offset-2';
const fieldLabel = 'flex flex-col gap-1 text-sm font-semibold';
const tag = 'inline-flex items-center rounded-full bg-mint px-2.5 py-0.5 text-[13px] font-semibold text-pitch';
const neutralTag = 'inline-flex items-center rounded-full bg-line px-2.5 py-0.5 text-[13px] font-semibold text-ink';
const removedTag = 'inline-flex items-center rounded-full bg-alert/15 px-2.5 py-0.5 text-[13px] font-semibold text-alert';
const soonTag = 'inline-flex items-center rounded-full bg-sun px-2.5 py-0.5 text-[13px] font-semibold text-[#2b2000]';
const STEPS = ['level', 'eligibility', 'documents', 'english', 'coaches'] as const;
/** Isolates a name typed by a member inside a translated sentence. */
const isolate = (text: string) => `\u2068${text}\u2069`;

/** "23 Oct", with the year when it is not this year (B121). */
function useDate() {
    const { intl } = useLocale();
    return useCallback((d: string | null | undefined) => (d ? shortDate(d, intl) : ''), [intl]);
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

/** "Ages 18–22" / "Ages 18+" / "Up to age 20", or null. */
function useAges() {
    const t = useT();
    return (min: number | null, max: number | null) => {
        const variant = ageRangeVariant(min, max);
        return variant
            ? t({ between: 'virtual_trials.ages', from: 'opportunities.ages_from', to: 'opportunities.ages_to' }[variant], {
                  min: min ?? '',
                  max: max ?? '',
              })
            : null;
    };
}

/** The checker flags that make the server refuse a club's text (Scholarship::BLOCKED_FLAGS, same order), with their reason. */
const BLOCKED_FLAGS: [OfferCheckFlag, string][] = [
    ['asks_for_money', 'asks_for_money'],
    ['guaranteed_visa', 'guarantee'],
    ['guaranteed_contract', 'guarantee'],
];

/**
 * Why the server would refuse this text (Scholarship::textBlockReason, through the shared checker that mirrors ScamSignals):
 * asks_for_money, guarantee or outside_contact, or null. Runs in the browser while the club types; nothing is sent.
 */
function textSign(text: string): string | null {
    if (!text.trim()) return null;
    const result = checkMessage(text);
    const blocked = BLOCKED_FLAGS.find(([flag]) => result.flags.includes(flag));
    if (blocked) return blocked[1];
    return result.outsideContact || result.flags.includes('private_contact') ? 'outside_contact' : null;
}

/** A line still to prepare whose deadline is today or within the reminder window (and still listed). */
function isSoon(a: TrackedApplication, remindDays: number): boolean {
    return a.state === null && a.status === 'to_prepare' && a.days_left !== null && a.days_left >= 0 && a.days_left <= remindDays;
}

export default function Scholarships(props: Props) {
    const { stats, mode, scholarships, demo, applications, block, club, options, womensOnly } = props;
    const t = useT();
    const { number } = useLocale();
    const date = useDate();
    const level = useLevel();
    // Error shown under one scholarship row after "Track" (rule refused, client- or server-side).
    const [rowError, setRowError] = useState<{ id: number; message: string } | null>(null);
    const [busyId, setBusyId] = useState<number | null>(null);
    const [reporting, setReporting] = useState<Scholarship | null>(null);
    // Guests are asked to sign in first (the route needs an account).
    const report = (s: Scholarship) => (mode === 'guest' ? openAuthDialog('signin') : setReporting(s));
    const soon = mode === 'player' ? applications.filter((a) => isSoon(a, options.remindDays)).length : 0;
    // "Women's football" filter (decisions.md 2026-12-29): shown when a listed scholarship is marked, or when opened with it.
    const [womens, setWomens] = useState(womensOnly);
    const hasWomens = scholarships.some((s) => s.is_womens);
    const shown = womens ? scholarships.filter((s) => s.is_womens) : scholarships;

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

            {soon > 0 && (
                <p role="status" className="bg-sun/40 mb-4 rounded-[12px] p-3 text-sm">
                    {t('scholarships.reminder', { count: soon })}{' '}
                    <a href="#my-applications" className={linkBtn}>
                        {t('scholarships.reminder_link')}
                    </a>
                </p>
            )}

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

            {/* grid-cols-1: below lg the column may shrink, so a long word in a club's texts wraps instead of widening the
                list and the club's panel (B232; the texts also break anywhere). */}
            <div className="mt-4 grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,400px)]">
                <section className={cn(panel, 'self-start')}>
                    <h2 className="text-[24px]">{t('scholarships.open_title')}</h2>
                    {(hasWomens || womens) && (
                        <div role="group" aria-label={t('scholarships.filter.label')} className="mt-2 flex flex-wrap gap-2">
                            {[false, true].map((on) => (
                                <button
                                    key={String(on)}
                                    type="button"
                                    aria-pressed={womens === on}
                                    onClick={() => setWomens(on)}
                                    className={cn(
                                        'min-h-10 rounded-full border px-3.5 text-sm font-semibold',
                                        womens === on ? 'border-pitch bg-pitch text-white' : 'border-line bg-surface text-ink',
                                    )}
                                >
                                    {on ? t('opportunities.tag.womens') : t('scholarships.filter.all')}
                                </button>
                            ))}
                        </div>
                    )}
                    {shown.length === 0 ? (
                        <p className="text-mute mt-2">
                            {womens && scholarships.length > 0 ? t('scholarships.filter.empty') : t('scholarships.empty')}
                        </p>
                    ) : (
                        <ul className="mt-1">
                            {shown.map((s) => (
                                <ScholarshipRow
                                    key={s.id}
                                    s={s}
                                    canTrack={mode === 'guest' || mode === 'player'}
                                    guest={mode === 'guest'}
                                    busy={busyId === s.id}
                                    onTrack={() => track(s)}
                                    onReport={() => report(s)}
                                    error={rowError?.id === s.id ? rowError.message : null}
                                />
                            ))}
                        </ul>
                    )}
                    {demo ? (
                        <p className="text-mute mt-3 text-[13px]">{t('scholarships.example_note')}</p>
                    ) : (
                        scholarships.length > 0 && <p className="text-mute mt-3 text-[13px]">{t('scholarships.check_note')}</p>
                    )}
                </section>

                {/* Clubs manage their own scholarships first: on phones their panel comes before the long list. */}
                <aside id="my-applications" className={cn(panel, 'scroll-mt-24 self-start', mode === 'club' && 'order-first lg:order-none')}>
                    {mode === 'club' && club ? (
                        <ClubPanel club={club} options={options} />
                    ) : (
                        <>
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
                                                <TrackedRow
                                                    key={a.id}
                                                    app={a}
                                                    statuses={options.statuses}
                                                    remindDays={options.remindDays}
                                                    level={level}
                                                    date={date}
                                                />
                                            ))}
                                        </ul>
                                    )}
                                    <p className="text-mute mt-2 text-[13px]">{t('scholarships.private')}</p>
                                    {/* The same reason already shown under the row the player just tried to track: show it once. */}
                                    {block ? rowError?.message === block ? null : <BlockNote reason={block} /> : <AddForm options={options} />}
                                </>
                            )}
                        </>
                    )}
                </aside>
            </div>
            <ReportDialog scholarship={reporting} reportTypes={options.reportTypes} onClose={() => setReporting(null)} />
        </SiteLayout>
    );
}

function ScholarshipRow({
    s,
    canTrack,
    guest,
    busy,
    onTrack,
    onReport,
    error,
}: {
    s: Scholarship;
    canTrack: boolean;
    guest: boolean;
    busy: boolean;
    onTrack: () => void;
    onReport: () => void;
    error: string | null;
}) {
    const t = useT();
    const date = useDate();
    const labels = useLabels();
    const level = useLevel();
    const ages = useAges();
    const [open, setOpen] = useState(false);
    const meta = [
        labels.country(s.country),
        level(s.level),
        t(`scholarships.funding.${s.funding}`),
        ages(s.age_min, s.age_max),
        t('scholarships.by', { date: date(s.deadline) }),
    ].filter(Boolean);
    const hasDetails = !!(s.about || s.how_to_apply);

    return (
        <li className="border-line border-b py-3 last:border-b-0">
            {/* A long "Track" label (Russian, German) moves the button under the text instead of squeezing it on phones. */}
            <div className="flex flex-wrap items-center gap-3">
                <span aria-hidden className="bg-sun flex size-10 flex-none items-center justify-center rounded-full text-sm font-bold text-[#2b2000]">
                    {s.initials}
                </span>
                <div className="min-w-0 flex-1 basis-40">
                    <p className="font-semibold [overflow-wrap:anywhere]" dir="auto">
                        {s.institution}
                    </p>
                    <p className="text-mute text-sm">{meta.join(' · ')}</p>
                    {s.club && <p className="text-mute text-sm [overflow-wrap:anywhere]">{t('scholarships.posted_by', { club: isolate(s.club) })}</p>}
                    {(s.club || s.is_demo || s.is_womens) && (
                        <div className="mt-1 flex flex-wrap gap-1.5">
                            {s.club && <span className={tag}>{t('scholarships.verified_club')}</span>}
                            {s.is_womens && <span className={tag}>{t('opportunities.tag.womens')}</span>}
                            {s.is_demo && <span className={chip}>{t('news.example')}</span>}
                        </div>
                    )}
                </div>
                <button
                    type="button"
                    onClick={onTrack}
                    disabled={s.tracked || !canTrack || busy}
                    aria-label={`${s.tracked ? t('scholarships.tracked') : t('scholarships.track')}: ${s.institution}`}
                    className={cn(btnGhost, 'ms-auto flex-none')}
                >
                    {s.tracked ? t('scholarships.tracked') : t('scholarships.track')}
                </button>
            </div>
            <div className="ms-[52px] mt-1 flex flex-wrap items-center gap-x-4">
                {hasDetails && (
                    <button type="button" onClick={() => setOpen((v) => !v)} aria-expanded={open} className={linkBtn}>
                        {open ? t('scholarships.hide_details') : t('scholarships.details')}
                    </button>
                )}
                {/* Message the club that posted it (messages.scholarship): one conversation per member and scholarship, in
                    Messages, under the Messages rules; guests sign in first. */}
                {s.message &&
                    (guest ? (
                        <button
                            type="button"
                            onClick={() => openAuthDialog('signin')}
                            className="text-pitch-2 dark:text-sun inline-flex min-h-10 items-center gap-1.5 text-sm font-semibold underline underline-offset-2"
                        >
                            <MessageCircle className="size-4" aria-hidden />
                            {t('messages.start.club')}
                        </button>
                    ) : (
                        <MessageButton
                            url={route('messages.scholarship', s.id)}
                            label={s.conversation ? t('scholarships.message.open') : t('messages.start.club')}
                        />
                    ))}
                {/* One open report per member: once sent, the button says so until the team closed it. */}
                <button
                    type="button"
                    onClick={onReport}
                    disabled={s.reported}
                    aria-label={`${s.reported ? t('scholarships.report.reported') : t('opportunities.report.button')}: ${s.institution}`}
                    className="text-mute min-h-10 text-sm underline underline-offset-2 disabled:no-underline"
                >
                    {s.reported ? t('scholarships.report.reported') : t('opportunities.report.button')}
                </button>
                {s.can_mark && <TeamMark s={s} />}
            </div>
            {hasDetails && open && (
                <div className="bg-soft mt-1 rounded-[10px] p-3 text-sm">
                    {s.about && (
                        <>
                            <h3 className="font-sans text-sm font-bold">{t('scholarships.about')}</h3>
                            <p className="mt-0.5 [overflow-wrap:anywhere] whitespace-pre-line" dir="auto">
                                {s.about}
                            </p>
                        </>
                    )}
                    {s.how_to_apply && (
                        <>
                            <h3 className={cn('font-sans text-sm font-bold', s.about && 'mt-2')}>{t('scholarships.how_to_apply')}</h3>
                            <p className="mt-0.5 [overflow-wrap:anywhere] whitespace-pre-line" dir="auto">
                                {s.how_to_apply}
                            </p>
                        </>
                    )}
                    {s.club && (
                        <p className="text-mute mt-2 text-[13px]">
                            {t('scholarships.club_note')}{' '}
                            <Link href={pagePath('protect')} className={linkBtn}>
                                {t('nav.protect')}
                            </Link>
                        </p>
                    )}
                </div>
            )}
            {error && <BlockNote reason={error} scholarship={s} />}
        </li>
    );
}

/** The Contactfoot team marks one of its own scholarships as women's football, or takes the mark off (active admins). */
function TeamMark({ s }: { s: Scholarship }) {
    const t = useT();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | undefined>();
    const label = s.is_womens ? t('scholarships.team.unmark') : t('scholarships.team.mark');

    return (
        <>
            <button
                type="button"
                disabled={busy}
                aria-label={`${label}: ${s.institution}`}
                onClick={() => {
                    setError(undefined);
                    setBusy(true);
                    router.post(
                        route('scholarships.womens', s.id),
                        { is_womens: !s.is_womens },
                        { preserveScroll: true, onError: (e) => setError(Object.values(e)[0]), onFinish: () => setBusy(false) },
                    );
                }}
                className={linkBtn}
            >
                {label}
            </button>
            <FieldError message={error} />
        </>
    );
}

/** Report a scholarship: same form as reporting an offer or a trial day (reason, details, anonymous). */
function ReportDialog({ scholarship, reportTypes, onClose }: { scholarship: Scholarship | null; reportTypes: string[]; onClose: () => void }) {
    const t = useT();
    return (
        <DirectoryDialog open={scholarship !== null} onClose={onClose} title={t('scholarships.report.title')}>
            {scholarship && <ReportForm key={scholarship.id} scholarship={scholarship} reportTypes={reportTypes} onClose={onClose} />}
        </DirectoryDialog>
    );
}

function ReportForm({ scholarship: s, reportTypes, onClose }: { scholarship: Scholarship; reportTypes: string[]; onClose: () => void }) {
    const t = useT();
    const [sent, setSent] = useState(false);
    const form = useForm({ type: '', anonymous: false as boolean, description: '' });
    const errors = form.errors as Record<string, string | undefined>;
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('scholarships.report', s.id), { preserveScroll: true, onSuccess: () => setSent(true) });
    };

    if (sent) {
        return (
            <>
                <p className="mt-4" role="status">
                    {t('scholarships.report.thanks')}
                </p>
                <div className="mt-5 flex justify-end">
                    <button type="button" onClick={onClose} className={btnPitch}>
                        {t('opportunities.close')}
                    </button>
                </div>
            </>
        );
    }

    return (
        <form onSubmit={submit} noValidate>
            <p className="text-mute mt-1 text-sm [overflow-wrap:anywhere]" dir="auto">
                {[s.institution, s.club].filter(Boolean).join(' · ')}
            </p>
            <label className={cn(fieldLabel, 'mt-4')}>
                {t('opportunities.report.reason')}
                <select value={form.data.type} onChange={(e) => form.setData('type', e.target.value)} className={inputClass} required>
                    <option value="" disabled>
                        {t('reports.choose_reason')}
                    </option>
                    {reportTypes.map((type) => (
                        <option key={type} value={type}>
                            {t(`report_types.${type}`)}
                        </option>
                    ))}
                </select>
                <FieldError message={errors.type} />
            </label>
            <label className={cn(fieldLabel, 'mt-3')}>
                {t('opportunities.report.details')}
                <textarea
                    value={form.data.description}
                    onChange={(e) => form.setData('description', e.target.value)}
                    rows={3}
                    maxLength={1000}
                    className={inputClass}
                />
                <FieldError message={errors.description} />
            </label>
            <label className="mt-3 flex items-center gap-2 text-sm font-semibold">
                <input
                    type="checkbox"
                    className="size-5"
                    checked={form.data.anonymous}
                    onChange={(e) => form.setData('anonymous', e.target.checked)}
                />
                {t('opportunities.report.anonymous')}
            </label>
            <FieldError message={errors.report} />
            <div className="mt-5 flex flex-wrap justify-end gap-2.5">
                <button type="button" onClick={onClose} className={btnGhost}>
                    {t('opportunities.apply_dialog.cancel')}
                </button>
                <button type="submit" disabled={form.processing || !form.data.type} className={btnPitch}>
                    {t('opportunities.report.send')}
                </button>
            </div>
        </form>
    );
}

function TrackedRow({
    app,
    statuses,
    remindDays,
    level,
    date,
}: {
    app: TrackedApplication;
    statuses: string[];
    remindDays: number;
    level: (l: string | null) => string;
    date: (d: string | null) => string;
}) {
    const t = useT();
    const { number } = useLocale();
    const [error, setError] = useState<string | undefined>();
    const [busy, setBusy] = useState(false);
    // Why it left the list, shown as a tag instead of the days left.
    const stateText = {
        unavailable: t('scholarships.unavailable'),
        closed: t('scholarships.closed_by_club'),
        passed: t('scholarships.deadline_passed'),
        unlisted: t('scholarships.unlisted'),
    };
    const days = app.days_left;
    const deadlineText =
        app.state !== null || days === null || days < 0
            ? null
            : days === 0
              ? t('scholarships.deadline_today')
              : days <= remindDays
                ? t('scholarships.deadline_soon', { count: days })
                : t('scholarships.days_left', { count: number(days) });
    // Near the deadline and still to prepare: the reminder tag.
    const soon = isSoon(app, remindDays);
    const meta = [level(app.level), date(app.deadline), soon ? null : deadlineText].filter(Boolean);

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
                    <p className="font-semibold [overflow-wrap:anywhere]" dir="auto">
                        {app.institution}
                    </p>
                    <p className="text-mute text-sm">{meta.join(' · ')}</p>
                    {(app.state || soon) && (
                        <p className="mt-1">
                            <span className={app.state ? neutralTag : soonTag}>{app.state ? stateText[app.state] : deadlineText}</span>
                        </p>
                    )}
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

function AddForm({ options }: { options: Options }) {
    const t = useT();
    const form = useForm({ institution: '', level: '', deadline: '' });
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('scholarships.store'), { preserveScroll: true, onSuccess: () => form.reset() });
    };
    const errors = form.errors as Record<string, string | undefined>;

    return (
        <form onSubmit={submit} className="mt-4 flex flex-col gap-3" noValidate>
            <label className={fieldLabel}>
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
                <label className={fieldLabel}>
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
                <label className={fieldLabel}>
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

// ---- Clubs and academies: "Our scholarships" ---------------------------------

function ClubPanel({ club, options }: { club: ClubPanelData; options: Options }) {
    const t = useT();
    // The form: a new scholarship, or the one being edited (shown in place of its row).
    const [editing, setEditing] = useState<PostedScholarship | 'new' | null>(null);
    const verified = club.clubs.filter((c) => c.verified);

    return (
        <>
            <h2 className="text-[24px]">{t('scholarships.club.title')}</h2>
            <p className="text-mute mt-1 text-sm">{t('scholarships.club.intro')}</p>
            {club.block && (
                <p role="note" className="bg-sun/40 mt-3 rounded-[10px] p-3 text-sm">
                    {club.block === 'suspended'
                        ? t('scholarships.errors.suspended')
                        : club.block === 'no_club'
                          ? t('club_offers.no_club')
                          : t('scholarships.club.not_verified')}{' '}
                    {club.block === 'club_not_verified' && (
                        <Link href={pagePath('club_offers')} className={linkBtn}>
                            {t('nav.club_offers')}
                        </Link>
                    )}
                </p>
            )}
            {club.posted.length === 0 ? (
                club.block === null && <p className="text-mute mt-3">{t('scholarships.club.none')}</p>
            ) : (
                <>
                    <ul className="mt-2">
                        {club.posted.map((s) =>
                            editing !== null && editing !== 'new' && editing.id === s.id ? (
                                <li key={s.id} className="border-line border-b py-3 last:border-b-0">
                                    <ClubForm clubs={verified} options={options} editing={s} onDone={() => setEditing(null)} />
                                </li>
                            ) : (
                                <PostedRow key={s.id} s={s} showClub={club.clubs.length > 1} today={options.today} onEdit={() => setEditing(s)} />
                            ),
                        )}
                    </ul>
                    <p className="text-mute mt-2 text-[13px]">{t('scholarships.club.private_count')}</p>
                </>
            )}
            {club.block === null &&
                (editing === 'new' ? (
                    <div className="border-line mt-3 border-t pt-3">
                        <ClubForm clubs={verified} options={options} editing={null} onDone={() => setEditing(null)} />
                    </div>
                ) : (
                    <button type="button" onClick={() => setEditing('new')} className={cn(btnPitch, 'mt-4 w-full')}>
                        {t('scholarships.club.new')}
                    </button>
                ))}
        </>
    );
}

function PostedRow({ s, showClub, today, onEdit }: { s: PostedScholarship; showClub: boolean; today: string; onEdit: () => void }) {
    const t = useT();
    const date = useDate();
    const level = useLevel();
    const ages = useAges();
    const [error, setError] = useState<string | undefined>();
    const [busy, setBusy] = useState(false);
    const meta = [
        level(s.level),
        t(`scholarships.funding.${s.funding}`),
        ages(s.age_min, s.age_max),
        t('scholarships.by', { date: date(s.deadline) }),
    ].filter(Boolean);
    const passed = s.deadline < today;

    const act = (action: 'close' | 'reopen') => {
        if (action === 'close' && !window.confirm(t('scholarships.club.close_confirm'))) return;
        setError(undefined);
        setBusy(true);
        router.post(
            route(action === 'close' ? 'scholarships.posted.close' : 'scholarships.posted.reopen', s.id),
            {},
            {
                preserveScroll: true,
                onError: (e) => setError(Object.values(e)[0]),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <li className="border-line border-b py-3 last:border-b-0">
            <p className="font-semibold [overflow-wrap:anywhere]" dir="auto">
                {s.institution}
            </p>
            {showClub && s.club && (
                <p className="text-mute text-sm [overflow-wrap:anywhere]" dir="auto">
                    {s.club}
                </p>
            )}
            <p className="text-mute text-sm">{meta.join(' · ')}</p>
            <div className="mt-1.5 flex flex-wrap gap-1.5">
                <span
                    className={
                        s.state === 'open'
                            ? tag
                            : s.state === 'unlisted' || s.state === 'hidden'
                              ? soonTag
                              : s.state === 'removed'
                                ? removedTag
                                : neutralTag
                    }
                >
                    {t(`scholarships.club.states.${s.state}`)}
                </span>
                {s.is_womens && <span className={tag}>{t('opportunities.tag.womens')}</span>}
                {s.is_demo && <span className={chip}>{t('news.example')}</span>}
            </div>
            <p className="mt-1.5 text-sm">
                {s.trackers > 0 ? t('scholarships.club.tracked', { count: s.trackers }) : t('scholarships.club.not_tracked')}
            </p>
            {s.closed_on && <p className="text-mute text-sm">{t('scholarships.club.closed_on', { date: date(s.closed_on) })}</p>}
            {s.state === 'hidden' && <p className="text-mute text-[13px]">{t('scholarships.club.hidden_note')}</p>}
            {s.can_edit && passed && (
                <p className="text-mute text-[13px]">
                    {s.state === 'closed' ? t('scholarships.club.new_deadline_closed') : t('scholarships.club.new_deadline')}
                </p>
            )}
            {(s.can_edit || s.can_close || s.can_reopen) && (
                <div className="mt-2 flex flex-wrap gap-2">
                    {s.can_edit && (
                        <button
                            type="button"
                            onClick={onEdit}
                            disabled={busy}
                            aria-label={`${t('scholarships.club.edit')}: ${s.institution}`}
                            className={btnGhost}
                        >
                            {t('scholarships.club.edit')}
                        </button>
                    )}
                    {s.can_close && (
                        <button
                            type="button"
                            onClick={() => act('close')}
                            disabled={busy}
                            aria-label={`${t('scholarships.club.close')}: ${s.institution}`}
                            className={btnGhost}
                        >
                            {t('scholarships.club.close')}
                        </button>
                    )}
                    {s.can_reopen && (
                        <button
                            type="button"
                            onClick={() => act('reopen')}
                            disabled={busy}
                            aria-label={`${t('scholarships.club.reopen')}: ${s.institution}`}
                            className={btnPitch}
                        >
                            {t('scholarships.club.reopen')}
                        </button>
                    )}
                </div>
            )}
            <FieldError message={error} />
        </li>
    );
}

/** Post a scholarship (editing null) or edit one: verified clubs only; texts checked on the server. */
function ClubForm({
    clubs,
    options,
    editing,
    onDone,
}: {
    clubs: { id: number; name: string }[];
    options: Options;
    editing: PostedScholarship | null;
    onDone: () => void;
}) {
    const t = useT();
    const labels = useLabels();
    const level = useLevel();
    const form = useForm({
        club_id: String(editing?.club_id ?? clubs[0]?.id ?? ''),
        institution: editing?.institution ?? '',
        level: editing?.level ?? '',
        funding: editing?.funding ?? '',
        deadline: editing?.deadline ?? '',
        age_min: editing?.age_min?.toString() ?? '',
        age_max: editing?.age_max?.toString() ?? '',
        description: editing?.description ?? '',
        how_to_apply: editing?.how_to_apply ?? '',
        is_womens: editing?.is_womens ?? false,
        free_declared: false as boolean,
    });
    const errors = form.errors as Record<string, string | undefined>;
    // Live checker (decisions.md 2026-12-29): the signs the server refuses, shown under each text while the club types.
    const signs = useMemo(
        () => ({
            institution: textSign(form.data.institution),
            description: textSign(form.data.description),
            how_to_apply: textSign(form.data.how_to_apply),
        }),
        [form.data.institution, form.data.description, form.data.how_to_apply],
    );
    type TextField = keyof typeof signs;
    // Typing in a text drops the server's old error for it: the live sign (or nothing) takes its place.
    const setText = (field: TextField, value: string) => {
        form.setData(field, value);
        if (errors[field]) form.clearErrors(field);
    };
    // The server's error for the field, else the live sign.
    const textError = (field: TextField) => (errors[field] ? <FieldError message={errors[field]} /> : <LiveSign reason={signs[field]} />);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({
            ...d,
            club_id: d.club_id === '' ? null : Number(d.club_id),
            age_min: d.age_min === '' ? null : Number(d.age_min),
            age_max: d.age_max === '' ? null : Number(d.age_max),
        }));
        const opts = { preserveScroll: true, onSuccess: onDone };
        if (editing) form.put(route('scholarships.posted.update', editing.id), opts);
        else form.post(route('scholarships.posted.store'), opts);
    };

    return (
        <form onSubmit={submit} noValidate className="grid grid-cols-1 gap-3 sm:grid-cols-2">
            <h3 className="text-[20px] sm:col-span-2">{editing ? t('scholarships.club.edit_title') : t('scholarships.club.new')}</h3>
            {!editing && clubs.length > 1 && (
                <label className={cn(fieldLabel, 'sm:col-span-2')}>
                    {t('scholarships.form.club')}
                    <select value={form.data.club_id} onChange={(e) => form.setData('club_id', e.target.value)} className={inputClass}>
                        {clubs.map((c) => (
                            <option key={c.id} value={c.id}>
                                {c.name}
                            </option>
                        ))}
                    </select>
                    <FieldError message={errors.club_id} />
                </label>
            )}
            <label className={cn(fieldLabel, 'sm:col-span-2')}>
                {t('scholarships.form.institution')}
                <input
                    className={inputClass}
                    value={form.data.institution}
                    onChange={(e) => setText('institution', e.target.value)}
                    maxLength={options.maxInstitution}
                    required
                    dir="auto"
                    aria-invalid={!!errors.institution}
                />
                {textError('institution')}
            </label>
            <label className={fieldLabel}>
                {t('scholarships.form.level')}
                <select
                    value={form.data.level}
                    onChange={(e) => form.setData('level', e.target.value)}
                    className={inputClass}
                    required
                    aria-invalid={!!errors.level}
                >
                    <option value="" disabled>
                        {t('scholarships.form.choose')}
                    </option>
                    {options.levels.map((l) => (
                        <option key={l.code} value={l.code}>
                            {[level(l.code), l.country ? labels.country(l.country) : null].filter(Boolean).join(' · ')}
                        </option>
                    ))}
                </select>
                <FieldError message={errors.level} />
            </label>
            <label className={fieldLabel}>
                {t('scholarships.form.funding')}
                <select
                    value={form.data.funding}
                    onChange={(e) => form.setData('funding', e.target.value)}
                    className={inputClass}
                    required
                    aria-invalid={!!errors.funding}
                >
                    <option value="" disabled>
                        {t('scholarships.form.choose')}
                    </option>
                    {options.funding.map((f) => (
                        <option key={f} value={f}>
                            {t(`scholarships.funding.${f}`)}
                        </option>
                    ))}
                </select>
                <FieldError message={errors.funding} />
            </label>
            <label className={cn(fieldLabel, 'sm:col-span-2')}>
                {t('scholarships.form.deadline')}
                <input
                    type="date"
                    className={inputClass}
                    value={form.data.deadline}
                    min={options.today}
                    max={options.maxDeadline}
                    onChange={(e) => form.setData('deadline', e.target.value)}
                    required
                    aria-invalid={!!errors.deadline}
                />
                <FieldError message={errors.deadline} />
            </label>
            <div className="grid grid-cols-2 gap-3 sm:col-span-2">
                <label className={fieldLabel}>
                    {t('scholarships.form.age_min')}
                    <input
                        type="number"
                        inputMode="numeric"
                        min={options.minAge}
                        max={options.maxAge}
                        value={form.data.age_min}
                        onChange={(e) => form.setData('age_min', e.target.value)}
                        className={inputClass}
                        aria-invalid={!!errors.age_min}
                    />
                </label>
                <label className={fieldLabel}>
                    {t('scholarships.form.age_max')}
                    <input
                        type="number"
                        inputMode="numeric"
                        min={options.minAge}
                        max={options.maxAge}
                        value={form.data.age_max}
                        onChange={(e) => form.setData('age_max', e.target.value)}
                        className={inputClass}
                        aria-invalid={!!errors.age_max}
                    />
                </label>
                <p className="text-mute col-span-2 text-[13px]">{t('scholarships.form.ages_hint', { min: options.minAge, max: options.maxAge })}</p>
                <div className="col-span-2">
                    <FieldError message={errors.age_min ?? errors.age_max} />
                </div>
            </div>
            <label className={cn(fieldLabel, 'sm:col-span-2')}>
                {t('scholarships.about')}
                <textarea
                    value={form.data.description}
                    onChange={(e) => setText('description', e.target.value)}
                    rows={3}
                    maxLength={options.maxDescription}
                    className={inputClass}
                    dir="auto"
                    aria-invalid={!!errors.description}
                />
                <span className="text-mute text-[13px] font-normal">{t('scholarships.form.description_hint')}</span>
                {textError('description')}
            </label>
            <label className={cn(fieldLabel, 'sm:col-span-2')}>
                {t('scholarships.how_to_apply')}
                <textarea
                    value={form.data.how_to_apply}
                    onChange={(e) => setText('how_to_apply', e.target.value)}
                    rows={3}
                    maxLength={options.maxHowToApply}
                    className={inputClass}
                    required
                    dir="auto"
                    aria-invalid={!!errors.how_to_apply}
                />
                <span className="text-mute text-[13px] font-normal">{t('scholarships.form.how_to_apply_hint')}</span>
                {textError('how_to_apply')}
            </label>
            <label className="flex items-start gap-2 text-sm sm:col-span-2">
                <input
                    type="checkbox"
                    checked={form.data.is_womens}
                    onChange={(e) => form.setData('is_womens', e.target.checked)}
                    className="mt-1 size-4 flex-none"
                />
                <span>
                    {t('scholarships.form.womens')}
                    <span className="text-mute block text-[13px]">{t('scholarships.form.womens_hint')}</span>
                </span>
            </label>
            {!editing && (
                <label className="flex items-start gap-2 text-sm sm:col-span-2">
                    <input
                        type="checkbox"
                        checked={form.data.free_declared}
                        onChange={(e) => form.setData('free_declared', e.target.checked)}
                        className="mt-1 size-4 flex-none"
                    />
                    <span>{t('scholarships.form.free')}</span>
                </label>
            )}
            <div className="sm:col-span-2">
                <FieldError message={errors.free_declared ?? errors.scholarship} />
            </div>
            <div className="flex flex-wrap gap-2 sm:col-span-2">
                <button type="submit" disabled={form.processing} className={cn(btnPitch, 'flex-1')}>
                    {editing ? t('scholarships.form.save') : t('scholarships.form.post')}
                </button>
                <button type="button" onClick={onDone} className={btnGhost}>
                    {t('scholarships.club.cancel')}
                </button>
            </div>
        </form>
    );
}

/** A sign the server would refuse, found while the club types (rule-based, not AI); the text is sent only if the club insists. */
function LiveSign({ reason }: { reason: string | null }) {
    const t = useT();
    if (!reason) return null;
    return (
        <p role="status" className="bg-sun/30 rounded-[10px] p-2 text-[13px] font-normal">
            <b className="block">{t('scholarships.checker.sign')}</b>
            {t(`scholarships.errors.${reason}`)}
        </p>
    );
}
