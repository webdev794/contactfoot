import { AdminShell, DecisionDialog, DecisionLine, isolate, sub, tag, type AdminFrame, type DecisionDone } from '@/components/admin/admin-shell';
import { panel } from '@/components/network/directory';
import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { FieldError } from '@/components/passport/fields';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { cn } from '@/lib/utils';
import { router } from '@inertiajs/react';
import { relativeTime } from '@shared/i18n';
import { useState } from 'react';

/**
 * Administration › Sponsor texts (part 2b, B84, decisions.md 2026-12-24): new or changed texts of sponsor profiles (brand
 * name and "What players get") wait here before players see them (AdminSponsorTexts), newest first, next to the text
 * players see now and the warnings of the automatic checker (rules, not AI). Approve (players see it at once) or Refuse
 * with a reason the sponsor reads (players keep the previous text). The latest decisions are listed below with Undo.
 */
interface Texts {
    name: string;
    offer: string;
}

interface WaitingText extends Texts {
    id: number;
    version: string;
    sent_at: string | null;
    /** The sponsor account's name (not public). */
    account: string | null;
    kind: string | null;
    country: string | null;
    /** The sponsor chose to show the profile to players. */
    listed: boolean;
    /** What players see now: null when no text was ever approved (the profile is not on the page). */
    approved: (Texts & { on: string | null }) | null;
    /** Signals of the automatic checker (ScamSignals) in the name or the text. */
    warnings: string[];
    /** The team's latest decision on this profile's texts (an earlier version). */
    last: { decision: string; on: string | null; by: string | null; reason: string | null } | null;
}

interface Decided {
    id: number;
    decision: 'approved' | 'refused' | 'undone';
    account: string | null;
    name: string | null;
    offer: string | null;
    on: string | null;
    by: string | null;
    reason: string | null;
    undo: boolean;
}

interface Props extends AdminFrame {
    waitingTexts: { texts: WaitingText[]; total: number };
    decided: Decided[];
    options: { maxReason: number; minReason: number; maxWaiting: number; maxDecided: number };
}

type Pending = { kind: 'decide'; text: WaitingText; decision: 'approve' | 'refuse' } | { kind: 'undo'; decision: Decided };

const decisionTag = (d: string) => (d === 'refused' ? 'bg-alert/15 text-alert' : d === 'approved' ? 'bg-mint text-[#0b5d3b]' : 'bg-soft');

export default function AdminSponsorTexts(props: Props) {
    const t = useT();
    const { number } = useLocale();
    const { waitingTexts, decided, options } = props;
    const [pending, setPending] = useState<Pending | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});

    /** Sends the popup's decision. A refused reason stays in the popup; anything else (changed meanwhile…) shows on the item. */
    const send = (p: Pending, reason: string | null, done: DecisionDone) => {
        const key = p.kind === 'decide' ? `text-${p.text.id}` : `decided-${p.decision.id}`;
        setErrors((e) => ({ ...e, [key]: '' }));
        const url =
            p.kind === 'decide'
                ? route('admin.sponsor_texts.decide', { text: p.text.id })
                : route('admin.sponsor_texts.undo', { decision: p.decision.id });
        const data = p.kind === 'decide' ? { decision: p.decision, version: p.text.version, reason } : {};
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
                title: t('admin.undo.title', { name: isolate(pending.decision.name ?? t('messages.deleted_user')) }),
                text: t('admin.sponsor_texts.undo_text'),
                hint: undefined,
                confirm: t('admin.undo.confirm'),
                danger: false,
            };
        }
        const { text, decision } = pending;
        return {
            title: t(`admin.sponsor_texts.${decision}_title`, { name: isolate(text.name) }),
            text: t(`admin.sponsor_texts.${decision}_text`),
            hint: decision === 'refuse' ? t('admin.sponsor_texts.reason_hint') : undefined,
            confirm: t(`admin.sponsor_texts.${decision}_send`),
            danger: decision === 'refuse',
        };
    })();

    return (
        <AdminShell tab="sponsor_texts" frame={props}>
            <section className={panel} aria-labelledby="admin-sponsor-texts-title">
                <h2 id="admin-sponsor-texts-title" className={sub}>
                    {t('admin.sponsor_texts.title')} ({number(waitingTexts.total)})
                </h2>
                <p className="text-mute mt-1 max-w-[80ch] text-sm">{t('admin.sponsor_texts.intro')}</p>
            </section>

            <div className="mt-4" aria-live="polite">
                {waitingTexts.texts.length === 0 ? (
                    <p className={cn(panel, 'text-mute')}>{t('admin.sponsor_texts.none')}</p>
                ) : (
                    <ul className="flex flex-col gap-3">
                        {waitingTexts.texts.map((text) => (
                            <li key={text.id}>
                                <WaitingCard
                                    text={text}
                                    error={errors[`text-${text.id}`]}
                                    onDecide={(decision) => setPending({ kind: 'decide', text, decision })}
                                />
                            </li>
                        ))}
                    </ul>
                )}
                {waitingTexts.total > waitingTexts.texts.length && (
                    <p className="text-mute mt-2 text-sm">{t('admin.sponsor_texts.first', { shown: number(options.maxWaiting) })}</p>
                )}
            </div>

            <section className={cn(panel, 'mt-5')} aria-labelledby="admin-sponsor-texts-decided">
                <h2 id="admin-sponsor-texts-decided" className={sub}>
                    {t('admin.sponsor_texts.decided')}
                </h2>
                <p className="text-mute mt-1 text-sm">{t('admin.sponsor_texts.decided_hint', { shown: number(options.maxDecided) })}</p>
                {decided.length === 0 ? (
                    <p className="text-mute mt-3">{t('admin.sponsor_texts.decided_none')}</p>
                ) : (
                    <ul className="mt-2">
                        {decided.map((d) => (
                            <li key={d.id} className="border-line flex flex-wrap items-start justify-between gap-2 border-t py-3 first:border-t-0">
                                <div className="min-w-0 flex-1 basis-72">
                                    <p className="flex flex-wrap items-center gap-2">
                                        <span className={cn(tag, decisionTag(d.decision))}>{t(`admin.sponsor_texts.decision.${d.decision}`)}</span>
                                        <b className="min-w-0 break-words" dir="auto">
                                            {d.name ?? t('messages.deleted_user')}
                                        </b>
                                        {d.account && (
                                            <span className="text-mute min-w-0 text-sm break-words">
                                                {t('admin.sponsor_texts.account', { name: isolate(d.account) })}
                                            </span>
                                        )}
                                    </p>
                                    {d.offer && (
                                        <p className="text-mute mt-1 text-sm break-words" dir="auto">
                                            {d.offer}
                                        </p>
                                    )}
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

function WaitingCard({ text, error, onDecide }: { text: WaitingText; error?: string; onDecide: (decision: 'approve' | 'refuse') => void }) {
    const t = useT();
    const { locale } = useLocale();
    const label = useLabels();
    const titleId = `admin-sponsor-text-${text.id}`;

    const block = (heading: string, texts: Texts | null, empty?: string) => (
        <div className="bg-soft/60 min-w-0 rounded-[10px] px-3 py-2">
            <p className="text-mute text-[13px] font-semibold">{heading}</p>
            {texts ? (
                <>
                    <p className="mt-0.5 font-semibold break-words" dir="auto">
                        {texts.name}
                    </p>
                    <p className="mt-0.5 break-words" dir="auto">
                        {texts.offer}
                    </p>
                </>
            ) : (
                <p className="text-mute mt-0.5 text-sm">{empty}</p>
            )}
        </div>
    );

    return (
        <article className={cn(panel, 'flex flex-col gap-3')} aria-labelledby={titleId}>
            <div>
                <h3 id={titleId} className="text-[19px] leading-tight break-words" dir="auto">
                    {text.name}
                </h3>
                <p className="text-mute mt-1 text-sm break-words">
                    {[
                        text.account ? t('admin.sponsor_texts.account', { name: isolate(text.account) }) : '',
                        text.kind ? t(`sponsor_kinds.${text.kind}`) : '',
                        text.country ? label.country(text.country) : '',
                        text.sent_at ? t('admin.sponsor_texts.sent', { when: relativeTime(text.sent_at, locale) }) : '',
                    ]
                        .filter(Boolean)
                        .join(' · ')}
                </p>
                {!text.listed && <span className={cn(tag, 'mt-1.5')}>{t('admin.facts.not_listed')}</span>}
            </div>

            <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                {block(t('admin.sponsor_texts.new_text'), text)}
                {block(t('admin.sponsor_texts.public_text'), text.approved, t('admin.sponsor_texts.never_approved'))}
            </div>

            {text.warnings.length > 0 ? (
                <div className="border-alert/40 rounded-[10px] border px-3 py-2 text-sm">
                    <p className="font-semibold">{t('admin.sponsor_texts.warnings')}</p>
                    <ul className="mt-1 list-disc ps-5">
                        {text.warnings.map((w) => (
                            <li key={w}>{t(`admin.sponsor_texts.warning.${w}`)}</li>
                        ))}
                    </ul>
                </div>
            ) : (
                <p className="text-mute text-sm">{t('admin.sponsor_texts.no_warning')}</p>
            )}

            {text.last && (
                <div className="text-sm">
                    <span className={cn(tag, decisionTag(text.last.decision))}>{t(`admin.sponsor_texts.decision.${text.last.decision}`)}</span>
                    <DecisionLine on={text.last.on} by={text.last.by} reason={text.last.reason} />
                </div>
            )}

            <FieldError message={error || undefined} />
            <div className="flex flex-wrap gap-2">
                <button type="button" className={btnPitch} aria-describedby={titleId} onClick={() => onDecide('approve')}>
                    {t('admin.sponsor_texts.approve')}
                </button>
                <button type="button" className={btnGhost} aria-describedby={titleId} onClick={() => onDecide('refuse')}>
                    {t('admin.sponsor_texts.refuse')}
                </button>
            </div>
        </article>
    );
}
