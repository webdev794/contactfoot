import { AdminShell, DecisionDialog, DecisionLine, isolate, sub, tag, type AdminFrame, type DecisionDone } from '@/components/admin/admin-shell';
import { MessageFile, type MessageFileData } from '@/components/messages/message-file';
import { linkBtn, panel } from '@/components/network/directory';
import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { FieldError } from '@/components/passport/fields';
import { useLocale, useT, type TFunction } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { cn } from '@/lib/utils';
import { Link, router } from '@inertiajs/react';
import { relativeTime, shortDate } from '@shared/i18n';
import { useState } from 'react';

/**
 * Administration › Reports (part 2a, decisions.md 2026-12-24): one queue of what members reported (AdminReports), newest
 * first, by type. Each case shows what was reported (a safe excerpt), who reported it (never for an anonymous report),
 * when and its state, with the decisions possible on it now; the latest decisions are listed below with Undo.
 * Profiles ("Report this profile", decisions.md 2026-12-31): urgent ones first; hidden from the directories with a reason
 * the member reads, shown again (also from the list of profiles hidden by the team), handled or dismissed.
 */
type ProfileKind = 'coach_profile' | 'agent_profile' | 'photographer_profile' | 'sponsor_profile' | 'player_profile';
type Kind = 'report' | 'offer' | 'trial_day' | 'virtual_trial' | 'scholarship' | 'post' | 'conversation' | 'guardian' | ProfileKind;
type Filter = 'all' | 'protect' | 'offers' | 'virtual_trials' | 'scholarships' | 'profiles' | 'community' | 'conversations' | 'guardian';
type Action = 'in_progress' | 'handled' | 'dismissed' | 'no_action' | 'put_back' | 'remove' | 'restore' | 'warn' | 'suspend' | 'hide';

const FILTERS: Filter[] = ['all', 'protect', 'offers', 'virtual_trials', 'scholarships', 'profiles', 'community', 'conversations', 'guardian'];

const PROFILE_KINDS: string[] = ['coach_profile', 'agent_profile', 'photographer_profile', 'sponsor_profile', 'player_profile'];
const isProfile = (kind: Kind): kind is ProfileKind => PROFILE_KINDS.includes(kind);

interface ReportInfo {
    id: number;
    type: string;
    status: 'open' | 'reviewing' | 'resolved' | 'dismissed';
    at: string | null;
    anonymous: boolean;
    /** Null for an anonymous report; a null name: the account was erased. */
    by: { name: string | null; role: string | null } | null;
    subject: string | null;
    details: string | null;
}

/** An account that wrote in a reported conversation (never an administrator). */
interface Account {
    id: number;
    name: string | null;
    role: string;
    status: 'active' | 'suspended';
    side: 'club' | 'person';
    reporter: boolean;
    minor: boolean;
}

interface Message {
    author: string | null;
    side: 'club' | 'person';
    at: string | null;
    text: string | null;
    /** Its photo or PDF (decisions.md 2026-12-31): opened through the members' checked route, each opening audited. */
    file?: MessageFileData | null;
}

/** What was reported (AdminReports::about): the fields of its kind. */
interface About {
    gone?: boolean;
    target?: 'text' | 'other';
    club?: string | null;
    /** A "Found on the web" offer (decisions.md 2026-12-31): who posted it and the site; no club to tell. */
    web?: { organisation: string | null; host: string | null } | null;
    /** An offer's position or type, as a translation key. */
    what?: string | null;
    title?: string | null;
    country?: string | null;
    city?: string | null;
    deadline?: string | null;
    date?: string | null;
    status?: string;
    text?: string | null;
    link?: string | null;
    /** A scholarship: level and funding codes, closed by its club, its "How to apply" excerpt. */
    level?: string | null;
    funding?: string | null;
    closed?: boolean;
    how?: string | null;
    /** A virtual trial: the position (null: any), ages, drill codes and how many players sent it. */
    position?: string | null;
    age_min?: number | null;
    age_max?: number | null;
    drills?: string[];
    sent?: number;
    author?: string | null;
    author_role?: string | null;
    category?: string;
    flagged?: boolean;
    people?: string[];
    context?: string | null;
    messages?: Message[];
    messages_total?: number;
    child?: string | null;
    guardian?: string | null;
    on_hold?: boolean;
    /** A profile (ProfileReports::about): the name on its card, the account (name, type, status), its licence as shown. */
    name?: string | null;
    account?: string | null;
    role?: string | null;
    account_status?: string | null;
    licence?: string | null;
    /** Members see it now (its directory, or a player's talent search or card link). */
    shown?: boolean;
    /** Hidden by the team: since when and the reason the member reads. */
    hidden?: { reason: string | null; since: string | null } | null;
    /** The account on Administration › Accounts (suspending stays there). */
    accounts?: string | null;
}

interface DecisionInfo {
    decision: string;
    on: string | null;
    by: string | null;
    reason: string | null;
}

interface Case {
    key: string;
    kind: Kind;
    id: number;
    state: 'new' | 'in_progress' | 'to_check' | 'hidden';
    /** A profile reported for asking money or a minor at risk: first in the queue. */
    urgent: boolean;
    version: string;
    latest_at: string | null;
    about: About;
    reports: ReportInfo[];
    reports_total: number;
    actions: Action[];
    accounts: Account[];
    last: DecisionInfo | null;
}

/** What a past decision was about (AdminReports::label); null once it no longer exists. */
interface Label {
    subject?: string | null;
    type?: string;
    club?: string | null;
    what?: string | null;
    title?: string | null;
    author?: string | null;
    text?: string;
    people?: string[];
    child?: string | null;
    guardian?: string | null;
    name?: string | null;
}

interface Decided extends DecisionInfo {
    id: number;
    kind: Kind;
    label: Label | null;
    undo: boolean;
}

interface Props extends AdminFrame {
    filter: Filter;
    cases: Case[];
    counts: Record<Filter, number>;
    more: boolean;
    decided: Decided[];
    /** The Profiles filter: profiles the team hid without an open report (null on the other filters). */
    hiddenProfiles: { cases: Case[]; more: boolean } | null;
    options: { maxReason: number; minReason: number; maxCases: number; maxReports: number; maxDecided: number };
}

type Pending = { kind: 'decide'; item: Case; action: Action; account?: Account } | { kind: 'undo'; decision: Decided };

/** The button's wording: a hidden post is "kept hidden", a post still shown is "kept". */
function actionKey(c: Case, action: Action): string {
    if (c.kind === 'post' && action === 'remove' && c.about.status === 'hidden') return 'admin.reports.action.keep_hidden';
    if (c.kind === 'post' && action === 'restore' && c.about.status !== 'hidden') return 'admin.reports.action.keep';
    return `admin.reports.action.${action}`;
}

/** What the decision does (the popup's text). */
function doesKey(c: Case, action: Action): string {
    if (isProfile(c.kind)) {
        if (action === 'hide') return 'admin.reports.does.hide_profile';
        if (action === 'restore') return 'admin.reports.does.restore_profile';
        return `admin.reports.does.${action}`;
    }
    // A scholarship Contactfoot lists itself has no club to tell.
    const item =
        c.kind === 'scholarship'
            ? c.about.club
                ? 'scholarship'
                : 'scholarship_team'
            : c.kind === 'trial_day' || c.kind === 'virtual_trial'
              ? c.kind
              : c.about.web
                ? 'offer_web'
                : 'offer';
    switch (action) {
        case 'put_back':
            return `admin.reports.does.put_back_${item}`;
        case 'remove':
            if (c.kind === 'post') return c.about.status === 'hidden' ? 'admin.reports.does.keep_hidden' : 'admin.reports.does.remove_post';
            return `admin.reports.does.remove_${item}`;
        case 'restore':
            return c.about.status === 'hidden' ? 'admin.reports.does.restore' : 'admin.reports.does.keep';
        default:
            return `admin.reports.does.${action}`;
    }
}

/** Who reads the reason (the hint under the field); undefined: no reason (In progress). */
function hintKey(c: Case, action: Action): string | undefined {
    if (isProfile(c.kind) && (action === 'hide' || action === 'restore')) return 'admin.reason.hint_member';
    switch (action) {
        case 'in_progress':
            return undefined;
        case 'put_back':
            return (c.kind === 'scholarship' && !c.about.club) || c.about.web ? 'admin.reason.hint_team' : 'admin.reason.hint_club_bell';
        case 'remove':
            if ((c.kind === 'scholarship' && !c.about.club) || c.about.web) return 'admin.reason.hint_team';
            return c.kind === 'post' ? (c.about.author ? 'admin.reason.hint_member' : 'admin.reason.hint_team') : 'admin.reason.hint_club_bell';
        case 'restore':
            return c.about.status === 'hidden' && c.about.author ? 'admin.reason.hint_member' : 'admin.reason.hint_team';
        case 'warn':
        case 'suspend':
            return 'admin.reason.hint_member';
        default:
            return 'admin.reason.hint_team';
    }
}

/** The case's heading: what was reported, in a few words (typed names isolated). */
function caseTitle(c: Case, t: TFunction): string {
    const a = c.about;
    const deleted = t('messages.deleted_user');
    if (a.gone) return t(`admin.reports.kind.${c.kind}`);
    switch (c.kind) {
        case 'report': {
            const r = c.reports[0];
            return r?.subject ? isolate(r.subject) : t('admin.reports.kind.other');
        }
        case 'offer': {
            const by = a.web ? a.web.organisation : a.club;
            return [a.what ? t(a.what) : '', by ? isolate(by) : ''].filter(Boolean).join(' · ');
        }
        case 'trial_day':
        case 'virtual_trial':
        case 'scholarship':
            return [a.title ? isolate(a.title) : '', a.club ? isolate(a.club) : ''].filter(Boolean).join(' · ');
        case 'post':
            return t('admin.reports.post_title', { name: isolate(a.author ?? deleted) });
        case 'conversation': {
            const names = (a.people ?? []).map(isolate).join(', ') || deleted;
            return a.club
                ? t('admin.reports.conversation_club', { club: isolate(a.club), names })
                : t('admin.reports.conversation_people', { names });
        }
        case 'guardian':
            return t('admin.reports.guardian_title', { child: isolate(a.child ?? deleted), guardian: isolate(a.guardian ?? deleted) });
        case 'coach_profile':
        case 'agent_profile':
        case 'photographer_profile':
        case 'sponsor_profile':
        case 'player_profile':
            return a.name ? isolate(a.name) : t(`admin.reports.kind.${c.kind}`);
    }
}

/** A past decision's reminder of what it was about. */
function labelText(d: Decided, t: TFunction): string {
    const l = d.label;
    if (!l) return t('admin.reports.gone_short');
    const deleted = t('messages.deleted_user');
    switch (d.kind) {
        case 'report':
            return l.subject ? isolate(l.subject) : t(`report_types.${l.type}`);
        case 'offer':
            return [l.what ? t(l.what) : '', l.club ? isolate(l.club) : ''].filter(Boolean).join(' · ');
        case 'trial_day':
        case 'virtual_trial':
        case 'scholarship':
            return [l.title ? isolate(l.title) : '', l.club ? isolate(l.club) : ''].filter(Boolean).join(' · ');
        case 'post':
            return `${isolate(l.author ?? deleted)}: “${isolate(l.text ?? '')}”`;
        case 'conversation':
            return [l.club ? isolate(l.club) : '', ...(l.people ?? []).map(isolate)].filter(Boolean).join(', ');
        case 'guardian':
            return `${isolate(l.child ?? deleted)} · ${isolate(l.guardian ?? deleted)}`;
        case 'coach_profile':
        case 'agent_profile':
        case 'photographer_profile':
        case 'sponsor_profile':
        case 'player_profile':
            return l.name ? isolate(l.name) : t('admin.reports.gone_short');
    }
}

export default function AdminReports(props: Props) {
    const t = useT();
    const { number } = useLocale();
    const { cases, counts, options, decided, filter } = props;
    const [pending, setPending] = useState<Pending | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});

    /** Sends the popup's decision. A refused reason stays in the popup; anything else (changed meanwhile…) shows on the case. */
    const send = (p: Pending, reason: string | null, done: DecisionDone) => {
        const key = p.kind === 'decide' ? p.item.key : `decided-${p.decision.id}`;
        setErrors((e) => ({ ...e, [key]: '' }));
        const url =
            p.kind === 'decide'
                ? route('admin.reports.decide', { kind: p.item.kind, id: p.item.id })
                : route('admin.reports.undo', { decision: p.decision.id });
        const data = p.kind === 'decide' ? { decision: p.action, version: p.item.version, reason, account: p.account?.id ?? null } : {};
        router.post(url, data, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => done.onSuccess(),
            onError: (e) => {
                if (e.reason === 'admin.errors.reason') {
                    done.onError(e.reason);
                    return;
                }
                done.onSuccess();
                setErrors((all) => ({ ...all, [key]: e.decision ?? e.reason ?? e.version ?? Object.values(e)[0] ?? 'admin.errors.changed' }));
            },
            onFinish: () => done.onFinish(),
        });
    };

    const popup = (() => {
        if (!pending) return { title: '', text: '', hint: undefined, confirm: '', danger: false };
        if (pending.kind === 'undo') {
            const d = pending.decision;
            const item = ['put_back', 'removed', 'restored', 'hidden'].includes(d.decision);
            return {
                title: t('admin.reports.undo_title', { what: labelText(d, t) }),
                text: t(item ? (isProfile(d.kind) ? 'admin.reports.undo_profile' : 'admin.reports.undo_item') : 'admin.reports.undo_reports'),
                hint: undefined,
                confirm: t('admin.undo.confirm'),
                danger: false,
            };
        }
        const { item, action, account } = pending;
        const what = account ? isolate(account.name ?? t('messages.deleted_user')) : caseTitle(item, t);
        return {
            title: t('admin.reports.dialog_title', { action: t(actionKey(item, action)), what }),
            text: t(doesKey(item, action), { name: what }),
            hint: hintKey(item, action),
            confirm: t(actionKey(item, action)),
            danger: ['remove', 'suspend', 'hide'].includes(action),
        };
    })();

    return (
        <AdminShell tab="reports" frame={props}>
            <section className={panel} aria-labelledby="admin-reports-title">
                <h2 id="admin-reports-title" className={sub}>
                    {t('admin.reports.title')}
                </h2>
                <p className="text-mute mt-1 max-w-[80ch] text-sm">{t('admin.reports.intro')}</p>
                <nav aria-label={t('admin.reports.filters')} className="mt-3">
                    <ul className="flex flex-wrap gap-2">
                        {FILTERS.map((f) => {
                            const on = f === filter;
                            return (
                                <li key={f}>
                                    <Link
                                        href={route('admin.reports', f === 'all' ? {} : { type: f })}
                                        preserveScroll
                                        aria-current={on ? 'page' : undefined}
                                        className={cn(
                                            tag,
                                            'min-h-11 gap-2 border px-3.5',
                                            on ? 'border-pitch bg-pitch text-white' : 'hover:border-pitch-2 border-line bg-surface',
                                        )}
                                    >
                                        {t(`admin.reports.filter.${f}`)}
                                        <span
                                            className={cn(
                                                'rounded-full px-2 py-0.5 text-[12px] font-bold',
                                                counts[f] > 0 ? 'bg-sun text-[#2b2000]' : 'bg-soft text-mute',
                                            )}
                                        >
                                            {number(counts[f])}
                                        </span>
                                    </Link>
                                </li>
                            );
                        })}
                    </ul>
                </nav>
            </section>

            <div className="mt-4" aria-live="polite">
                {cases.length === 0 ? (
                    <p className={cn(panel, 'text-mute')}>{t('admin.reports.none')}</p>
                ) : (
                    <ul className="flex flex-col gap-3">
                        {cases.map((c) => (
                            <li key={c.key}>
                                <CaseCard
                                    item={c}
                                    error={errors[c.key]}
                                    maxReports={options.maxReports}
                                    onDecide={(action, account) => setPending({ kind: 'decide', item: c, action, account })}
                                />
                            </li>
                        ))}
                    </ul>
                )}
                {props.more && <p className="text-mute mt-2 text-sm">{t('admin.reports.more', { shown: number(options.maxCases) })}</p>}
            </div>

            {props.hiddenProfiles && (
                <section className="mt-5" aria-labelledby="admin-reports-hidden">
                    <div className={panel}>
                        <h2 id="admin-reports-hidden" className={sub}>
                            {t('admin.reports.hidden_list.title')}
                        </h2>
                        <p className="text-mute mt-1 text-sm">{t('admin.reports.hidden_list.intro')}</p>
                        {props.hiddenProfiles.cases.length === 0 && <p className="text-mute mt-3">{t('admin.reports.hidden_list.none')}</p>}
                    </div>
                    {props.hiddenProfiles.cases.length > 0 && (
                        <ul className="mt-3 flex flex-col gap-3">
                            {props.hiddenProfiles.cases.map((c) => (
                                <li key={c.key}>
                                    <CaseCard
                                        item={c}
                                        error={errors[c.key]}
                                        maxReports={options.maxReports}
                                        onDecide={(action) => setPending({ kind: 'decide', item: c, action })}
                                    />
                                </li>
                            ))}
                        </ul>
                    )}
                    {props.hiddenProfiles.more && (
                        <p className="text-mute mt-2 text-sm">{t('admin.reports.hidden_list.more', { shown: number(options.maxCases) })}</p>
                    )}
                </section>
            )}

            <section className={cn(panel, 'mt-5')} aria-labelledby="admin-reports-decided">
                <h2 id="admin-reports-decided" className={sub}>
                    {t('admin.reports.decided')}
                </h2>
                <p className="text-mute mt-1 text-sm">{t('admin.reports.decided_hint', { shown: number(options.maxDecided) })}</p>
                {decided.length === 0 ? (
                    <p className="text-mute mt-3">{t('admin.reports.decided_none')}</p>
                ) : (
                    <ul className="mt-2">
                        {decided.map((d) => (
                            <li key={d.id} className="border-line flex flex-wrap items-start justify-between gap-2 border-t py-3 first:border-t-0">
                                <div className="min-w-0 flex-1 basis-72">
                                    <p className="flex flex-wrap items-center gap-2">
                                        <span className={cn(tag, d.decision === 'undone' ? 'bg-soft' : 'bg-mint text-[#0b5d3b]')}>
                                            {t(`admin.reports.decision.${d.decision}`)}
                                        </span>
                                        <span className="text-mute text-sm">{t(`admin.reports.kind.${d.kind}`)}</span>
                                        <span className="min-w-0 break-words" dir="auto">
                                            {labelText(d, t)}
                                        </span>
                                    </p>
                                    <DecisionLine on={d.on} by={d.by} reason={d.reason} />
                                    <FieldError message={errors[`decided-${d.id}`] || undefined} />
                                </div>
                                {d.undo && (
                                    <button type="button" className={btnGhost} onClick={() => setPending({ kind: 'undo', decision: d })}>
                                        {t('admin.undo.button')}
                                    </button>
                                )}
                            </li>
                        ))}
                    </ul>
                )}
            </section>

            <DecisionDialog
                open={pending !== null}
                title={popup.title}
                text={popup.text}
                reasonHint={popup.hint ? t(popup.hint) : undefined}
                confirmLabel={popup.confirm}
                danger={popup.danger}
                limits={options}
                onSubmit={(reason, done) => pending && send(pending, reason, done)}
                onClose={() => setPending(null)}
            />
        </AdminShell>
    );
}

function CaseCard({
    item: c,
    error,
    maxReports,
    onDecide,
}: {
    item: Case;
    error?: string;
    maxReports: number;
    onDecide: (action: Action, account?: Account) => void;
}) {
    const t = useT();
    const { locale, intl, number } = useLocale();
    const labels = useLabels();
    const a = c.about;
    const titleId = `admin-case-${c.key}`;
    const buttons = c.actions.filter((x) => x !== 'warn' && x !== 'suspend');
    const place = [a.city ? isolate(a.city) : '', labels.country(a.country)].filter(Boolean).join(', ');

    return (
        <article className={cn(panel, 'flex flex-col gap-2')} aria-labelledby={titleId}>
            <div className="flex flex-wrap items-center gap-2">
                <span className={tag}>
                    {t(c.kind === 'report' && a.target === 'other' ? 'admin.reports.kind.other' : `admin.reports.kind.${c.kind}`)}
                </span>
                {c.urgent && <span className={cn(tag, 'bg-alert text-white')}>{t('admin.reports.urgent')}</span>}
                <span
                    className={cn(
                        tag,
                        c.state === 'in_progress' ? 'bg-soft' : c.state === 'hidden' ? 'bg-alert/15 text-alert' : 'bg-sun text-[#2b2000]',
                    )}
                >
                    {t(`admin.reports.state.${c.state}`)}
                </span>
                {c.latest_at && <span className="text-mute text-sm">{relativeTime(c.latest_at, locale)}</span>}
            </div>
            <h3 id={titleId} className="text-[19px] leading-tight break-words" dir="auto">
                {caseTitle(c, t)}
            </h3>

            {a.gone && <p className="text-mute text-sm">{t('admin.reports.gone')}</p>}
            {c.kind === 'report' && a.target === 'other' && <p className="text-mute text-sm">{t('admin.reports.other_note')}</p>}

            {(c.kind === 'offer' || c.kind === 'trial_day') && !a.gone && (
                <div className="text-sm">
                    <p className="flex flex-wrap items-center gap-2">
                        {a.status && <span className={cn(tag, statusTone(a.status))}>{t(`admin.reports.status.${a.status}`)}</span>}
                        {a.web && (
                            <span className={cn(tag, 'bg-sun text-[#2b2000]')}>
                                {t('opportunities.web.tag')}
                                {a.web.host && (
                                    <>
                                        {' · '}
                                        <bdi dir="ltr">{a.web.host}</bdi>
                                    </>
                                )}
                            </span>
                        )}
                        {place && <span>{place}</span>}
                        {a.deadline && <span>{t('admin.reports.deadline', { date: shortDate(a.deadline, intl) })}</span>}
                        {a.date && <span>{t('admin.reports.event_date', { date: shortDate(a.date, intl) })}</span>}
                    </p>
                    {a.text && <Excerpt text={a.text} />}
                    {a.link && (
                        <a href={a.link} className={cn(linkBtn, 'mt-1 inline-block')}>
                            {t(c.kind === 'offer' ? 'admin.reports.open_offer' : 'admin.reports.open_trial_day')}
                        </a>
                    )}
                </div>
            )}

            {c.kind === 'virtual_trial' && !a.gone && <VirtualTrialAbout about={a} />}

            {c.kind === 'scholarship' && !a.gone && <ScholarshipAbout about={a} />}

            {isProfile(c.kind) && !a.gone && <ProfileAbout about={a} card={c.kind === 'player_profile'} />}

            {c.kind === 'post' && !a.gone && (
                <div className="text-sm">
                    <p className="flex flex-wrap items-center gap-2">
                        {a.status && <span className={cn(tag, statusTone(a.status))}>{t(`admin.reports.status.${a.status}`)}</span>}
                        {a.category && <span>{t(`community_categories.${a.category}`)}</span>}
                        {a.author_role && <span>{t(`roles.${a.author_role}`)}</span>}
                        {a.club && (
                            <span className="min-w-0 [overflow-wrap:anywhere]" dir="auto">
                                {a.club}
                            </span>
                        )}
                        {a.flagged && <span className={cn(tag, 'bg-alert/15 text-alert')}>{t('admin.reports.flagged')}</span>}
                    </p>
                    {a.text && <Excerpt text={a.text} />}
                </div>
            )}

            {c.kind === 'conversation' && !a.gone && (
                <div className="text-sm">
                    {a.context && <p className="text-mute">{t(`admin.reports.context.${a.context}`)}</p>}
                    {(a.messages ?? []).length === 0 ? (
                        <p className="text-mute">{t('admin.reports.no_messages')}</p>
                    ) : (
                        <>
                            <p className="text-mute">
                                {t('admin.reports.last_messages', { shown: number(a.messages?.length ?? 0), count: a.messages_total ?? 0 })}
                            </p>
                            {(a.messages ?? []).some((m) => m.file && !m.file.removed) && (
                                <p className="text-mute text-[13px]">{t('admin.reports.files_audited')}</p>
                            )}
                            <ol className="border-line mt-1.5 flex flex-col gap-2 border-s-2 ps-3">
                                {(a.messages ?? []).map((m, i) => (
                                    <li key={i}>
                                        <p className="text-mute text-[13px] [overflow-wrap:anywhere]">
                                            <b className="text-ink" dir="auto">
                                                {m.author ?? t('messages.deleted_user')}
                                            </b>
                                            {m.side === 'club' && a.club && <> ({isolate(a.club)})</>}
                                            {m.at && <> · {relativeTime(m.at, locale)}</>}
                                        </p>
                                        {m.file && (
                                            <div className="mt-1">
                                                <MessageFile file={m.file} />
                                            </div>
                                        )}
                                        {m.text && (
                                            <p className="break-words whitespace-pre-line" dir="auto">
                                                {m.text}
                                            </p>
                                        )}
                                    </li>
                                ))}
                            </ol>
                        </>
                    )}
                </div>
            )}

            {c.kind === 'guardian' && !a.gone && a.on_hold && (
                <p className="text-sm">
                    {t('admin.reports.guardian_on_hold')}{' '}
                    <Link href={route('admin.guardians')} className={linkBtn}>
                        {t('admin.reports.open_guardians')}
                    </Link>
                </p>
            )}

            {c.reports.length > 0 && (
                <div className="mt-1">
                    <h4 className="text-sm font-semibold">
                        {t('admin.reports.reports_count', { count: c.reports_total })}
                        {c.reports_total > c.reports.length && ` · ${t('admin.reports.reports_first', { shown: number(maxReports) })}`}
                    </h4>
                    <ul className="mt-1 flex flex-col gap-2">
                        {c.reports.map((r) => (
                            <li key={r.id} className="bg-soft/60 rounded-[10px] px-3 py-2 text-sm">
                                <p className="flex flex-wrap items-center gap-x-2 gap-y-1">
                                    <b>{t(`report_types.${r.type}`)}</b>
                                    <span className="text-mute">{t(`admin.reports.report_state.${r.status}`)}</span>
                                    {r.at && <span className="text-mute">· {relativeTime(r.at, locale)}</span>}
                                </p>
                                <p className="text-mute">
                                    {r.anonymous
                                        ? t('admin.reports.anonymous')
                                        : r.by?.name
                                          ? t('admin.reports.by', { name: isolate(r.by.name), role: r.by.role ? t(`roles.${r.by.role}`) : '' })
                                          : t('admin.reports.by_deleted')}
                                </p>
                                {r.details && (
                                    <p className="mt-1 break-words whitespace-pre-line" dir="auto">
                                        {r.details}
                                    </p>
                                )}
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            {c.kind === 'conversation' && c.accounts.length > 0 && (
                <div className="mt-1">
                    <h4 className="text-sm font-semibold">{t('admin.reports.accounts')}</h4>
                    <ul className="mt-1 flex flex-col gap-2">
                        {c.accounts.map((acc) => (
                            <li key={acc.id} className="flex flex-wrap items-center justify-between gap-2 text-sm">
                                <span className="flex min-w-0 flex-wrap items-center gap-2">
                                    <b className="min-w-0 [overflow-wrap:anywhere]" dir="auto">
                                        {acc.name ?? t('messages.deleted_user')}
                                    </b>
                                    <span className="text-mute">
                                        {[
                                            t(`roles.${acc.role}`),
                                            acc.side === 'club' ? t('admin.reports.club_side') : '',
                                            acc.minor ? t('admin.reports.minor') : '',
                                            acc.reporter ? t('admin.reports.reporter') : '',
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </span>
                                    {acc.status === 'suspended' && (
                                        <span className={cn(tag, 'bg-alert text-white')}>{t('admin.accounts.status.suspended')}</span>
                                    )}
                                </span>
                                {acc.status === 'active' && (
                                    <span className="flex flex-wrap gap-2">
                                        {c.actions.includes('warn') && (
                                            <button type="button" className={btnGhost} onClick={() => onDecide('warn', acc)}>
                                                {t('admin.reports.action.warn')}
                                            </button>
                                        )}
                                        {c.actions.includes('suspend') && (
                                            <button type="button" className={btnGhost} onClick={() => onDecide('suspend', acc)}>
                                                {t('admin.reports.action.suspend')}
                                            </button>
                                        )}
                                    </span>
                                )}
                            </li>
                        ))}
                    </ul>
                </div>
            )}

            {c.last && (
                <div className="text-sm">
                    <span className={cn(tag, 'bg-soft')}>{t(`admin.reports.decision.${c.last.decision}`)}</span>
                    <DecisionLine on={c.last.on} by={c.last.by} reason={c.last.reason} />
                </div>
            )}

            <FieldError message={error || undefined} />
            {buttons.length > 0 && (
                <div className="mt-1 flex flex-wrap gap-2">
                    {buttons.map((action) => (
                        <button
                            key={action}
                            type="button"
                            className={action === 'put_back' || action === 'restore' ? btnPitch : btnGhost}
                            aria-describedby={titleId}
                            onClick={() => onDecide(action)}
                        >
                            {t(actionKey(c, action))}
                        </button>
                    ))}
                </div>
            )}
        </article>
    );
}

/** A reported virtual trial: its state, who it is for, the drills asked and how many players sent it (no names). */
function VirtualTrialAbout({ about: a }: { about: About }) {
    const t = useT();
    const { intl } = useLocale();
    const labels = useLabels();
    const ages =
        a.age_min != null && a.age_max != null
            ? t('virtual_trials.ages', { min: a.age_min, max: a.age_max })
            : a.age_min != null
              ? t('opportunities.ages_from', { min: a.age_min })
              : a.age_max != null
                ? t('opportunities.ages_to', { max: a.age_max })
                : '';
    return (
        <div className="text-sm">
            <p className="flex flex-wrap items-center gap-2">
                {a.status && <span className={cn(tag, statusTone(a.status))}>{t(`admin.reports.status.${a.status}`)}</span>}
                <span>
                    {[a.position ? labels.position(a.position) : t('virtual_trials.any_position'), ages, labels.country(a.country)]
                        .filter(Boolean)
                        .join(' · ')}
                </span>
                {a.deadline && <span>{t('admin.reports.deadline', { date: shortDate(a.deadline, intl) })}</span>}
            </p>
            {(a.drills ?? []).length > 0 && (
                <p className="mt-1">{t('admin.reports.drills', { drills: (a.drills ?? []).map((d) => t(`drills.${d}.name`)).join(', ') })}</p>
            )}
            <p className="text-mute mt-1">{t('admin.reports.trial_sent', { count: a.sent ?? 0 })}</p>
            {a.link && (
                <a href={a.link} className={cn(linkBtn, 'mt-1 inline-block')}>
                    {t('admin.reports.open_virtual_trial')}
                </a>
            )}
        </div>
    );
}

/** A reported scholarship: its state, what it offers and the club's two texts (cut by the server). */
function ScholarshipAbout({ about: a }: { about: About }) {
    const t = useT();
    const { intl } = useLocale();
    const labels = useLabels();
    const level = a.level ? t(`scholarships.levels.${a.level}`) : '';
    return (
        <div className="text-sm">
            <p className="flex flex-wrap items-center gap-2">
                {a.status && <span className={cn(tag, statusTone(a.status))}>{t(`admin.reports.status.${a.status}`)}</span>}
                {a.closed && <span className={cn(tag, 'bg-soft')}>{t('admin.reports.status.closed')}</span>}
                {!a.club && <span className={cn(tag, 'bg-soft')}>{t('admin.reports.listed_by_contactfoot')}</span>}
                <span>{[labels.country(a.country), level, a.funding ? t(`scholarships.funding.${a.funding}`) : ''].filter(Boolean).join(' · ')}</span>
                {a.deadline && <span>{t('admin.reports.deadline', { date: shortDate(a.deadline, intl) })}</span>}
            </p>
            {a.text && (
                <>
                    <h4 className="mt-1.5 font-semibold">{t('scholarships.about')}</h4>
                    <Excerpt text={a.text} />
                </>
            )}
            {a.how && (
                <>
                    <h4 className="mt-1.5 font-semibold">{t('scholarships.how_to_apply')}</h4>
                    <Excerpt text={a.how} />
                </>
            )}
            {a.link && (
                <a href={a.link} className={cn(linkBtn, 'mt-1 inline-block')}>
                    {t('admin.reports.open_scholarships')}
                </a>
            )}
        </div>
    );
}

/**
 * A reported profile (ProfileReports::about): whether members see it now, the account (suspending stays on Accounts), what
 * its card shows, and the team's hide with the reason the member reads.
 */
function ProfileAbout({ about: a, card }: { about: About; card: boolean }) {
    const t = useT();
    const { intl } = useLocale();
    const labels = useLabels();
    const place = [a.city ? isolate(a.city) : '', labels.country(a.country)].filter(Boolean).join(', ');
    return (
        <div className="text-sm">
            <p className="flex flex-wrap items-center gap-2">
                <span className={cn(tag, a.shown ? 'bg-mint text-[#0b5d3b]' : 'bg-soft')}>
                    {t(a.shown ? 'admin.reports.profile.shown' : 'admin.reports.profile.not_shown')}
                </span>
                {a.account_status === 'suspended' && <span className={cn(tag, 'bg-alert text-white')}>{t('admin.accounts.status.suspended')}</span>}
                {place && <span>{place}</span>}
            </p>
            {a.account && (
                <p className="mt-1 [overflow-wrap:anywhere]">
                    {t('admin.reports.profile.account', { name: isolate(a.account), role: a.role ? t(`roles.${a.role}`) : '' })}
                </p>
            )}
            {a.licence && <p className="mt-1 [overflow-wrap:anywhere]">{t('admin.reports.profile.licence', { licence: isolate(a.licence) })}</p>}
            {a.text && <Excerpt text={a.text} />}
            {a.hidden && (
                <div className="mt-1.5">
                    <p className="text-alert font-semibold">
                        {t('admin.reports.profile.hidden', { date: a.hidden.since ? shortDate(a.hidden.since, intl) : '' })}
                    </p>
                    {a.hidden.reason && <Excerpt text={a.hidden.reason} />}
                </div>
            )}
            {(a.link || a.accounts) && (
                <p className="mt-1 flex flex-wrap gap-x-4">
                    {a.link && (
                        <a href={a.link} className={linkBtn}>
                            {t(card ? 'admin.reports.profile.open_card' : 'admin.reports.profile.open_page')}
                        </a>
                    )}
                    {a.accounts && (
                        <a href={a.accounts} className={linkBtn}>
                            {t('admin.reports.profile.open_account')}
                        </a>
                    )}
                </p>
            )}
        </div>
    );
}

/** A reported text, cut by the server; typed by members, so its direction follows its own script. */
function Excerpt({ text }: { text: string }) {
    return (
        <blockquote className="border-line mt-1.5 border-s-2 ps-3 break-words whitespace-pre-line" dir="auto">
            {text}
        </blockquote>
    );
}

function statusTone(status: string): string {
    if (status === 'hidden' || status === 'removed') return 'bg-alert/15 text-alert';
    if (status === 'published') return 'bg-mint text-[#0b5d3b]';
    return 'bg-soft';
}
