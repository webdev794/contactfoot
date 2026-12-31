import { AdminShell, DecisionDialog, DecisionLine, isolate, sub, tag, type AdminFrame, type DecisionDone } from '@/components/admin/admin-shell';
import { linkBtn, panel } from '@/components/network/directory';
import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { FieldError } from '@/components/passport/fields';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { cn } from '@/lib/utils';
import { Link, router } from '@inertiajs/react';
import { shortDate } from '@shared/i18n';
import { useState } from 'react';

/**
 * Administration › Requests (part 3b, decisions.md 2026-12-24): plan requests, Player Pro gift requests, Photographer Pro
 * requests and sponsors' pack requests (AdminRequests, 2026-12-31), newest first, with type and status filters. The team
 * marks a request contacted or closed with a note kept for the team (no payment, the member's plan never changes); the
 * member sees only the status on Plans (a sponsor: on Sponsors).
 * The latest decisions are listed below with Undo. Never an email, phone or date of birth: "Find this account" opens the
 * Accounts tab's search by name.
 */
type RequestType = 'plan' | 'gift' | 'photographer' | 'sponsor';
type Status = 'waiting' | 'contacted' | 'closed';
type Filter = 'open' | 'waiting' | 'contacted' | 'closed' | 'all';

interface Row {
    key: string;
    type: RequestType;
    id: number;
    version: string;
    requested_at: string | null;
    status: Status;
    status_at: string | null;
    member: { name: string | null; role: string; suspended: boolean } | null;
    plan?: string;
    period?: string;
    months?: number;
    /** A gift: the giver's child (first name only while the link counts) or another player as typed. */
    recipient?: { kind: 'child' | 'other'; name: string | null; link_counts: boolean };
    studio?: { name: string | null; city: string | null; country: string | null; listed: boolean };
    /** A sponsor pack (sponsor_packs code) and the sponsor's programme as typed. */
    pack?: string;
    brand?: { name: string | null; kind: string | null; country: string | null; listed: boolean };
    last: { decision: string; on: string | null; by: string | null; reason: string | null } | null;
}

interface Decided {
    id: number;
    decision: 'contacted' | 'closed' | 'undone';
    type: RequestType;
    member: string | null;
    gone: boolean;
    on: string | null;
    by: string | null;
    reason: string | null;
    undo: boolean;
}

interface Props extends AdminFrame {
    filters: { type: RequestType | null; status: Filter };
    requests: { rows: Row[]; total: number; types: Record<RequestType, number>; statuses: Record<Filter, number> };
    decided: Decided[];
    options: { maxReason: number; minReason: number; maxRows: number; maxDecided: number };
}

type Pending = { kind: 'decide'; row: Row; decision: 'contacted' | 'closed' } | { kind: 'undo'; decision: Decided };

const TYPES: RequestType[] = ['plan', 'gift', 'photographer', 'sponsor'];
const FILTERS: Filter[] = ['open', 'waiting', 'contacted', 'closed', 'all'];

const chip = (on: boolean) =>
    cn(
        'inline-flex min-h-11 items-center gap-1.5 rounded-full border px-3.5 text-sm font-semibold',
        on ? 'bg-pitch border-pitch text-white' : 'border-line hover:border-pitch-2',
    );

export default function AdminRequests(props: Props) {
    const t = useT();
    const { number } = useLocale();
    const { filters, requests, decided, options } = props;
    const [pending, setPending] = useState<Pending | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const memberName = (name: string | null | undefined) => isolate(name ?? t('messages.deleted_user'));
    const href = (type: RequestType | null, status: Filter) =>
        route('admin.requests', { ...(type ? { type } : {}), ...(status !== 'open' ? { status } : {}) });

    const send = (p: Pending, reason: string | null, done: DecisionDone) => {
        const key = p.kind === 'decide' ? p.row.key : `decided-${p.decision.id}`;
        setErrors((e) => ({ ...e, [key]: '' }));
        const url =
            p.kind === 'decide'
                ? route('admin.requests.decide', { type: p.row.type, id: p.row.id })
                : route('admin.requests.undo', { decision: p.decision.id });
        const data = p.kind === 'decide' ? { decision: p.decision, version: p.row.version, reason } : {};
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
                setErrors((all) => ({ ...all, [key]: e.decision ?? e.version ?? Object.values(e)[0] ?? 'admin.errors.changed' }));
            },
            onFinish: () => done.onFinish(),
        });
    };

    const popup = (() => {
        if (!pending) return { title: '', text: '', hint: undefined as string | undefined, confirm: '' };
        if (pending.kind === 'undo') {
            return {
                title: t('admin.undo.title', { name: memberName(pending.decision.member) }),
                text: t('admin.requests.undo_text'),
                hint: undefined,
                confirm: t('admin.undo.confirm'),
            };
        }
        return {
            title: t(`admin.requests.${pending.decision}_title`, { name: memberName(pending.row.member?.name) }),
            // A sponsor sees the status on Sponsors, not on Plans.
            text: t(`admin.requests.${pending.row.type === 'sponsor' ? 'sponsor_' : ''}${pending.decision}_text`),
            hint: t('admin.reason.hint_team'),
            confirm: t(`admin.requests.${pending.decision}`),
        };
    })();

    return (
        <AdminShell tab="requests" frame={props}>
            <section className={panel} aria-labelledby="admin-requests-title">
                <h2 id="admin-requests-title" className={sub}>
                    {t('admin.requests.title')} ({number(requests.total)})
                </h2>
                <p className="text-mute mt-1 max-w-[80ch] text-sm">{t('admin.requests.intro')}</p>
                <nav aria-label={t('admin.requests.filter_type')} className="mt-3">
                    <ul className="flex flex-wrap gap-2">
                        {[null, ...TYPES].map((type) => (
                            <li key={type ?? 'all'}>
                                <Link
                                    href={href(type, filters.status)}
                                    preserveScroll
                                    aria-current={filters.type === type ? 'page' : undefined}
                                    className={chip(filters.type === type)}
                                >
                                    {t(`admin.requests.type.${type ?? 'all'}`)}
                                    <span>({number(type ? requests.types[type] : TYPES.reduce((n, x) => n + requests.types[x], 0))})</span>
                                </Link>
                            </li>
                        ))}
                    </ul>
                </nav>
                <nav aria-label={t('admin.requests.filter_status')} className="mt-2">
                    <ul className="flex flex-wrap gap-2">
                        {FILTERS.map((status) => (
                            <li key={status}>
                                <Link
                                    href={href(filters.type, status)}
                                    preserveScroll
                                    aria-current={filters.status === status ? 'page' : undefined}
                                    className={chip(filters.status === status)}
                                >
                                    {t(`admin.requests.filter.${status}`)}
                                    <span>({number(requests.statuses[status])})</span>
                                </Link>
                            </li>
                        ))}
                    </ul>
                </nav>
            </section>

            <div className="mt-4" aria-live="polite">
                {requests.rows.length === 0 ? (
                    <p className={cn(panel, 'text-mute')}>{t('admin.requests.none')}</p>
                ) : (
                    <ul className="grid grid-cols-1 gap-3">
                        {requests.rows.map((row) => (
                            <li key={row.key} className="min-w-0">
                                <RequestCard
                                    row={row}
                                    error={errors[row.key]}
                                    onDecide={(decision) => setPending({ kind: 'decide', row, decision })}
                                />
                            </li>
                        ))}
                    </ul>
                )}
                {requests.total > requests.rows.length && (
                    <p className="text-mute mt-2 text-sm">{t('admin.requests.first', { shown: number(options.maxRows) })}</p>
                )}
            </div>

            <section className={cn(panel, 'mt-5')} aria-labelledby="admin-requests-decided">
                <h2 id="admin-requests-decided" className={sub}>
                    {t('admin.requests.decided')}
                </h2>
                <p className="text-mute mt-1 text-sm">{t('admin.requests.decided_hint', { shown: number(options.maxDecided) })}</p>
                {decided.length === 0 ? (
                    <p className="text-mute mt-3">{t('admin.requests.decided_none')}</p>
                ) : (
                    <ul className="mt-2">
                        {decided.map((d) => (
                            <li key={d.id} className="border-line flex flex-wrap items-start justify-between gap-2 border-t py-3 first:border-t-0">
                                <div className="min-w-0 flex-1 basis-72">
                                    <p className="flex flex-wrap items-center gap-2">
                                        <span
                                            className={cn(
                                                tag,
                                                d.decision === 'closed' ? 'bg-soft' : d.decision === 'contacted' ? 'bg-mint text-[#0b5d3b]' : '',
                                            )}
                                        >
                                            {t(`admin.requests.decision.${d.decision}`)}
                                        </span>
                                        <span className="min-w-0 [overflow-wrap:anywhere]">
                                            {t('admin.requests.decided_line', {
                                                name: memberName(d.member),
                                                type: t(`admin.requests.type.${d.type}`),
                                            })}
                                        </span>
                                        {d.gone && <span className="text-mute text-sm">{t('admin.requests.gone')}</span>}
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
                reasonHint={popup.hint}
                confirmLabel={popup.confirm}
                limits={options}
                onSubmit={(reason, done) => pending && send(pending, reason, done)}
                onClose={() => setPending(null)}
            />
        </AdminShell>
    );
}

function RequestCard({ row, error, onDecide }: { row: Row; error?: string; onDecide: (decision: 'contacted' | 'closed') => void }) {
    const t = useT();
    const { intl } = useLocale();
    const label = useLabels();
    const titleId = `admin-request-${row.key}`;
    const name = row.member?.name ?? t('messages.deleted_user');
    const date = (iso: string | null) => (iso ? shortDate(iso, intl) : '');

    const what = (() => {
        if (row.type === 'plan') {
            return t('admin.requests.plan_line', { plan: t(`plans.${row.plan}`), period: t(`plan_periods.${row.period}`) });
        }
        if (row.type === 'gift') {
            return t('admin.requests.gift_line', { length: t('pricing.gift.length', { count: row.months ?? 0 }) });
        }
        if (row.type === 'sponsor') {
            return t('admin.requests.pack_line', { pack: t(`sponsor_packs.${row.pack}`), price: t(`sponsors.price.${row.pack}`) });
        }
        return t('plans.photographer_pro');
    })();

    const recipient = (() => {
        const r = row.recipient;
        if (!r) return null;
        if (r.kind === 'other') return t('admin.requests.gift_other', { name: isolate(r.name ?? '') });
        return r.link_counts && r.name ? t('admin.requests.gift_child', { name: isolate(r.name) }) : t('admin.requests.gift_child_hidden');
    })();

    return (
        <article className={cn(panel, 'flex min-w-0 flex-col gap-2')} aria-labelledby={titleId}>
            <p className="flex flex-wrap items-center gap-2">
                <span className={cn(tag, row.status === 'waiting' ? 'bg-sun/60' : row.status === 'contacted' ? 'bg-mint text-[#0b5d3b]' : 'bg-soft')}>
                    {t(`admin.requests.state.${row.status}`)}
                </span>
                <span className={tag}>{t(`admin.requests.type.${row.type}`)}</span>
            </p>
            <h3 id={titleId} className="text-[19px] leading-tight [overflow-wrap:anywhere]" dir="auto">
                {name}
            </h3>
            {row.member && (
                <p className="text-mute text-sm">
                    {[t(`roles.${row.member.role}`), row.member.suspended ? t('admin.accounts.status.suspended') : ''].filter(Boolean).join(' · ')}
                </p>
            )}
            <p className="font-semibold">{what}</p>
            {recipient && <p className="text-sm [overflow-wrap:anywhere]">{recipient}</p>}
            {row.studio && (
                <p className="text-sm [overflow-wrap:anywhere]">
                    {t('admin.requests.studio', {
                        name: isolate(row.studio.name ?? ''),
                        place: isolate([row.studio.city, label.country(row.studio.country)].filter(Boolean).join(', ')),
                    })}
                    {!row.studio.listed && <span className="text-mute block">{t('admin.requests.not_listed')}</span>}
                </p>
            )}
            {row.brand && (
                <p className="text-sm [overflow-wrap:anywhere]">
                    {t('admin.requests.brand', {
                        name: isolate(row.brand.name ?? ''),
                        kind: row.brand.kind ? t(`sponsor_kinds.${row.brand.kind}`) : '',
                        country: label.country(row.brand.country),
                    })}
                    {!row.brand.listed && <span className="text-mute block">{t('admin.requests.not_listed_sponsor')}</span>}
                </p>
            )}
            <p className="text-mute text-sm">
                {t('admin.requests.asked', { date: date(row.requested_at) })}
                {row.status !== 'waiting' && row.status_at && ` · ${t(`admin.requests.since.${row.status}`, { date: date(row.status_at) })}`}
            </p>
            {row.last && (
                <div className="text-sm">
                    <span className={cn(tag, 'bg-soft')}>{t(`admin.requests.decision.${row.last.decision}`)}</span>
                    <DecisionLine on={row.last.on} by={row.last.by} reason={row.last.reason} />
                </div>
            )}
            <FieldError message={error || undefined} />
            <div className="flex flex-wrap items-center gap-2">
                {row.status !== 'contacted' && (
                    <button type="button" className={btnPitch} aria-describedby={titleId} onClick={() => onDecide('contacted')}>
                        {t('admin.requests.contacted')}
                    </button>
                )}
                {row.status !== 'closed' && (
                    <button type="button" className={btnGhost} aria-describedby={titleId} onClick={() => onDecide('closed')}>
                        {t('admin.requests.closed')}
                    </button>
                )}
                {row.member?.name && (
                    <Link href={route('admin.accounts', { q: row.member.name })} className={cn(linkBtn, 'inline-flex min-h-11 items-center')}>
                        {t('admin.requests.find_account')}
                    </Link>
                )}
            </div>
        </article>
    );
}
