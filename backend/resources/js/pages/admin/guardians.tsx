import { AdminShell, DecisionDialog, DecisionLine, isolate, sub, tag, type AdminFrame, type DecisionDone } from '@/components/admin/admin-shell';
import { linkBtn, panel } from '@/components/network/directory';
import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { FieldError } from '@/components/passport/fields';
import { useLocale, useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { Link, router } from '@inertiajs/react';
import { relativeTime, shortDate } from '@shared/i18n';
import { useState } from 'react';

/**
 * Administration › Guardian links (part 2a, decisions.md 2026-12-24): parent or guardian links on hold after a report
 * (AdminGuardians), the longest waiting first: the two sides, since when, the reports behind the hold, and Release or End
 * link with a reason kept for the team (the child and the guardian learn the result, not the reason). The latest
 * decisions are listed below; a release can be undone.
 */
interface Person {
    name: string | null;
    role: string;
    status: 'active' | 'suspended';
    age: number | null;
}

interface LinkReport {
    id: number;
    type: string;
    status: 'open' | 'reviewing' | 'resolved' | 'dismissed';
    at: string | null;
    anonymous: boolean;
    by: { name: string | null; role: string | null } | null;
    details: string | null;
    about: 'link' | 'conversation' | 'account' | 'other';
    by_child: boolean;
    /** Another parent or guardian of the child reported the link (Contactfoot Protect). */
    by_parent: boolean;
}

interface Held {
    id: number;
    version: string;
    on_hold_since: string | null;
    linked_since: string | null;
    held_by: 'report' | 'team';
    child: Person | null;
    guardian: Person | null;
    reports: LinkReport[];
    last: { decision: string; on: string | null; by: string | null; reason: string | null } | null;
}

interface Decided {
    id: number;
    decision: 'released' | 'ended' | 'undone';
    child: string | null;
    guardian: string | null;
    on: string | null;
    by: string | null;
    reason: string | null;
    undo: boolean;
}

interface Props extends AdminFrame {
    held: { links: Held[]; total: number };
    decided: Decided[];
    options: { maxReason: number; minReason: number; maxHeld: number; maxDecided: number };
}

type Pending = { kind: 'decide'; link: Held; decision: 'release' | 'end' } | { kind: 'undo'; decision: Decided };

export default function AdminGuardians(props: Props) {
    const t = useT();
    const { number } = useLocale();
    const { held, decided, options } = props;
    const [pending, setPending] = useState<Pending | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const deleted = t('messages.deleted_user');
    const names = (child: string | null | undefined, guardian: string | null | undefined) => ({
        child: isolate(child ?? deleted),
        guardian: isolate(guardian ?? deleted),
    });

    /** Sends the popup's decision. A refused reason stays in the popup; anything else (changed meanwhile…) shows on the link. */
    const send = (p: Pending, reason: string | null, done: DecisionDone) => {
        const key = p.kind === 'decide' ? `link-${p.link.id}` : `decided-${p.decision.id}`;
        setErrors((e) => ({ ...e, [key]: '' }));
        const url =
            p.kind === 'decide' ? route('admin.guardians.decide', { link: p.link.id }) : route('admin.guardians.undo', { decision: p.decision.id });
        const data = p.kind === 'decide' ? { decision: p.decision, version: p.link.version, reason } : {};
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
        if (!pending) return { title: '', text: '', hint: undefined as string | undefined, confirm: '', danger: false };
        if (pending.kind === 'undo') {
            return {
                title: t('admin.guardians.undo_title', names(pending.decision.child, pending.decision.guardian)),
                text: t('admin.guardians.undo_text'),
                hint: undefined,
                confirm: t('admin.undo.confirm'),
                danger: false,
            };
        }
        const { link, decision } = pending;
        return {
            title: t(`admin.guardians.${decision}_title`, names(link.child?.name, link.guardian?.name)),
            text: t(`admin.guardians.${decision}_text`),
            hint: t('admin.reason.hint_team'),
            confirm: t(`admin.guardians.${decision}`),
            danger: decision === 'end',
        };
    })();

    return (
        <AdminShell tab="guardians" frame={props}>
            <section className={panel} aria-labelledby="admin-guardians-title">
                <h2 id="admin-guardians-title" className={sub}>
                    {t('admin.guardians.title')} ({number(held.total)})
                </h2>
                <p className="text-mute mt-1 max-w-[80ch] text-sm">{t('admin.guardians.intro')}</p>
            </section>

            <div className="mt-4" aria-live="polite">
                {held.links.length === 0 ? (
                    <p className={cn(panel, 'text-mute')}>{t('admin.guardians.none')}</p>
                ) : (
                    <ul className="flex flex-col gap-3">
                        {held.links.map((link) => (
                            <li key={link.id}>
                                <HeldCard
                                    link={link}
                                    error={errors[`link-${link.id}`]}
                                    onDecide={(decision) => setPending({ kind: 'decide', link, decision })}
                                />
                            </li>
                        ))}
                    </ul>
                )}
                {held.total > held.links.length && (
                    <p className="text-mute mt-2 text-sm">{t('admin.guardians.first', { shown: number(options.maxHeld) })}</p>
                )}
            </div>

            <section className={cn(panel, 'mt-5')} aria-labelledby="admin-guardians-decided">
                <h2 id="admin-guardians-decided" className={sub}>
                    {t('admin.guardians.decided')}
                </h2>
                <p className="text-mute mt-1 text-sm">{t('admin.guardians.decided_hint', { shown: number(options.maxDecided) })}</p>
                {decided.length === 0 ? (
                    <p className="text-mute mt-3">{t('admin.guardians.decided_none')}</p>
                ) : (
                    <ul className="mt-2">
                        {decided.map((d) => (
                            <li key={d.id} className="border-line flex flex-wrap items-start justify-between gap-2 border-t py-3 first:border-t-0">
                                <div className="min-w-0 flex-1 basis-72">
                                    <p className="flex flex-wrap items-center gap-2">
                                        <span
                                            className={cn(
                                                tag,
                                                d.decision === 'ended'
                                                    ? 'bg-alert/15 text-alert'
                                                    : d.decision === 'released'
                                                      ? 'bg-mint text-[#0b5d3b]'
                                                      : 'bg-soft',
                                            )}
                                        >
                                            {t(`admin.guardians.decision.${d.decision}`)}
                                        </span>
                                        <span className="min-w-0 break-words">{t('admin.guardians.pair', names(d.child, d.guardian))}</span>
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
                danger={popup.danger}
                limits={options}
                onSubmit={(reason, done) => pending && send(pending, reason, done)}
                onClose={() => setPending(null)}
            />
        </AdminShell>
    );
}

function HeldCard({ link, error, onDecide }: { link: Held; error?: string; onDecide: (decision: 'release' | 'end') => void }) {
    const t = useT();
    const { locale, intl, number } = useLocale();
    const titleId = `admin-link-${link.id}`;
    const deleted = t('messages.deleted_user');

    const side = (label: string, p: Person | null) => (
        <div className="min-w-0">
            <p className="text-mute text-[13px] font-semibold">{label}</p>
            <p className="font-semibold break-words" dir="auto">
                {p?.name ?? deleted}
            </p>
            {p && (
                <p className="text-mute text-sm">
                    {[
                        t(`roles.${p.role}`),
                        p.age !== null ? t('admin.guardians.age', { age: number(p.age) }) : t('admin.guardians.no_age'),
                        p.status === 'suspended' ? t('admin.accounts.status.suspended') : '',
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                </p>
            )}
        </div>
    );

    return (
        <article className={cn(panel, 'flex flex-col gap-3')} aria-labelledby={titleId}>
            <h3 id={titleId} className="text-[19px] leading-tight break-words">
                {t('admin.guardians.pair', { child: isolate(link.child?.name ?? deleted), guardian: isolate(link.guardian?.name ?? deleted) })}
            </h3>
            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                {side(t('admin.guardians.child'), link.child)}
                {side(t('admin.guardians.guardian'), link.guardian)}
            </div>
            <p className="text-sm">
                {[
                    link.linked_since ? t('admin.guardians.linked_since', { date: shortDate(link.linked_since, intl) }) : '',
                    link.on_hold_since ? t('admin.guardians.on_hold_since', { date: shortDate(link.on_hold_since, intl) }) : '',
                ]
                    .filter(Boolean)
                    .join(' · ')}
            </p>
            {link.held_by === 'team' && <p className="text-mute text-sm">{t('admin.guardians.held_by_team')}</p>}

            {link.reports.length === 0 ? (
                <p className="text-mute text-sm">{t('admin.guardians.no_reports')}</p>
            ) : (
                <ul className="flex flex-col gap-2">
                    {link.reports.map((r) => (
                        <li key={r.id} className="bg-soft/60 rounded-[10px] px-3 py-2 text-sm">
                            <p className="flex flex-wrap items-center gap-x-2 gap-y-1">
                                <b>{t(`report_types.${r.type}`)}</b>
                                <span className="text-mute">{t(`admin.guardians.about.${r.about}`)}</span>
                                <span className="text-mute">· {t(`admin.reports.report_state.${r.status}`)}</span>
                                {r.at && <span className="text-mute">· {relativeTime(r.at, locale)}</span>}
                            </p>
                            <p className="text-mute">
                                {r.by_child
                                    ? t('admin.guardians.by_child')
                                    : r.by_parent && r.by?.name
                                      ? t('admin.guardians.by_parent', { name: isolate(r.by.name) })
                                      : r.anonymous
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
                            {r.about === 'conversation' && (
                                <Link href={route('admin.reports', { type: 'conversations' })} className={cn(linkBtn, 'mt-1 inline-block')}>
                                    {t('admin.guardians.conversation_note')}
                                </Link>
                            )}
                        </li>
                    ))}
                </ul>
            )}

            {link.last && (
                <div className="text-sm">
                    <span className={cn(tag, 'bg-soft')}>{t(`admin.guardians.decision.${link.last.decision}`)}</span>
                    <DecisionLine on={link.last.on} by={link.last.by} reason={link.last.reason} />
                </div>
            )}

            <FieldError message={error || undefined} />
            <div className="flex flex-wrap gap-2">
                <button type="button" className={btnPitch} aria-describedby={titleId} onClick={() => onDecide('release')}>
                    {t('admin.guardians.release')}
                </button>
                <button type="button" className={btnGhost} aria-describedby={titleId} onClick={() => onDecide('end')}>
                    {t('admin.guardians.end')}
                </button>
            </div>
        </article>
    );
}
