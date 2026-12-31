import InputError from '@/components/input-error';
import { ageRangeVariant } from '@/lib/age-range';
import { useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { pagePath } from '@/lib/site';
import { useForm } from '@inertiajs/react';
import * as Dialog from '@radix-ui/react-dialog';
import { REPORT_TYPES } from '@shared';
import { FormEvent, ReactNode, useState } from 'react';
import { btnGhost, btnPitch } from './offer-card';
import type { OfferCard, Video } from './types';

const inputClass = 'min-h-11 w-full rounded-[10px] border border-line bg-surface px-3 py-2.5 text-base font-normal text-ink';

function Shell({ open, onClose, children }: { open: boolean; onClose: () => void; children: ReactNode }) {
    return (
        <Dialog.Root open={open} onOpenChange={(o) => !o && onClose()}>
            <Dialog.Portal>
                <Dialog.Overlay className="fixed inset-0 z-50 bg-[rgba(5,20,12,.6)]" />
                <Dialog.Content
                    aria-describedby={undefined}
                    className="bg-surface text-ink fixed top-1/2 left-1/2 z-50 max-h-[92vh] w-[min(560px,92vw)] -translate-x-1/2 -translate-y-1/2 overflow-y-auto rounded-2xl p-[22px] shadow-xl"
                >
                    {children}
                </Dialog.Content>
            </Dialog.Portal>
        </Dialog.Root>
    );
}

const title = 'font-display text-[28px] leading-tight font-extrabold';

/** Text for a CannotApply reason; age_out_of_range names the offer's range ("This offer is for players aged 18–23"). */
function blockText(t: ReturnType<typeof useT>, offer: OfferCard, reason: string): string {
    const variant = reason === 'age_out_of_range' ? ageRangeVariant(offer.age_min, offer.age_max) : null;
    if (variant) {
        const who = offer.role === 'coach' ? 'coaches' : 'players';
        return t(`opportunities.block.age_${who}_${variant}`, { min: offer.age_min ?? '', max: offer.age_max ?? '' });
    }
    return t(`opportunities.block.${reason}`);
}

function OfferSubtitle({ offer }: { offer: OfferCard }) {
    const label = useLabels();
    return (
        <p className="text-mute mt-1 text-sm">
            {[offer.web?.organisation ?? offer.club.name, label.country(offer.country), offer.league || label.level(offer.level)]
                .filter(Boolean)
                .join(' · ')}
        </p>
    );
}

/** Apply popup (apply_popup.png). When the viewer can't apply, explains why instead of showing the form. */
export function ApplyDialog({ offer, name, videos, onClose }: { offer: OfferCard | null; name: string; videos: Video[]; onClose: () => void }) {
    return (
        <Shell open={offer !== null} onClose={onClose}>
            {offer &&
                (offer.apply_block ? (
                    <Blocked offer={offer} />
                ) : (
                    <ApplyForm key={offer.id} offer={offer} name={name} videos={videos} onClose={onClose} />
                ))}
        </Shell>
    );
}

function Blocked({ offer }: { offer: OfferCard }) {
    const t = useT();
    const reason = offer.apply_block!;
    const toPassport = reason === 'date_of_birth_required' || reason === 'guardian_required';
    return (
        <>
            <Dialog.Title className={title}>
                {t(reason === 'age_out_of_range' ? 'opportunities.block.title_age' : 'opportunities.block.title')}
            </Dialog.Title>
            <OfferSubtitle offer={offer} />
            <p className="mt-4">{blockText(t, offer, reason)}</p>
            <div className="mt-5 flex flex-wrap justify-end gap-2.5">
                <Dialog.Close className={btnGhost}>{t('opportunities.close')}</Dialog.Close>
                {toPassport && (
                    <a href={pagePath('passport') + (reason === 'date_of_birth_required' ? '?edit=1' : '?guardian=1')} className={btnPitch}>
                        {t('opportunities.block.go_passport')}
                    </a>
                )}
            </div>
        </>
    );
}

function ApplyForm({ offer, name, videos, onClose }: { offer: OfferCard; name: string; videos: Video[]; onClose: () => void }) {
    const t = useT();
    const label = useLabels();
    const video = videos[0] ?? null;
    const form = useForm<{ message: string; media_id: number | null }>({
        message: t('opportunities.apply_dialog.message_default', { name }),
        media_id: video?.id ?? null,
    });
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('offers.apply', offer.id), { preserveScroll: true, onSuccess: onClose });
    };

    return (
        <form onSubmit={submit} noValidate>
            <Dialog.Title className={title}>
                {t('opportunities.apply_dialog.title_for', { what: offer.position ? label.position(offer.position) : label.offerType(offer.type) })}
            </Dialog.Title>
            <OfferSubtitle offer={offer} />
            <label className="mt-4 flex flex-col gap-1 text-sm font-semibold">
                {t('opportunities.apply_dialog.message')}
                <textarea
                    value={form.data.message}
                    onChange={(e) => form.setData('message', e.target.value)}
                    rows={4}
                    maxLength={2000}
                    className={inputClass}
                />
                <InputError message={errors.message} />
            </label>
            {video && (
                <label className="mt-3 flex items-center gap-2 text-sm font-semibold">
                    <input
                        type="checkbox"
                        className="size-5"
                        checked={form.data.media_id !== null}
                        onChange={(e) => form.setData('media_id', e.target.checked ? video.id : null)}
                    />
                    {t('opportunities.apply_dialog.attach_video', { title: video.title || t('opportunities.card.video') })}
                </label>
            )}
            <p className="text-mute mt-3 text-sm">{t('opportunities.apply_dialog.free_note')}</p>
            {errors.apply && <InputError className="mt-2" message={blockText(t, offer, errors.apply)} />}
            <div className="mt-5 flex flex-wrap justify-end gap-2.5">
                <Dialog.Close type="button" className={btnGhost}>
                    {t('opportunities.apply_dialog.cancel')}
                </Dialog.Close>
                <button type="submit" disabled={form.processing} className={btnPitch}>
                    {t('opportunities.apply_dialog.send')}
                </button>
            </div>
        </form>
    );
}

/** Report an offer (scam, fake club...): goes to the moderators' queue. */
export function ReportDialog({ offer, onClose }: { offer: OfferCard | null; onClose: () => void }) {
    return (
        <Shell open={offer !== null} onClose={onClose}>
            {offer && <ReportForm key={offer.id} offer={offer} onClose={onClose} />}
        </Shell>
    );
}

function ReportForm({ offer, onClose }: { offer: OfferCard; onClose: () => void }) {
    const t = useT();
    const [sent, setSent] = useState(false);
    const form = useForm({ type: '', anonymous: false as boolean, description: '' });
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('offers.report', offer.id), { preserveScroll: true, onSuccess: () => setSent(true) });
    };

    if (sent) {
        return (
            <>
                <Dialog.Title className={title}>{t('opportunities.report.title')}</Dialog.Title>
                <p className="mt-4" role="status">
                    {t('opportunities.report.thanks')}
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
            <Dialog.Title className={title}>{t('opportunities.report.title')}</Dialog.Title>
            <OfferSubtitle offer={offer} />
            <label className="mt-4 flex flex-col gap-1 text-sm font-semibold">
                {t('opportunities.report.reason')}
                <select value={form.data.type} onChange={(e) => form.setData('type', e.target.value)} className={inputClass} required>
                    <option value="" disabled>
                        {t('reports.choose_reason')}
                    </option>
                    {REPORT_TYPES.map((type) => (
                        <option key={type} value={type}>
                            {t(`report_types.${type}`)}
                        </option>
                    ))}
                </select>
                <InputError message={errors.type} />
            </label>
            <label className="mt-3 flex flex-col gap-1 text-sm font-semibold">
                {t('opportunities.report.details')}
                <textarea
                    value={form.data.description}
                    onChange={(e) => form.setData('description', e.target.value)}
                    rows={3}
                    maxLength={1000}
                    className={inputClass}
                />
                <InputError message={errors.description} />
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
            {errors.report && <InputError className="mt-2" message={t(`opportunities.report.${errors.report}`)} />}
            <div className="mt-5 flex flex-wrap justify-end gap-2.5">
                <Dialog.Close type="button" className={btnGhost}>
                    {t('opportunities.apply_dialog.cancel')}
                </Dialog.Close>
                <button type="submit" disabled={form.processing || !form.data.type} className={btnPitch}>
                    {t('opportunities.report.send')}
                </button>
            </div>
        </form>
    );
}
