import { AdminShell, DecisionDialog, DecisionLine, isolate, sub, tag, type AdminFrame, type DecisionDone } from '@/components/admin/admin-shell';
import { linkBtn, panel } from '@/components/network/directory';
import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { FieldError } from '@/components/passport/fields';
import { NewTabLink } from '@/components/site/new-tab-link';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { cn } from '@/lib/utils';
import { router, usePage } from '@inertiajs/react';
import { shortDate } from '@shared/i18n';
import { useState } from 'react';

/** The Verifications tab's sections (AdminChecks::KINDS), in page order. */
type Kind = 'club' | 'agent' | 'coach' | 'photographer' | 'sponsor';
const KINDS: Kind[] = ['club', 'agent', 'coach', 'photographer', 'sponsor'];

type State = 'waiting' | 'verified' | 'refused' | 'checked' | 'not_confirmed';
type Decision = 'verify' | 'refuse' | 'check' | 'not_confirmed' | 'undo';

/**
 * One club, licence or profile (AdminChecks::item): the facts to check (admin only: emails included), its state, the
 * version the decision sends back (a decision never applies to something that changed meanwhile) and the decision
 * behind the state (for a waiting item: a decision taken back, or a licence / name changed since a decision).
 */
interface Item {
    kind: Kind;
    id: number;
    state: State;
    version: string;
    /** Clubs: the day the club was created; licences and profiles: the day the profile was last saved. */
    since: string | null;
    name: string;
    country: string | null;
    // Licences and profiles: the member's account.
    account?: string | null;
    email?: string | null;
    listed?: boolean;
    // Clubs
    city?: string | null;
    federation?: string | null;
    level?: string | null;
    league?: string | null;
    website?: string | null;
    is_womens?: boolean;
    members?: { name: string; email: string; role: string }[];
    documents?: ClubDoc[];
    // Agents and coaches
    licence?: string | null;
    licence_body?: string | null;
    current_club?: string | null;
    // Photographers and sponsors
    services?: string[];
    sponsor_kind?: string | null;
    offer?: string | null;
    decision: { decision: State | 'undone' | 'changed' | 'resent'; on: string | null; by: string | null; reason: string | null } | null;
}

/** A club's proof document (AdminChecks::facts): opened by id (ClubDocumentsController), decided one by one. */
interface ClubDoc {
    id: number;
    type: string;
    name: string;
    uploaded_on: string | null;
    /** The file is not on the server: nothing to open. */
    missing: boolean;
    decision: DocState;
    reason: string | null;
    decided_on: string | null;
    decided_by: string | null;
}

type DocState = 'pending' | 'approved' | 'rejected';
type DocDecision = 'accept' | 'refuse' | 'undo';

interface DocPending {
    doc: ClubDoc;
    decision: DocDecision;
}

interface Section {
    waiting: Item[];
    waitingTotal: number;
    decided: Item[];
}

interface Props extends AdminFrame {
    sections: Record<Kind, Section>;
    options: { maxReason: number; minReason: number; maxWaiting: number; maxDecided: number };
}

/** The two decisions offered on a waiting item: the positive one, and the one that needs a reason. */
const DECISIONS: Record<Kind, { yes: Decision; no: Decision }> = {
    club: { yes: 'verify', no: 'refuse' },
    agent: { yes: 'check', no: 'not_confirmed' },
    coach: { yes: 'check', no: 'not_confirmed' },
    photographer: { yes: 'check', no: 'not_confirmed' },
    sponsor: { yes: 'check', no: 'not_confirmed' },
};

/** Clubs, licences (agents, coaches) or profiles (photographers, sponsors): the wording of buttons, states and popups. */
type Subject = 'club' | 'licence' | 'profile';
const subjectOf = (kind: Kind): Subject => (kind === 'club' ? 'club' : kind === 'agent' || kind === 'coach' ? 'licence' : 'profile');

const FIFA_DIRECTORY = 'https://legal.fifa.com/transfer-system/agents';

interface Pending {
    item: Item;
    decision: Decision;
}

export default function AdminVerifications(props: Props) {
    const t = useT();
    const { number } = useLocale();
    const { sections, options } = props;
    const [pending, setPending] = useState<Pending | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [docPending, setDocPending] = useState<DocPending | null>(null);
    // A file missing on the server when opened (ClubDocumentsController::open sends the admin back here).
    const missingError = (usePage().props.errors as Record<string, string> | undefined)?.document;

    const keyOf = (item: Item) => `${item.kind}-${item.id}`;

    /** Sends the decision of the popup. A refused reason stays in the popup; anything else (changed meanwhile…) shows on the item. */
    const send = (item: Item, decision: Decision, reason: string | null, done: DecisionDone) => {
        const key = keyOf(item);
        setErrors((e) => ({ ...e, [key]: '' }));
        router.post(
            route('admin.verifications.decide', { kind: item.kind, id: item.id }),
            { decision, state: item.state, version: item.version, reason },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => done.onSuccess(),
                onError: (e) => {
                    if (e.reason) {
                        done.onError(e.reason);
                        return;
                    }
                    done.onSuccess();
                    setErrors((all) => ({ ...all, [key]: e.decision ?? e.state ?? e.version ?? Object.values(e)[0] ?? 'admin.errors.changed' }));
                },
                onFinish: () => done.onFinish(),
            },
        );
    };

    /** A decision on one document: a refused reason stays in the popup; anything else (decided meanwhile) shows under it. */
    const sendDoc = (doc: ClubDoc, decision: DocDecision, reason: string | null, done: DecisionDone) => {
        const key = `doc-${doc.id}`;
        setErrors((e) => ({ ...e, [key]: '' }));
        router.post(
            route('admin.club_documents.decide', doc.id),
            { decision, state: doc.decision, reason },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => done.onSuccess(),
                onError: (e) => {
                    if (e.reason) {
                        done.onError(e.reason);
                        return;
                    }
                    done.onSuccess();
                    setErrors((all) => ({ ...all, [key]: e.decision ?? e.state ?? Object.values(e)[0] ?? 'admin.errors.changed' }));
                },
                onFinish: () => done.onFinish(),
            },
        );
    };

    return (
        <AdminShell tab="verifications" frame={props}>
            <p className="max-w-[80ch] text-[15px]">{t('admin.verify.intro')}</p>
            <nav aria-label={t('admin.verify.sections')} className="mt-3">
                <ul className="flex flex-wrap gap-2">
                    {KINDS.map((kind) => {
                        const total = sections[kind].waitingTotal;
                        return (
                            <li key={kind}>
                                <a
                                    href={`#admin-${kind}`}
                                    className={cn(tag, 'hover:border-pitch-2 border-line bg-surface min-h-11 gap-2 border px-3.5')}
                                >
                                    {t(`admin.verify.${kind}.title`)}
                                    <span
                                        className={cn(
                                            'rounded-full px-2 py-0.5 text-[12px] font-bold',
                                            total > 0 ? 'bg-sun text-[#2b2000]' : 'bg-soft text-mute',
                                        )}
                                    >
                                        {number(total)}
                                    </span>
                                </a>
                            </li>
                        );
                    })}
                </ul>
            </nav>

            <div className="mt-5 flex flex-col gap-5">
                {KINDS.map((kind) => (
                    <SectionPanel
                        key={kind}
                        kind={kind}
                        section={sections[kind]}
                        options={options}
                        busy={pending !== null || docPending !== null}
                        errors={errors}
                        keyOf={keyOf}
                        onDecide={(item, decision) => setPending({ item, decision })}
                        onDocument={(doc, decision) => setDocPending({ doc, decision })}
                        missingError={kind === 'club' ? missingError : undefined}
                    />
                ))}
            </div>

            <DocumentPopup
                pending={docPending}
                limits={options}
                onSubmit={(reason, done) => docPending && sendDoc(docPending.doc, docPending.decision, reason, done)}
                onClose={() => setDocPending(null)}
            />

            <DecisionPopup
                pending={pending}
                limits={options}
                onSubmit={(reason, done) => pending && send(pending.item, pending.decision, reason, done)}
                onClose={() => setPending(null)}
            />
        </AdminShell>
    );
}

function SectionPanel({
    kind,
    section,
    options,
    busy,
    errors,
    keyOf,
    onDecide,
    onDocument,
    missingError,
}: {
    kind: Kind;
    section: Section;
    options: Props['options'];
    busy: boolean;
    errors: Record<string, string>;
    keyOf: (item: Item) => string;
    onDecide: (item: Item, decision: Decision) => void;
    onDocument: (doc: ClubDoc, decision: DocDecision) => void;
    missingError?: string;
}) {
    const t = useT();
    const { number } = useLocale();
    const { yes, no } = DECISIONS[kind];
    const subject = subjectOf(kind);
    const titleId = `admin-${kind}-title`;

    return (
        <section id={`admin-${kind}`} className={cn(panel, 'scroll-mt-24')} aria-labelledby={titleId}>
            <h2 id={titleId} className={sub}>
                {t(`admin.verify.${kind}.title`)}
            </h2>
            <p className="text-mute mt-1 text-sm">
                {t(`admin.verify.${kind}.hint`)}
                {kind === 'agent' && (
                    <>
                        {' '}
                        <a href={FIFA_DIRECTORY} target="_blank" rel="noopener noreferrer" className={linkBtn}>
                            {t('protect.agent.fifa')}
                        </a>
                    </>
                )}
            </p>
            {missingError && (
                <p role="alert" className="bg-alert/10 text-alert mt-2 rounded-[10px] px-3 py-2.5 text-[15px] font-semibold">
                    {t(missingError)}
                </p>
            )}

            <h3 className="mt-4 text-[17px] font-bold">{t('admin.verify.waiting', { count: section.waitingTotal })}</h3>
            {section.waiting.length === 0 ? (
                <p className="bg-soft mt-2 rounded-[10px] px-3 py-2.5 text-[15px]">{t(`admin.verify.${kind}.none`)}</p>
            ) : (
                <ul className="mt-1">
                    {section.waiting.map((item) => {
                        const key = keyOf(item);
                        return (
                            <li key={key} className="border-line flex flex-wrap items-start justify-between gap-3 border-t py-3 first:border-t-0">
                                <div className="min-w-0 flex-1 basis-72">
                                    <Facts item={item} />
                                    {item.kind === 'club' && (
                                        <Documents docs={item.documents ?? []} busy={busy} errors={errors} onDocument={onDocument} />
                                    )}
                                    <WaitingNote item={item} />
                                    <FieldError message={errors[key] || undefined} />
                                </div>
                                <div className="flex flex-wrap gap-2">
                                    <button
                                        type="button"
                                        className={btnPitch}
                                        disabled={busy}
                                        aria-describedby={`admin-item-${key}`}
                                        onClick={() => onDecide(item, yes)}
                                    >
                                        {t(`admin.verify.${subject}.${yes}`)}
                                    </button>
                                    <button
                                        type="button"
                                        className={btnGhost}
                                        disabled={busy}
                                        aria-describedby={`admin-item-${key}`}
                                        onClick={() => onDecide(item, no)}
                                    >
                                        {t(`admin.verify.${subject}.${no}`)}
                                    </button>
                                </div>
                            </li>
                        );
                    })}
                </ul>
            )}
            {section.waitingTotal > section.waiting.length && (
                <p className="text-mute mt-2 text-sm">{t('admin.verify.first', { shown: number(options.maxWaiting) })}</p>
            )}

            <details className="mt-3">
                <summary className="text-pitch-2 dark:text-sun min-h-11 cursor-pointer py-2.5 font-semibold">
                    {t('admin.verify.decided', { count: section.decided.length })}
                </summary>
                {section.decided.length === 0 ? (
                    <p className="text-mute mt-1 text-sm">{t('admin.verify.decided_none')}</p>
                ) : (
                    <ul className="mt-1">
                        {section.decided.map((item) => {
                            const key = keyOf(item);
                            return (
                                <li key={key} className="border-line flex flex-wrap items-start justify-between gap-3 border-t py-3 first:border-t-0">
                                    <div className="min-w-0 flex-1 basis-72">
                                        <Facts item={item} brief />
                                        <DecidedNote item={item} />
                                        <FieldError message={errors[key] || undefined} />
                                    </div>
                                    <button
                                        type="button"
                                        className={btnGhost}
                                        disabled={busy}
                                        aria-describedby={`admin-item-${key}`}
                                        onClick={() => onDecide(item, 'undo')}
                                    >
                                        {t('admin.undo.button')}
                                    </button>
                                </li>
                            );
                        })}
                    </ul>
                )}
                <p className="text-mute mt-2 text-[13px]">{t('admin.verify.decided_hint', { shown: number(options.maxDecided) })}</p>
            </details>
        </section>
    );
}

/** What the admin checks about an item (brief: in the decided list, without the longer facts). */
function Facts({ item, brief = false }: { item: Item; brief?: boolean }) {
    const t = useT();
    const label = useLabels();
    const joined = (...parts: (string | null | undefined)[]) => parts.filter(Boolean).join(' · ');
    const typed = (text: string | null | undefined) => (text ? isolate(text) : '');

    const rows: [string, string][] = [];
    const add = (key: string, value: string | null | undefined) => {
        if (value) rows.push([key, value]);
    };

    if (item.kind === 'club') {
        add('admin.facts.level', joined(item.level ? label.level(item.level) : '', typed(item.league)));
        add('admin.facts.federation', typed(item.federation));
        add('admin.facts.place', joined(typed(item.city), label.country(item.country)));
        if (!brief) add('admin.facts.website', typed(item.website));
    } else {
        add('admin.facts.account', joined(typed(item.account), item.email ? isolate(item.email) : ''));
        if (item.kind === 'agent') {
            add('admin.facts.licence', joined(typed(item.licence), typed(item.licence_body)));
            add('admin.facts.country', label.country(item.country));
        } else if (item.kind === 'coach') {
            add('admin.facts.licence', typed(item.licence));
            add('admin.facts.country', label.country(item.country));
            if (!brief) add('admin.facts.current_club', typed(item.current_club));
        } else if (item.kind === 'photographer') {
            add('admin.facts.place', joined(typed(item.city), label.country(item.country)));
            if (!brief) add('admin.facts.services', (item.services ?? []).map((s) => t(`photo_services.${s}`)).join(', '));
        } else {
            add('admin.facts.sponsor_kind', item.sponsor_kind ? t(`sponsor_kinds.${item.sponsor_kind}`) : '');
            add('admin.facts.country', label.country(item.country));
            if (!brief) add('admin.facts.offer', typed(item.offer));
        }
    }

    return (
        <div id={`admin-item-${item.kind}-${item.id}`}>
            <p className="flex flex-wrap items-center gap-2">
                <b className="text-[17px] break-words" dir="auto">
                    {item.name}
                </b>
                {item.kind === 'club' && item.level === 'academy' && <span className={tag}>{t('roles.academy')}</span>}
                {item.kind === 'club' && item.is_womens && <span className={tag}>{t('admin.facts.womens')}</span>}
                {item.kind !== 'club' && item.listed === false && <span className={tag}>{t('admin.facts.not_listed')}</span>}
            </p>
            {rows.length > 0 && (
                <dl className="mt-1 grid grid-cols-1 gap-x-3 text-sm sm:grid-cols-[max-content_minmax(0,1fr)] sm:gap-y-0.5">
                    {rows.map(([key, value]) => (
                        <div key={key} className="contents">
                            <dt className="text-mute">{t(key)}</dt>
                            <dd className="mb-1 break-words sm:mb-0">{value}</dd>
                        </div>
                    ))}
                </dl>
            )}
            {item.kind === 'club' && !brief && (
                <>
                    <p className="text-mute mt-2 text-sm">{t('admin.facts.members')}</p>
                    {(item.members ?? []).length === 0 ? (
                        <p className="text-sm">{t('admin.facts.no_members')}</p>
                    ) : (
                        <ul className="text-sm">
                            {(item.members ?? []).map((m) => (
                                <li key={m.email} className="break-words">
                                    {joined(isolate(m.name), isolate(m.email), t(`admin.facts.member_role.${m.role}`))}
                                </li>
                            ))}
                        </ul>
                    )}
                </>
            )}
        </div>
    );
}

/** Under a waiting item: since when, and a decision taken back (or a licence / name changed since a decision). */
function WaitingNote({ item }: { item: Item }) {
    const t = useT();
    const { intl } = useLocale();
    const date = (d: string | null | undefined) => (d ? shortDate(d, intl) : '');
    const d = item.decision;
    const parts = [
        item.since ? t(item.kind === 'club' ? 'admin.verify.since_club' : 'admin.verify.since_profile', { date: date(item.since) }) : '',
        d?.decision === 'undone'
            ? d.by
                ? t('admin.verify.undone_by', { date: date(d.on), name: isolate(d.by) })
                : t('admin.verify.undone', { date: date(d.on) })
            : '',
        d?.decision === 'changed' ? t(`admin.verify.changed_${subjectOf(item.kind)}`, { date: date(d.on) }) : '',
        // Refused, then the club's staff sent a new proof document (decisions.md 2026-12-31).
        d?.decision === 'resent'
            ? d.by
                ? t('admin.verify.resent_by', { date: date(d.on), name: isolate(d.by) })
                : t('admin.verify.resent', { date: date(d.on) })
            : '',
    ].filter(Boolean);
    if (parts.length === 0) return null;

    return (
        <div className="text-mute mt-1.5 text-[13px]">
            <p>{parts.join(' · ')}</p>
            {d?.decision === 'resent' && d.reason && (
                <p className="mt-0.5 [overflow-wrap:anywhere]">
                    {t('admin.reason.shown')} <span dir="auto">{d.reason}</span>
                </p>
            )}
        </div>
    );
}

/** Under a decided item: the state, who decided and when, and the reason given. */
function DecidedNote({ item }: { item: Item }) {
    const t = useT();
    const d = item.decision;
    const good = item.state === 'verified' || item.state === 'checked';

    return (
        <div className="mt-1.5 flex flex-col items-start">
            <span className={cn(tag, good ? 'bg-pitch text-white' : 'bg-alert/15 text-alert')}>
                {t(`admin.state.${subjectOf(item.kind)}_${item.state}`)}
            </span>
            <DecisionLine on={d?.on ?? null} by={d?.by ?? null} reason={d?.reason} />
        </div>
    );
}

/** The popup of every decision: a confirmation (verify, checked, undo) or a reason (refuse, not confirmed). */
function DecisionPopup({
    pending,
    limits,
    onSubmit,
    onClose,
}: {
    pending: Pending | null;
    limits: { minReason: number; maxReason: number };
    onSubmit: (reason: string | null, done: DecisionDone) => void;
    onClose: () => void;
}) {
    const t = useT();
    const item = pending?.item;
    const decision = pending?.decision ?? 'verify';
    const subject = item ? subjectOf(item.kind) : 'club';
    const name = item ? isolate(item.name) : '';
    const needsReason = decision === 'refuse' || decision === 'not_confirmed';

    let title = '';
    let text = '';
    let confirm = '';
    if (item && decision === 'undo') {
        title = t('admin.undo.title', { name });
        // A club losing its verification also loses its published offers (Q11).
        text = t(
            item.kind === 'club' ? (item.state === 'verified' ? 'admin.undo.club_verified' : 'admin.undo.club_refused') : `admin.undo.${subject}`,
        );
        confirm = t('admin.undo.confirm');
    } else if (item) {
        title = t(`admin.verify.${subject}.${decision}_title`, { name });
        text = t(`admin.verify.${subject}.${decision}_text`);
        confirm = t(`admin.verify.${subject}.${decision}_send`);
    }

    return (
        <DecisionDialog
            open={pending !== null}
            title={title}
            text={text}
            reasonHint={needsReason ? t(subject === 'club' ? 'admin.reason.hint_club' : 'admin.reason.hint_member') : undefined}
            confirmLabel={confirm}
            danger={needsReason || decision === 'undo'}
            limits={limits}
            onSubmit={onSubmit}
            onClose={onClose}
        />
    );
}

/** Colours of a document's state tag. */
const DOC_TAG: Record<DocState, string> = {
    pending: 'bg-sun/40 text-ink',
    approved: 'bg-pitch text-white',
    rejected: 'bg-alert/15 text-alert',
};

/**
 * A waiting club's proof documents (decisions.md 2026-12-29): each opens in a new tab by its id (the private file is
 * streamed by ClubDocumentsController), shows the team's decision, and is accepted, refused with a reason (the club's
 * staff read it) or taken back. The club's verification stays the team's final step (note under the list).
 */
function Documents({
    docs,
    busy,
    errors,
    onDocument,
}: {
    docs: ClubDoc[];
    busy: boolean;
    errors: Record<string, string>;
    onDocument: (doc: ClubDoc, decision: DocDecision) => void;
}) {
    const t = useT();
    const { intl } = useLocale();
    const date = (d: string | null) => (d ? shortDate(d, intl) : '');

    return (
        <div className="mt-2">
            <p className="text-mute text-sm">{t('admin.facts.documents')}</p>
            {docs.length === 0 ? (
                <p className="text-sm">{t('admin.facts.no_documents')}</p>
            ) : (
                <>
                    <ul className="mt-1 flex flex-col gap-2">
                        {docs.map((d) => {
                            const describedBy = `admin-doc-${d.id}`;
                            return (
                                <li key={d.id} className="border-line rounded-[10px] border p-2.5 text-sm">
                                    <p id={describedBy} className="[overflow-wrap:anywhere]">
                                        {[
                                            t(`club_document_types.${d.type}`),
                                            d.name ? isolate(d.name) : '',
                                            d.uploaded_on ? t('admin.facts.sent_on', { date: date(d.uploaded_on) }) : '',
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </p>
                                    <div className="mt-1.5 flex flex-wrap items-center gap-x-3 gap-y-1.5">
                                        <span className={cn(tag, DOC_TAG[d.decision])}>{t(`club_documents.state.${d.decision}`)}</span>
                                        {d.missing ? (
                                            <span className="text-alert font-semibold">{t('club_documents.missing')}</span>
                                        ) : (
                                            <NewTabLink
                                                href={route('club_documents.open', d.id)}
                                                newTabLabel={t('compare_offers.new_tab')}
                                                className={cn(linkBtn, 'inline-flex min-h-11 items-center')}
                                                aria-describedby={describedBy}
                                            >
                                                {t('club_documents.open')}
                                            </NewTabLink>
                                        )}
                                    </div>
                                    {d.decision !== 'pending' && <DecisionLine on={d.decided_on} by={d.decided_by} reason={d.reason} />}
                                    <div className="mt-2 flex flex-wrap gap-2">
                                        {d.decision === 'pending' ? (
                                            <>
                                                {!d.missing && (
                                                    <button
                                                        type="button"
                                                        className={btnPitch}
                                                        disabled={busy}
                                                        aria-describedby={describedBy}
                                                        onClick={() => onDocument(d, 'accept')}
                                                    >
                                                        {t('club_documents.accept')}
                                                    </button>
                                                )}
                                                <button
                                                    type="button"
                                                    className={btnGhost}
                                                    disabled={busy}
                                                    aria-describedby={describedBy}
                                                    onClick={() => onDocument(d, 'refuse')}
                                                >
                                                    {t('club_documents.refuse')}
                                                </button>
                                            </>
                                        ) : (
                                            <button
                                                type="button"
                                                className={btnGhost}
                                                disabled={busy}
                                                aria-describedby={describedBy}
                                                onClick={() => onDocument(d, 'undo')}
                                            >
                                                {t('admin.undo.button')}
                                            </button>
                                        )}
                                    </div>
                                    <FieldError message={errors[`doc-${d.id}`] || undefined} />
                                </li>
                            );
                        })}
                    </ul>
                    <p className="text-mute mt-1 text-[13px]">{t('admin.facts.documents_note')}</p>
                </>
            )}
        </div>
    );
}

/** The popup of a document decision: accept (confirmation), refuse (a reason the club's staff read) or undo. */
function DocumentPopup({
    pending,
    limits,
    onSubmit,
    onClose,
}: {
    pending: DocPending | null;
    limits: { minReason: number; maxReason: number };
    onSubmit: (reason: string | null, done: DecisionDone) => void;
    onClose: () => void;
}) {
    const t = useT();
    const doc = pending?.doc;
    const decision = pending?.decision ?? 'accept';
    const name = doc ? isolate(doc.name || t(`club_document_types.${doc.type}`)) : '';

    return (
        <DecisionDialog
            open={pending !== null}
            title={doc ? t(`club_documents.${decision}_title`, { name }) : ''}
            text={doc ? t(`club_documents.${decision}_text`) : ''}
            reasonHint={decision === 'refuse' ? t('club_documents.reason_hint') : undefined}
            confirmLabel={decision === 'undo' ? t('admin.undo.confirm') : t(`club_documents.${decision}_send`)}
            danger={decision !== 'accept'}
            limits={limits}
            onSubmit={onSubmit}
            onClose={onClose}
        />
    );
}
