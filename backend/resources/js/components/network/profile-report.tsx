import { DirectoryDialog, fieldLabel } from '@/components/network/directory';
import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { FieldError, inputClass } from '@/components/passport/fields';
import { openAuthDialog } from '@/components/site/account-menu';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { useForm } from '@inertiajs/react';
import { FormEvent, useState } from 'react';

/**
 * "Report this profile" (decisions.md 2026-12-31; spec launch gate: "Report button on any offer/profile (2 taps, anonymous
 * option, rate-limited)"): the cards of Network › Coaches, Licensed agents, Photographers and Sponsors, and the public
 * player card. Same dialog as the trial day reports: a reason, details, the anonymous option. Guests sign in first. The
 * reported member never learns who reported; the Contactfoot team decides (Administration › Reports › Profiles).
 */

/** ProfileReports::TYPES, in the dialog's order. */
const TYPES = ['fake_profile', 'asks_for_money', 'inappropriate_content', 'minor_safety', 'other'] as const;

/** A profile to report: where the dialog sends it (profiles.report or card.report) and the name its card shows. */
export interface ProfileToReport {
    url: string;
    name: string;
}

/** The card's link: signed-in members open the dialog, guests the sign-in dialog. */
export function ReportProfileButton({
    name,
    signedIn,
    onReport,
    className,
}: {
    name: string;
    signedIn: boolean;
    onReport: () => void;
    className?: string;
}) {
    const t = useT();
    return (
        <button
            type="button"
            onClick={() => (signedIn ? onReport() : openAuthDialog('signin'))}
            aria-label={t('profile_report.button_for', { name })}
            className={cn('text-mute hit-area min-h-11 text-sm underline underline-offset-2', className)}
        >
            {t('profile_report.button')}
        </button>
    );
}

export function ProfileReportDialog({ profile, onClose }: { profile: ProfileToReport | null; onClose: () => void }) {
    const t = useT();
    return (
        <DirectoryDialog open={profile !== null} onClose={onClose} title={t('profile_report.title')}>
            {profile && <ProfileReportForm key={profile.url} profile={profile} onClose={onClose} />}
        </DirectoryDialog>
    );
}

function ProfileReportForm({ profile, onClose }: { profile: ProfileToReport; onClose: () => void }) {
    const t = useT();
    const [sent, setSent] = useState(false);
    const form = useForm({ type: '', anonymous: false as boolean, description: '' });
    const errors = form.errors as Record<string, string | undefined>;
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(profile.url, { preserveScroll: true, preserveState: true, onSuccess: () => setSent(true) });
    };

    if (sent) {
        return (
            <>
                <p className="mt-4" role="status">
                    {t('profile_report.thanks')}
                </p>
                <div className="mt-5 flex justify-end">
                    <button type="button" onClick={onClose} className={btnPitch}>
                        {t('opportunities.close')}
                    </button>
                </div>
            </>
        );
    }

    const reportError = errors.report
        ? {
              not_available: 'profile_report.not_available',
              rate_limited: 'opportunities.report.rate_limited',
              suspended: 'messages.errors.suspended',
          }[errors.report]
        : undefined;

    return (
        <form onSubmit={submit} noValidate>
            <p className="mt-1 text-sm font-semibold [overflow-wrap:anywhere]" dir="auto">
                {profile.name}
            </p>
            <label className={cn(fieldLabel, 'mt-4')}>
                {t('opportunities.report.reason')}
                <select
                    value={form.data.type}
                    onChange={(e) => form.setData('type', e.target.value)}
                    className={inputClass}
                    required
                    aria-invalid={!!errors.type}
                >
                    <option value="" disabled>
                        {t('reports.choose_reason')}
                    </option>
                    {TYPES.map((type) => (
                        <option key={type} value={type}>
                            {t(`profile_report.types.${type}`)}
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
                    dir="auto"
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
            <p className="text-mute mt-2 text-[13px]">{t('profile_report.note')}</p>
            {reportError && (
                <p role="alert" className="text-alert mt-3 text-sm">
                    {t(reportError)}
                </p>
            )}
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

/** The member's own panel while the Contactfoot team hides the profile after a report: why, never who reported. */
export function TeamHiddenNote({ hidden }: { hidden: { reason: string | null } | null | undefined }) {
    const t = useT();
    if (!hidden) return null;
    return (
        <div role="note" className="bg-alert/10 border-alert/40 mt-2 rounded-[10px] border p-3 text-sm">
            <p className="font-semibold">{t('profile_report.hidden.title')}</p>
            <p className="mt-0.5">{t('profile_report.hidden.text')}</p>
            {hidden.reason && (
                <p className="mt-0.5 [overflow-wrap:anywhere]">{t('profile_report.hidden.reason', { reason: `\u2068${hidden.reason}\u2069` })}</p>
            )}
        </div>
    );
}
