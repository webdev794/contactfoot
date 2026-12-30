import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { FieldError, inputClass } from '@/components/passport/fields';
import { useLocale, useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import { shortDate } from '@shared/i18n';
import { FormEvent, useEffect, useRef, useState } from 'react';

/** GuardianController::panel (Q20). */
export interface GuardianPanelData {
    /** Under 18 by the date of birth: may name a parent or guardian. */
    isChild: boolean;
    /** Why the child can't ask anyone now (guardian.errors.*), null when the form is open. */
    inviteBlock: string | null;
    links: { id: number; side: 'child' | 'guardian'; name: string | null; since: string | null; state: string | null }[];
    /** Email is set up (Administration › Settings): requests are emailed with a link. */
    emailOn: boolean;
    sent: {
        id: number;
        email: string;
        declined: boolean;
        sent_at: string | null;
        /** The day the email went to the invited address, null when never sent or failed (decisions.md 2026-12-30). */
        emailed_at: string | null;
        email_failed: boolean;
        /** "Send the email now" (made before email was set up, or the email failed). */
        can_email: boolean;
    }[];
    /** child: null when the account name failed the contact checker (B97): sentences without the name. */
    received: { id: number; child: string | null; sent_at: string | null; block: string | null }[];
    reportTypes: string[];
}

const panel = 'rounded-[14px] border border-line bg-surface p-[18px]';
const row = 'border-line flex flex-wrap items-center justify-between gap-3 border-t py-3 first:border-t-0';

/** My passport › "Parent or guardian": the child names a guardian by email; the guardian accepts or declines; either side ends the link. */
export function GuardianPanel({ data }: { data: GuardianPanelData }) {
    const t = useT();
    const ref = useRef<HTMLElement>(null);
    const errors = usePage().props.errors as Record<string, string | undefined>;

    // Links from the bell, Home and the "under 18" notices: ?guardian=1 scrolls here.
    useEffect(() => {
        if (new URLSearchParams(window.location.search).has('guardian')) ref.current?.scrollIntoView({ block: 'start' });
    }, []);

    const mine = data.links.filter((l) => l.side === 'child');
    const children = data.links.filter((l) => l.side === 'guardian');

    return (
        <section ref={ref} id="guardian" className={cn(panel, 'mb-4 scroll-mt-24')} aria-labelledby="guardian-title">
            <h2 id="guardian-title" className="text-[26px]">
                {t('guardian.title')}
            </h2>
            <FieldError message={errors.guardian} />

            {data.received.length > 0 && (
                <div className="mt-3">
                    <h3 className="text-lg font-semibold">{t('guardian.received.title')}</h3>
                    <ul>
                        {data.received.map((i) => (
                            <ReceivedInvitation key={i.id} invitation={i} />
                        ))}
                    </ul>
                </div>
            )}

            {children.length > 0 && (
                <div className="mt-3">
                    <h3 className="text-lg font-semibold">{t('guardian.children.title')}</h3>
                    <ul>
                        {children.map((l) => (
                            <LinkRow key={l.id} link={l} reportTypes={[]} />
                        ))}
                    </ul>
                </div>
            )}

            {(data.isChild || mine.length > 0 || data.sent.length > 0) && (
                <div className="mt-3">
                    {data.isChild && <p className="text-mute text-sm">{t('guardian.child.intro')}</p>}
                    {mine.length > 0 && (
                        <ul className="mt-2">
                            {mine.map((l) => (
                                <LinkRow key={l.id} link={l} reportTypes={data.reportTypes} />
                            ))}
                        </ul>
                    )}
                    {data.sent.length > 0 && (
                        <ul className="mt-2">
                            {data.sent.map((i) => (
                                <SentInvitation key={i.id} invitation={i} />
                            ))}
                        </ul>
                    )}
                    {data.isChild &&
                        (data.inviteBlock ? (
                            <p className="bg-sun/40 mt-3 rounded-[10px] p-3 text-sm">{t(`guardian.errors.${data.inviteBlock}`)}</p>
                        ) : (
                            <InviteForm emailOn={data.emailOn} />
                        ))}
                </div>
            )}
        </section>
    );
}

function InviteForm({ emailOn }: { emailOn: boolean }) {
    const t = useT();
    const form = useForm({ email: '' });
    const [sent, setSent] = useState(false);
    const submit = (e: FormEvent) => {
        e.preventDefault();
        setSent(false);
        form.post(route('guardian.invite'), {
            preserveScroll: true,
            onSuccess: () => {
                form.reset();
                setSent(true);
            },
        });
    };
    return (
        <form onSubmit={submit} noValidate className="mt-3">
            <label className="flex flex-col gap-1 text-sm font-semibold">
                {t('guardian.child.email_label')}
                <span className="flex flex-wrap gap-2">
                    <input
                        type="email"
                        autoComplete="off"
                        value={form.data.email}
                        onChange={(e) => form.setData('email', e.target.value)}
                        className={cn(inputClass, 'max-w-sm flex-1')}
                        maxLength={255}
                        dir="ltr"
                    />
                    <button type="submit" disabled={form.processing} className={btnPitch}>
                        {t('guardian.child.send')}
                    </button>
                </span>
            </label>
            <FieldError message={form.errors.email} />
            {sent && (
                <p role="status" className="mt-2 text-sm">
                    {t(emailOn ? 'guardian.child.sent_email' : 'guardian.child.sent')}
                </p>
            )}
            <p className="text-mute mt-2 text-[13px]">{t(emailOn ? 'guardian.child.how_email' : 'guardian.child.how')}</p>
        </form>
    );
}

function useDate() {
    const { intl } = useLocale();
    return (d: string | null) => (d ? new Date(d + 'T12:00:00').toLocaleDateString(intl) : '');
}

function SentInvitation({ invitation }: { invitation: GuardianPanelData['sent'][number] }) {
    const t = useT();
    const date = useDate();
    const [busy, setBusy] = useState(false);
    const { intl } = useLocale();
    const cancel = () => {
        setBusy(true);
        router.delete(route('guardian.cancel', invitation.id), { preserveScroll: true, onFinish: () => setBusy(false) });
    };
    const sendEmail = () => {
        setBusy(true);
        router.post(route('guardian.send_email', invitation.id), {}, { preserveScroll: true, onFinish: () => setBusy(false) });
    };
    // The email to the invited address (decisions.md 2026-12-30): sent on that day, failed, or not sent yet (asked
    // before Contactfoot sent emails); nothing while email is not set up and the request was never emailed.
    const emailLine = invitation.declined
        ? null
        : invitation.emailed_at
          ? t('guardian.child.emailed', { date: shortDate(invitation.emailed_at, intl) })
          : invitation.email_failed
            ? t('guardian.child.email_failed')
            : invitation.can_email
              ? t('guardian.child.not_emailed')
              : null;
    return (
        <li className={row}>
            <span className="min-w-0">
                <span className="font-semibold break-all" dir="ltr">
                    {invitation.email}
                </span>
                <span className="text-mute block text-sm">
                    {invitation.declined ? t('guardian.child.declined') : t('guardian.child.waiting', { date: date(invitation.sent_at) })}
                </span>
                {emailLine && <span className="text-mute block text-sm">{emailLine}</span>}
            </span>
            <span className="flex flex-wrap gap-2">
                {invitation.can_email && (
                    <button type="button" onClick={sendEmail} disabled={busy} className={btnPitch}>
                        {t('guardian.child.send_email')}
                    </button>
                )}
                <button type="button" onClick={cancel} disabled={busy} className={btnGhost}>
                    {invitation.declined ? t('guardian.child.remove') : t('guardian.child.cancel')}
                </button>
            </span>
        </li>
    );
}

function ReceivedInvitation({ invitation }: { invitation: GuardianPanelData['received'][number] }) {
    const t = useT();
    const date = useDate();
    const [confirm, setConfirm] = useState(false);
    const [busy, setBusy] = useState(false);
    const answer = (what: 'accept' | 'decline') => {
        setBusy(true);
        router.post(route(`guardian.${what}`, invitation.id), what === 'accept' ? { confirm } : {}, {
            preserveScroll: true,
            onFinish: () => setBusy(false),
        });
    };
    return (
        <li className="border-line border-t py-3 first:border-t-0">
            <p>
                {invitation.child === null ? t('guardian.received.text_unnamed') : t('guardian.received.text', { name: invitation.child })}{' '}
                <bdi className="text-mute text-sm">{date(invitation.sent_at)}</bdi>
            </p>
            {invitation.block ? (
                <p className="bg-sun/40 mt-2 rounded-[10px] p-3 text-sm">
                    {t(`guardian.errors.${invitation.block}`)}
                    {/* The page that sends a new link (stream B's email check), right where the reason is shown. */}
                    {invitation.block === 'email_unconfirmed' && (
                        <>
                            {' '}
                            <Link href={route('verification.notice')} className="font-semibold underline underline-offset-2">
                                {t('email_check.title')}
                            </Link>
                        </>
                    )}
                </p>
            ) : (
                <label className="mt-2 flex items-start gap-2 text-sm">
                    <input type="checkbox" checked={confirm} onChange={(e) => setConfirm(e.target.checked)} className="mt-1 size-4" />
                    <span>
                        {invitation.child === null
                            ? t('guardian.received.confirm_unnamed')
                            : t('guardian.received.confirm', { name: invitation.child })}
                    </span>
                </label>
            )}
            <p className="text-mute mt-1 text-[13px]">{t('guardian.received.consent_note')}</p>
            <div className="mt-2 flex flex-wrap gap-2">
                {!invitation.block && (
                    <button type="button" onClick={() => answer('accept')} disabled={busy || !confirm} className={btnPitch}>
                        {t('guardian.received.accept')}
                    </button>
                )}
                <button type="button" onClick={() => answer('decline')} disabled={busy} className={btnGhost}>
                    {t('guardian.received.decline')}
                </button>
            </div>
        </li>
    );
}

function LinkRow({ link, reportTypes }: { link: GuardianPanelData['links'][number]; reportTypes: string[] }) {
    const t = useT();
    const date = useDate();
    const [busy, setBusy] = useState(false);
    const [confirming, setConfirming] = useState(false);
    const [reporting, setReporting] = useState(false);
    const end = () => {
        setBusy(true);
        router.delete(route('guardian.end', link.id), { preserveScroll: true, onFinish: () => setBusy(false) });
    };
    const name = link.name ?? t('messages.deleted_user');
    return (
        <li className="border-line border-t py-3 first:border-t-0">
            <div className="flex flex-wrap items-center justify-between gap-3">
                <span>
                    <span className="font-semibold">
                        {t(link.side === 'child' ? 'guardian.link.my_guardian' : 'guardian.link.my_child', { name })}
                    </span>
                    <span className="text-mute block text-sm">
                        {link.state ? t(`guardian.state.${link.state}`) : t('guardian.link.since', { date: date(link.since) })}
                    </span>
                </span>
                <span className="flex flex-wrap gap-2">
                    {reportTypes.length > 0 && link.state !== 'on_hold' && (
                        <button type="button" onClick={() => setReporting((r) => !r)} className={btnGhost}>
                            {t('guardian.link.report')}
                        </button>
                    )}
                    {confirming ? (
                        <>
                            <button
                                type="button"
                                onClick={end}
                                disabled={busy}
                                className={cn(btnPitch, 'bg-alert hover:bg-alert hover:brightness-95')}
                            >
                                {t('guardian.link.end_confirm')}
                            </button>
                            <button type="button" onClick={() => setConfirming(false)} className={btnGhost}>
                                {t('opportunities.apply_dialog.cancel')}
                            </button>
                        </>
                    ) : (
                        <button type="button" onClick={() => setConfirming(true)} className={btnGhost}>
                            {t('guardian.link.end')}
                        </button>
                    )}
                </span>
            </div>
            {confirming && (
                <p className="text-mute mt-2 text-sm">
                    {t(link.side === 'child' ? 'guardian.link.end_child_note' : 'guardian.link.end_guardian_note')}
                </p>
            )}
            {reporting && <ReportForm linkId={link.id} types={reportTypes} onDone={() => setReporting(false)} />}
        </li>
    );
}

function ReportForm({ linkId, types, onDone }: { linkId: number; types: string[]; onDone: () => void }) {
    const t = useT();
    const form = useForm({ type: '', description: '' });
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('guardian.report', linkId), { preserveScroll: true, onSuccess: onDone });
    };
    return (
        <form onSubmit={submit} noValidate className="bg-soft mt-3 rounded-[10px] p-3">
            <p className="text-sm">{t('guardian.report.intro')}</p>
            <label className="mt-2 flex flex-col gap-1 text-sm font-semibold">
                {t('opportunities.report.reason')}
                <select value={form.data.type} onChange={(e) => form.setData('type', e.target.value)} className={inputClass} required>
                    <option value="" disabled>
                        {t('reports.choose_reason')}
                    </option>
                    {types.map((type) => (
                        <option key={type} value={type}>
                            {t(`report_types.${type}`)}
                        </option>
                    ))}
                </select>
                <FieldError message={form.errors.type} />
            </label>
            <label className="mt-2 flex flex-col gap-1 text-sm font-semibold">
                {t('opportunities.report.details')}
                <textarea
                    value={form.data.description}
                    onChange={(e) => form.setData('description', e.target.value)}
                    rows={3}
                    maxLength={1000}
                    className={inputClass}
                />
                <FieldError message={form.errors.description} />
            </label>
            <div className="mt-3 flex flex-wrap justify-end gap-2">
                <button type="button" onClick={onDone} className={btnGhost}>
                    {t('opportunities.apply_dialog.cancel')}
                </button>
                <button type="submit" disabled={form.processing || !form.data.type} className={btnPitch}>
                    {t('opportunities.report.send')}
                </button>
            </div>
        </form>
    );
}
