import { AdminShell, DecisionDialog, DecisionLine, isolate, sub, tag, type AdminFrame, type DecisionDone } from '@/components/admin/admin-shell';
import { panel } from '@/components/network/directory';
import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { FieldError } from '@/components/passport/fields';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { cn } from '@/lib/utils';
import { router } from '@inertiajs/react';
import { shortDate } from '@shared/i18n';
import { useState } from 'react';

/**
 * Administration › Contract status (part 3b, decisions.md 2026-12-24): Data › Free agents lists a player once the club of
 * their latest season confirmed the contract status they declared. When that club is not on Contactfoot (or two verified
 * clubs share its name), the team confirms here, or rejects with a reason the player reads (AdminContracts). Waiting
 * first; the latest decisions below with Undo (waiting again). Never email, phone or date of birth (age only).
 */
interface Row {
    id: number;
    version: string;
    name: string;
    position: string | null;
    age: number | null;
    country: string | null;
    club: string | null;
    why: 'not_found' | 'ambiguous' | null;
    state: 'waiting' | 'confirmed' | 'rejected';
    free_agent: boolean;
    declared_months: number | null;
    declared_on: string | null;
    decided_on: string | null;
    last: { decision: string; on: string | null; by: string | null; reason: string | null } | null;
}

interface Decided {
    id: number;
    decision: 'confirmed' | 'rejected' | 'undone';
    player: string | null;
    on: string | null;
    by: string | null;
    reason: string | null;
    undo: boolean;
}

interface Props extends AdminFrame {
    contracts: { rows: Row[]; waiting: number; total: number };
    decided: Decided[];
    options: { maxReason: number; minReason: number; maxRows: number; maxDecided: number };
}

type Pending = { kind: 'decide'; row: Row; decision: 'confirm' | 'reject' } | { kind: 'undo'; decision: Decided };

export default function AdminContracts(props: Props) {
    const t = useT();
    const { number } = useLocale();
    const { contracts, decided, options } = props;
    const [pending, setPending] = useState<Pending | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const playerName = (name: string | null | undefined) => isolate(name ?? t('messages.deleted_user'));

    const send = (p: Pending, reason: string | null, done: DecisionDone) => {
        const key = p.kind === 'decide' ? `row-${p.row.id}` : `decided-${p.decision.id}`;
        setErrors((e) => ({ ...e, [key]: '' }));
        const url =
            p.kind === 'decide' ? route('admin.contracts.decide', { player: p.row.id }) : route('admin.contracts.undo', { decision: p.decision.id });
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
        if (!pending) return { title: '', text: '', hint: undefined as string | undefined, confirm: '', danger: false };
        if (pending.kind === 'undo') {
            return {
                title: t('admin.undo.title', { name: playerName(pending.decision.player) }),
                text: t('admin.contracts.undo_text'),
                hint: undefined,
                confirm: t('admin.undo.confirm'),
                danger: false,
            };
        }
        const reject = pending.decision === 'reject';
        return {
            title: t(`admin.contracts.${pending.decision}_title`, { name: playerName(pending.row.name) }),
            text: t(`admin.contracts.${pending.decision}_text`),
            hint: reject ? t('admin.reason.hint_member') : undefined,
            confirm: t(`admin.contracts.${pending.decision}`),
            danger: reject,
        };
    })();

    return (
        <AdminShell tab="contracts" frame={props}>
            <section className={panel} aria-labelledby="admin-contracts-title">
                <h2 id="admin-contracts-title" className={sub}>
                    {t('admin.contracts.title')} ({number(contracts.waiting)})
                </h2>
                <p className="text-mute mt-1 max-w-[80ch] text-sm">{t('admin.contracts.intro')}</p>
            </section>

            <div className="mt-4" aria-live="polite">
                {contracts.rows.length === 0 ? (
                    <p className={cn(panel, 'text-mute')}>{t('admin.contracts.none')}</p>
                ) : (
                    <ul className="grid grid-cols-1 gap-3">
                        {contracts.rows.map((row) => (
                            <li key={row.id} className="min-w-0">
                                <ContractCard
                                    row={row}
                                    error={errors[`row-${row.id}`]}
                                    onDecide={(decision) => setPending({ kind: 'decide', row, decision })}
                                />
                            </li>
                        ))}
                    </ul>
                )}
                {contracts.total > contracts.rows.length && (
                    <p className="text-mute mt-2 text-sm">{t('admin.contracts.first', { shown: number(options.maxRows) })}</p>
                )}
            </div>

            <section className={cn(panel, 'mt-5')} aria-labelledby="admin-contracts-decided">
                <h2 id="admin-contracts-decided" className={sub}>
                    {t('admin.contracts.decided')}
                </h2>
                <p className="text-mute mt-1 text-sm">{t('admin.contracts.decided_hint', { shown: number(options.maxDecided) })}</p>
                {decided.length === 0 ? (
                    <p className="text-mute mt-3">{t('admin.contracts.decided_none')}</p>
                ) : (
                    <ul className="mt-2">
                        {decided.map((d) => (
                            <li key={d.id} className="border-line flex flex-wrap items-start justify-between gap-2 border-t py-3 first:border-t-0">
                                <div className="min-w-0 flex-1 basis-72">
                                    <p className="flex flex-wrap items-center gap-2">
                                        <span
                                            className={cn(
                                                tag,
                                                d.decision === 'rejected'
                                                    ? 'bg-alert/15 text-alert'
                                                    : d.decision === 'confirmed'
                                                      ? 'bg-mint text-[#0b5d3b]'
                                                      : 'bg-soft',
                                            )}
                                        >
                                            {t(`admin.contracts.decision.${d.decision}`)}
                                        </span>
                                        <span className="min-w-0 [overflow-wrap:anywhere]" dir="auto">
                                            {d.player ?? t('messages.deleted_user')}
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

function ContractCard({ row, error, onDecide }: { row: Row; error?: string; onDecide: (decision: 'confirm' | 'reject') => void }) {
    const t = useT();
    const { intl } = useLocale();
    const label = useLabels();
    const titleId = `admin-contract-${row.id}`;
    const date = (iso: string | null) => (iso ? shortDate(iso, intl) : '');

    return (
        <article className={cn(panel, 'flex min-w-0 flex-col gap-2')} aria-labelledby={titleId}>
            <p className="flex flex-wrap items-center gap-2">
                <span
                    className={cn(
                        tag,
                        row.state === 'waiting' ? 'bg-sun/60' : row.state === 'confirmed' ? 'bg-mint text-[#0b5d3b]' : 'bg-alert/15 text-alert',
                    )}
                >
                    {t(`admin.contracts.state.${row.state}`)}
                </span>
            </p>
            <h3 id={titleId} className="text-[19px] leading-tight [overflow-wrap:anywhere]" dir="auto">
                {row.name}
            </h3>
            <p className="text-mute text-sm">
                {[label.position(row.position), row.age !== null ? t('talent.card.age', { count: row.age }) : '', label.country(row.country)]
                    .filter(Boolean)
                    .join(' · ')}
            </p>
            <p className="text-sm [overflow-wrap:anywhere]">
                {t('admin.contracts.club', { club: isolate(row.club ?? '') })}
                {row.why && <span className="text-mute block">{t(`admin.contracts.why.${row.why}`)}</span>}
            </p>
            <p className="font-semibold">
                {row.free_agent || row.declared_months === null
                    ? t('free_agents.confirm.declared_free', { date: date(row.declared_on) })
                    : t('free_agents.confirm.declared_months', { count: row.declared_months, date: date(row.declared_on) })}
            </p>
            {row.last && (
                <div className="text-sm">
                    <span className={cn(tag, 'bg-soft')}>{t(`admin.contracts.decision.${row.last.decision}`)}</span>
                    <DecisionLine on={row.last.on} by={row.last.by} reason={row.last.reason} />
                </div>
            )}
            <FieldError message={error || undefined} />
            <div className="flex flex-wrap gap-2">
                {row.state !== 'confirmed' && (
                    <button type="button" className={btnPitch} aria-describedby={titleId} onClick={() => onDecide('confirm')}>
                        {t('admin.contracts.confirm')}
                    </button>
                )}
                {row.state !== 'rejected' && (
                    <button type="button" className={btnGhost} aria-describedby={titleId} onClick={() => onDecide('reject')}>
                        {t('admin.contracts.reject')}
                    </button>
                )}
            </div>
        </article>
    );
}
