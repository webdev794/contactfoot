import { LicenceBadge } from '@/components/network/directory';
import { btnGhost, btnPitch, btnSun } from '@/components/opportunities/offer-card';
import { CheckerPanel, type CheckerTexts } from '@/components/opportunities/side-panels';
import { FieldError, inputClass } from '@/components/passport/fields';
import { openAuthDialog } from '@/components/site/account-menu';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { getJson } from '@/lib/http';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { CONTACT, CONTACT_IS_DEMO, pagePath } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { relativeTime, shortDate } from '@shared/i18n';
import { FormEvent, RefObject, useEffect, useRef, useState } from 'react';

interface MyReport {
    id: number;
    type: string;
    /** open | reviewing | resolved | dismissed (report_statuses) */
    status: string;
    /**
     * What the report is about, named as the reporter saw it (decisions.md 2026-12-29): text = Protect's own subject;
     * gone = the item no longer exists; other = an item of another kind. text is the name (null when unknown or erased).
     */
    about: {
        kind:
            | 'text'
            | 'offer'
            | 'trial_day'
            | 'virtual_trial'
            | 'scholarship'
            | 'conversation'
            | 'community_post'
            | 'guardian_link'
            | 'ward_guardian_link'
            /** "Report this profile" (decisions.md 2026-12-31): the name on the reported card. */
            | 'profile'
            | 'gone'
            | 'other';
        text: string | null;
        /** ward_guardian_link: the child whose link another parent or guardian reported. */
        child?: string | null;
        position?: string | null;
        club?: string | null;
        date?: string | null;
    };
    created_at: string | null;
}

/** A parent or guardian link this account may report: child is null for the child's own link, else the child's name. */
interface GuardianLink {
    id: number;
    name: string | null;
    child: string | null;
}

interface Props {
    stats: { open_offers: number; countries_covered: number; new_today: number };
    signedIn: boolean;
    /** Report types offered on the form (codes of report_types.json). */
    reportTypes: string[];
    myReports: MyReport[];
    /** "Report a parent or guardian link": the links this account may report (empty: no section). */
    guardianLinks: GuardianLink[];
    /** The reasons of that form (codes of report_types.json, each worded per side). */
    guardianReportTypes: string[];
    options: { maxSubject: number; maxDescription: number; agentQueryMin: number };
    /**
     * protect?report=<text>: the text fills the report form's subject (a photographer's portfolio photo). The directories'
     * cards have their own "Report this profile" dialog since 2026-12-31.
     */
    prefill?: string | null;
    /** Report type to choose with the prefilled text (protect?type=, e.g. inappropriate_content for a portfolio photo). */
    prefillType?: string | null;
}

const panel = 'rounded-[14px] border border-line bg-surface p-[18px]';
const panelTitle = 'text-[24px] leading-tight';
const linkBtn = 'hit-area text-pitch-2 dark:text-sun text-sm font-semibold underline underline-offset-2';
const RULES = ['no_fee', 'agent_licence', 'no_guarantee', 'minors'] as const;
// A guest's report draft survives signing in (same tab only).
const DRAFT_KEY = 'cf-protect-report-draft';
/** Name (and report type) to fill the report form with; n changes on every "Report this agent" click. */
type Prefill = { subject: string; type: string | null; n: number };

const CHECKER_TEXTS: CheckerTexts = {
    title: 'protect.checker.title',
    subtitle: 'protect.checker.subtitle',
    label: 'protect.checker.label',
    button: 'protect.agent.check',
    disclaimer: 'protect.checker.disclaimer',
};

type ReportData = { type: string; subject: string; description: string; anonymous: boolean };

function readDraft(): Partial<ReportData> {
    try {
        return JSON.parse(sessionStorage.getItem(DRAFT_KEY) ?? '{}') as Partial<ReportData>;
    } catch {
        return {};
    }
}

export default function Protect({
    stats,
    signedIn,
    reportTypes,
    myReports,
    guardianLinks,
    guardianReportTypes,
    options,
    prefill: prefillName,
    prefillType,
}: Props) {
    const t = useT();
    const { number } = useLocale();
    const reportRef = useRef<HTMLElement>(null);
    const [prefill, setPrefill] = useState<Prefill | null>(prefillName ? { subject: prefillName, type: prefillType ?? null, n: 1 } : null);
    // B318: kept here so the notice stays when the reloaded list is empty (the section would otherwise go with it).
    const [linkGone, setLinkGone] = useState(false);

    // Opened with a prefilled report (a portfolio photo): bring the report form into view once.
    useEffect(() => {
        if (prefillName) {
            requestAnimationFrame(() => reportRef.current?.scrollIntoView({ block: 'start' }));
        }
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    // "Report this agent" from the licence check: fills the report form and brings it into view.
    const reportAgent = (name: string) => {
        setPrefill((p) => ({ subject: name, type: null, n: (p?.n ?? 0) + 1 }));
        requestAnimationFrame(() => reportRef.current?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
    };

    return (
        <SiteLayout
            hero={
                <SiteHero
                    title={t('pages.protect.title')}
                    subtitle={t('pages.protect.subtitle')}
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
            <Head title={t('nav.protect')} />

            <ol className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
                {RULES.map((rule, i) => (
                    <li key={rule} className={cn(panel, 'flex items-center gap-3')}>
                        <span
                            aria-hidden
                            className="bg-pitch flex size-9 flex-none items-center justify-center rounded-full text-[15px] font-bold text-white"
                        >
                            {number(i + 1)}
                        </span>
                        <b>{t(`protect.rules.${rule}`)}</b>
                    </li>
                ))}
            </ol>

            <div className="mt-4 grid items-start gap-4 lg:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
                <div className="flex min-w-0 flex-col gap-4">
                    {(guardianLinks.length > 0 || linkGone) && (
                        <GuardianLinkReport
                            links={guardianLinks}
                            reasons={guardianReportTypes}
                            maxDescription={options.maxDescription}
                            gone={linkGone}
                            onGone={setLinkGone}
                        />
                    )}
                    <ReportForm sectionRef={reportRef} signedIn={signedIn} reportTypes={reportTypes} options={options} prefill={prefill} />
                    <CheckerPanel texts={CHECKER_TEXTS} withContact />
                </div>
                <aside className="flex min-w-0 flex-col gap-4">
                    <AgentCheck minLength={options.agentQueryMin} onReport={reportAgent} />
                    <MyReports signedIn={signedIn} reports={myReports} />
                    <HelpPanel />
                </aside>
            </div>
        </SiteLayout>
    );
}

function ReportForm({
    sectionRef,
    signedIn,
    reportTypes,
    options,
    prefill,
}: {
    sectionRef: RefObject<HTMLElement | null>;
    signedIn: boolean;
    reportTypes: string[];
    options: Props['options'];
    prefill: Prefill | null;
}) {
    const t = useT();
    const [sent, setSent] = useState(false);
    // No reason preselected (B105): the person chooses one; "Report this agent / profile" fills it in.
    const form = useForm<ReportData>({ type: '', subject: '', description: '', anonymous: false });
    const errors = form.errors as Record<string, string | undefined>;
    const { setData } = form;

    // Restore a guest's draft once (e.g. after signing in from this form).
    useEffect(() => {
        const draft = readDraft();
        if (draft.subject || draft.description) {
            setData((d) => ({ ...d, ...draft }));
        }
    }, [setData]);

    // Only when "Report this agent" is clicked: reportTypes is a new array after every visit (sending, errors), and
    // depending on it refilled the sent form and hid "Report sent" (B61).
    // A given type (Coaches: fake profile), else "Fake agent or fake club" for an agent's name. Both are strings.
    const prefillType = prefill?.type && reportTypes.includes(prefill.type) ? prefill.type : reportTypes.includes('fake_club') ? 'fake_club' : null;
    useEffect(() => {
        if (prefill) {
            setData((d) => ({ ...d, type: prefillType ?? d.type, subject: prefill.subject }));
            setSent(false);
        }
    }, [prefill, prefillType, setData]);

    const change = <K extends keyof ReportData>(key: K, value: ReportData[K]) => {
        setSent(false);
        form.setData(key, value);
        if (!signedIn) {
            sessionStorage.setItem(DRAFT_KEY, JSON.stringify({ ...form.data, [key]: value }));
        }
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (!signedIn) {
            sessionStorage.setItem(DRAFT_KEY, JSON.stringify(form.data));
            openAuthDialog('signin');
            return;
        }
        form.post(route('protect.report'), {
            preserveScroll: true,
            onSuccess: () => {
                sessionStorage.removeItem(DRAFT_KEY);
                form.reset();
                setSent(true);
            },
        });
    };

    return (
        <section ref={sectionRef} className={cn(panel, 'scroll-mt-4')}>
            <h2 className={panelTitle}>{t('protect.report.title')}</h2>
            {sent && (
                <p role="status" className="bg-mint text-pitch mt-3 rounded-[10px] px-3 py-2 text-sm font-semibold">
                    {t('protect.report.sent')}
                </p>
            )}
            <form onSubmit={submit} className="mt-3 flex flex-col gap-3" noValidate>
                <label className="flex flex-col gap-1 text-sm font-semibold">
                    {t('protect.report.type')}
                    <select
                        className={inputClass}
                        value={form.data.type}
                        onChange={(e) => change('type', e.target.value)}
                        aria-invalid={!!errors.type}
                        required
                    >
                        <option value="" disabled>
                            {t('reports.choose_reason')}
                        </option>
                        {reportTypes.map((code) => (
                            <option key={code} value={code}>
                                {t(`report_types.${code}`)}
                            </option>
                        ))}
                    </select>
                    <FieldError message={errors.type} />
                </label>
                <label className="flex flex-col gap-1 text-sm font-semibold">
                    {t('protect.report.subject')}
                    <input
                        className={inputClass}
                        value={form.data.subject}
                        onChange={(e) => change('subject', e.target.value)}
                        maxLength={options.maxSubject}
                        required
                        dir="auto"
                        aria-invalid={!!errors.subject}
                    />
                    <FieldError message={errors.subject} />
                </label>
                <label className="flex flex-col gap-1 text-sm font-semibold">
                    {t('protect.report.description')}
                    <textarea
                        className={cn(inputClass, 'min-h-28')}
                        value={form.data.description}
                        onChange={(e) => change('description', e.target.value)}
                        maxLength={options.maxDescription}
                        rows={4}
                        required
                        dir="auto"
                        aria-invalid={!!errors.description}
                    />
                    <FieldError message={errors.description} />
                </label>
                <label className="flex min-h-11 items-center gap-3 text-[15px]">
                    <input
                        type="checkbox"
                        className="accent-pitch size-5"
                        checked={form.data.anonymous}
                        onChange={(e) => change('anonymous', e.target.checked)}
                    />
                    <span>
                        {t('protect.report.anonymous')}
                        <small className="text-mute block text-[13px]">{t('protect.report.anonymous_hint')}</small>
                    </span>
                </label>
                <button type="submit" disabled={form.processing || (signedIn && !form.data.type)} className={cn(btnSun, 'w-full')}>
                    {signedIn ? t('protect.report.send') : t('protect.report.sign_in')}
                </button>
            </form>
            <p className="text-mute mt-3 text-[13px]">{t('protect.report.emergency')}</p>
        </section>
    );
}

type GuardianReportData = { type: string; description: string };

/**
 * "Report a parent or guardian link" (decisions.md 2026-12-31): the child reports one of their links, or another parent or
 * guardian of the child reports the child's other link. The reasons are worded for each side; none is preselected (B105);
 * "Something else" needs details. The reported person is never told who reported the link or why.
 */
function GuardianLinkReport({
    links,
    reasons,
    maxDescription,
    gone,
    onGone,
}: {
    links: GuardianLink[];
    reasons: string[];
    maxDescription: number;
    /** B318: the last report was refused because the link changed meanwhile. */
    gone: boolean;
    onGone: (gone: boolean) => void;
}) {
    const t = useT();
    const [open, setOpen] = useState<number | null>(null);
    const [sent, setSent] = useState<GuardianLink | null>(null);
    const form = useForm<GuardianReportData>({ type: '', description: '' });
    const errors = form.errors as Record<string, string | undefined>;
    // Names isolated (U+2068 … U+2069): a Latin name keeps its place in an Arabic sentence.
    const iso = (text: string | null) => `\u2068${text ?? ''}\u2069`;

    const start = (id: number) => {
        form.reset();
        form.clearErrors();
        setSent(null);
        onGone(false);
        setOpen(id);
    };

    const submit = (e: FormEvent, link: GuardianLink) => {
        e.preventDefault();
        // B318: a link held, ended or no longer reportable by this account since the page was opened is refused with a
        // plain 404 (403 once suspended), which Inertia would show as a raw English error page over the form. Say it in
        // the section instead and reload the list; the server's answer stays the same for crafted ids.
        const stop = router.on('invalid', (event) => {
            const status = event.detail.response.status;
            if (status !== 404 && status !== 403) return;
            event.preventDefault();
            form.reset();
            setOpen(null);
            onGone(true);
            router.reload({ only: ['guardianLinks', 'myReports'] });
        });
        form.post(route('protect.guardian_report', { link: link.id }), {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                setOpen(null);
                setSent(link);
            },
            onFinish: () => stop(),
        });
    };

    return (
        <section className={panel}>
            <h2 className={panelTitle}>{t('protect.guardian.title')}</h2>
            <p className="text-mute mt-2 text-sm">{t('protect.guardian.intro')}</p>
            {gone && (
                <p role="alert" className="bg-sun/60 text-pitch mt-3 rounded-[10px] px-3 py-2 text-sm font-semibold">
                    {t('protect.guardian.gone')}
                </p>
            )}
            {sent && (
                <p role="status" className="bg-mint text-pitch mt-3 rounded-[10px] px-3 py-2 text-sm font-semibold">
                    {t(sent.child ? 'protect.guardian.sent' : 'protect.guardian.sent_child', { name: iso(sent.name) })}
                </p>
            )}
            <ul className="mt-2">
                {links.map((link) => {
                    const side = link.child ? 'parent' : 'child';
                    return (
                        <li key={link.id} className="border-line border-t py-2 first:border-t-0">
                            <div className="flex flex-wrap items-center gap-x-3">
                                <span className="min-w-0 flex-1 font-semibold break-words">
                                    {link.child
                                        ? t('protect.guardian.ward_link', { child: iso(link.child), name: iso(link.name) })
                                        : t('protect.guardian.my_link', { name: iso(link.name) })}
                                </span>
                                {open !== link.id && (
                                    <button type="button" onClick={() => start(link.id)} className={cn(linkBtn, 'ms-auto min-h-11')}>
                                        {t('protect.guardian.report')}
                                    </button>
                                )}
                            </div>
                            {open === link.id && (
                                <form onSubmit={(e) => submit(e, link)} className="mt-2 flex flex-col gap-3" noValidate>
                                    <fieldset>
                                        <legend className="text-sm font-semibold">{t('protect.guardian.why')}</legend>
                                        {reasons.map((code) => (
                                            <label key={code} className="flex min-h-11 items-center gap-3 text-[15px]">
                                                <input
                                                    type="radio"
                                                    name={`guardian-reason-${link.id}`}
                                                    value={code}
                                                    className="accent-pitch size-5 flex-none"
                                                    checked={form.data.type === code}
                                                    onChange={() => form.setData('type', code)}
                                                />
                                                <span>{t(`protect.guardian.reasons.${side}.${code}`, { child: iso(link.child) })}</span>
                                            </label>
                                        ))}
                                        <FieldError message={errors.type} />
                                    </fieldset>
                                    <label className="flex flex-col gap-1 text-sm font-semibold">
                                        {t(form.data.type === 'other' ? 'protect.guardian.details_required' : 'protect.guardian.details')}
                                        <textarea
                                            className={cn(inputClass, 'min-h-24')}
                                            value={form.data.description}
                                            onChange={(e) => form.setData('description', e.target.value)}
                                            maxLength={maxDescription}
                                            rows={3}
                                            dir="auto"
                                        />
                                        <FieldError message={errors.description} />
                                    </label>
                                    <p className="text-mute text-[13px]">{t('protect.guardian.private', { name: iso(link.name) })}</p>
                                    <div className="flex flex-wrap gap-2">
                                        <button type="submit" disabled={form.processing || !form.data.type} className={btnSun}>
                                            {t('protect.guardian.send')}
                                        </button>
                                        <button type="button" onClick={() => setOpen(null)} className={btnGhost}>
                                            {t('opportunities.apply_dialog.cancel')}
                                        </button>
                                    </div>
                                </form>
                            )}
                        </li>
                    );
                })}
            </ul>
            <p className="text-mute mt-3 text-[13px]">{t('protect.report.emergency')}</p>
        </section>
    );
}

/** One agent account found by name; licence flags as on Network › Licensed agents (B70). */
type AgentFound = { name: string; licence_checked: boolean; licence_not_confirmed: boolean; licence_declared: boolean };

type AgentResult = { kind: 'found'; agents: AgentFound[] } | { kind: 'none'; name: string } | { kind: 'error'; message: string } | null;

/**
 * Agent accounts on Contactfoot by name, with the directory's licence badge ("Licence checked by Contactfoot" or "not
 * confirmed" only after the team's check on the Administration page; nothing for an agent without a profile). Always
 * points to FIFA's directory too.
 */
function AgentCheck({ minLength, onReport }: { minLength: number; onReport: (name: string) => void }) {
    const t = useT();
    const [name, setName] = useState('');
    const [busy, setBusy] = useState(false);
    const [result, setResult] = useState<AgentResult>(null);

    const check = async (e: FormEvent) => {
        e.preventDefault();
        const q = name.trim();
        if (q.length < minLength) {
            setResult({ kind: 'error', message: 'protect.errors.agent_name' });
            return;
        }
        setBusy(true);
        try {
            const res = await getJson<{ agents: AgentFound[] }>(route('protect.agents', { name: q }));
            setResult(res.agents.length > 0 ? { kind: 'found', agents: res.agents } : { kind: 'none', name: q });
        } catch (err) {
            // Too many checks (protect-lookup limiter, 429): the site's "too many actions" text, not "did not work" (B60).
            const limited = err instanceof Error && err.message.endsWith(': 429');
            setResult({ kind: 'error', message: limited ? 'errors.too_many_requests' : 'protect.errors.lookup_failed' });
        } finally {
            setBusy(false);
        }
    };

    return (
        <section className={panel}>
            <h2 className={panelTitle}>{t('protect.agent.title')}</h2>
            <form onSubmit={check} className="mt-3 flex gap-2">
                <input
                    className={cn(inputClass, 'min-w-0 flex-1')}
                    value={name}
                    onChange={(e) => {
                        setName(e.target.value);
                        setResult(null);
                    }}
                    maxLength={100}
                    placeholder={t('protect.agent.placeholder')}
                    aria-label={t('protect.agent.placeholder')}
                    dir="auto"
                />
                <button type="submit" disabled={busy} className={btnPitch}>
                    {t('protect.agent.check')}
                </button>
            </form>
            <div aria-live="polite">
                {result?.kind === 'error' && <FieldError message={result.message} />}
                {result?.kind === 'found' && (
                    <div className="bg-sun/30 mt-3 rounded-[10px] p-3 text-sm">
                        <p className="font-semibold">{t('protect.agent.found')}</p>
                        <ul className="mt-1">
                            {result.agents.map((a, i) => (
                                <li key={i} className="flex flex-wrap items-center justify-between gap-x-3">
                                    <span className="flex flex-wrap items-center gap-x-3 gap-y-1">
                                        <b dir="auto">{a.name}</b>
                                        {a.licence_declared && <LicenceBadge checked={a.licence_checked} notConfirmed={a.licence_not_confirmed} />}
                                    </span>
                                    {/* ms-auto: stays at the end side when the badge wraps it to its own line (B72). */}
                                    <button type="button" onClick={() => onReport(a.name)} className={cn(linkBtn, 'ms-auto min-h-11')}>
                                        {t('protect.agent.report')}
                                    </button>
                                </li>
                            ))}
                        </ul>
                        <p className="mt-1">{t('protect.agent.not_checked')}</p>
                    </div>
                )}
                {result?.kind === 'none' && (
                    <div className="bg-sun/30 mt-3 rounded-[10px] p-3 text-sm">
                        <p>{t('protect.agent.not_found')}</p>
                        <button type="button" onClick={() => onReport(result.name)} className={cn(linkBtn, 'min-h-11')}>
                            {t('protect.agent.report')}
                        </button>
                    </div>
                )}
            </div>
            <a
                href="https://legal.fifa.com/transfer-system/agents"
                target="_blank"
                rel="noopener noreferrer"
                className={cn(linkBtn, 'mt-3 inline-flex min-h-11 items-center')}
            >
                {t('protect.agent.fifa')}
            </a>
        </section>
    );
}

const STATUS_KEY: Record<string, string> = {
    open: 'protect.status.received',
    reviewing: 'protect.status.in_progress',
    resolved: 'protect.status.closed',
    dismissed: 'protect.status.closed',
};

function MyReports({ signedIn, reports }: { signedIn: boolean; reports: MyReport[] }) {
    const t = useT();
    const { locale, intl } = useLocale();
    const label = useLabels();

    // Every name is isolated (U+2068 … U+2069): a Latin club or university name keeps its place in an Arabic sentence.
    const iso = (text: string | null | undefined) => (text ? `\u2068${text}\u2069` : '');
    const list = (...parts: (string | null | undefined)[]) =>
        parts
            .filter((p): p is string => !!p)
            .map(iso)
            .join(' · ');
    const about = (r: MyReport) => {
        const a = r.about;
        switch (a.kind) {
            case 'text':
                return a.text ? t('protect.mine.subject', { what: iso(a.text) }) : '';
            case 'offer':
                return t('protect.mine.offer', { what: list(a.text, a.position ? label.position(a.position) : null) });
            case 'trial_day':
                return t('protect.mine.trial_day', { what: list(a.text, a.club, a.date ? shortDate(a.date, intl) : null) });
            case 'virtual_trial':
                return t('protect.mine.virtual_trial', { what: list(a.text, a.club) });
            case 'scholarship':
                return a.club
                    ? t('protect.mine.scholarship', { what: list(a.text, a.club) })
                    : t('protect.mine.scholarship_contactfoot', { what: iso(a.text) });
            case 'conversation':
                return a.text ? t('protect.mine.conversation_with', { name: iso(a.text) }) : t('protect.mine.conversation');
            case 'community_post':
                return a.text ? t('protect.mine.community_post_by', { name: iso(a.text) }) : t('protect.mine.community_post');
            case 'guardian_link':
                return a.text ? t('protect.mine.guardian_link', { name: iso(a.text) }) : t('protect.mine.guardian_link_ended');
            case 'ward_guardian_link':
                return t('protect.mine.ward_guardian_link', { child: iso(a.child ?? ''), name: iso(a.text ?? '') });
            case 'profile':
                return a.text ? t('protect.mine.profile', { what: iso(a.text) }) : t('protect.mine.gone');
            case 'gone':
                return t('protect.mine.gone');
            default:
                return '';
        }
    };

    return (
        <section className={panel}>
            <h2 className={panelTitle}>{t('protect.mine.title')}</h2>
            {!signedIn ? (
                <>
                    <p className="text-mute mt-2 text-sm">{t('protect.mine.guest')}</p>
                    <button type="button" onClick={() => openAuthDialog('signin')} className={cn(btnGhost, 'mt-3 w-full')}>
                        {t('opportunities.card.sign_in')}
                    </button>
                </>
            ) : reports.length === 0 ? (
                <p className="text-mute mt-2 text-sm">{t('protect.mine.none')}</p>
            ) : (
                <ul className="mt-2">
                    {reports.map((r) => {
                        const closed = r.status === 'resolved' || r.status === 'dismissed';
                        return (
                            <li key={r.id} className="border-line flex items-start gap-3 border-t py-2 first:border-t-0">
                                <span className="min-w-0 flex-1 text-sm">
                                    <b className="block">{t(`report_types.${r.type}`)}</b>
                                    <span className="text-mute block break-words" dir="auto">
                                        {[about(r), r.created_at ? relativeTime(r.created_at, locale) : null].filter(Boolean).join(' · ')}
                                    </span>
                                </span>
                                <span
                                    className={cn(
                                        'flex-none rounded-full px-2.5 py-0.5 text-[13px] font-semibold',
                                        closed ? 'bg-soft text-mute' : 'bg-sun text-[#3a2a00]',
                                    )}
                                >
                                    {t(STATUS_KEY[r.status] ?? 'protect.status.received')}
                                </span>
                            </li>
                        );
                    })}
                </ul>
            )}
        </section>
    );
}

function HelpPanel() {
    const t = useT();
    return (
        <section className={panel}>
            <h2 className={panelTitle}>{t('protect.help.title')}</h2>
            <p className="mt-2 text-sm">{t('protect.help.minors')}</p>
            <p className="mt-3 text-sm">{t('protect.help.team')}</p>
            <ul className="mt-1 text-sm">
                <li>
                    <a href={`mailto:${CONTACT.email}`} className={cn(linkBtn, 'inline-flex min-h-11 items-center')}>
                        {CONTACT.email}
                    </a>
                </li>
                <li>
                    <a href={`tel:${CONTACT.phone.replace(/\s/g, '')}`} dir="ltr" className={cn(linkBtn, 'inline-flex min-h-11 items-center')}>
                        {CONTACT.phone}
                    </a>
                </li>
            </ul>
            {CONTACT_IS_DEMO && <p className="text-mute text-[13px]">{t('protect.help.demo_contact')}</p>}
            <Link href={pagePath('training')} className={cn(linkBtn, 'mt-3 inline-flex min-h-11 items-center')}>
                {t('protect.help.lesson', { title: t('training.lessons.spot_a_scam.title') })}
            </Link>
        </section>
    );
}
