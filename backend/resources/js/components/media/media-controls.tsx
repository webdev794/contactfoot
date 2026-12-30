import { FieldError, inputClass } from '@/components/passport/fields';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { router } from '@inertiajs/react';
import { useState } from 'react';

/** Why "public" cannot be chosen (server rules: under-18s never, no date of birth not yet). */
export type PublicBlock = 'minor' | 'no_dob' | null;

export const VISIBILITIES = ['verified_clubs', 'public'] as const;

const linkBtn = 'hit-area text-pitch-2 dark:text-sun min-h-11 px-1 text-sm font-semibold underline underline-offset-2 disabled:opacity-60';

/** Who can watch one of the owner's media (Video studio and My passport). Saves on change. `label`: the photo's own wording. */
export function VisibilitySelect({
    id,
    value,
    block,
    label,
    className,
}: {
    id: number;
    value: string;
    block: PublicBlock;
    label?: string;
    className?: string;
}) {
    const t = useT();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | undefined>();
    const change = (visibility: string) => {
        setBusy(true);
        setError(undefined);
        router.patch(
            route('media.update', id),
            { visibility },
            {
                preserveScroll: true,
                preserveState: true,
                onError: (errors) => setError(errors.visibility ?? Object.values(errors)[0]),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <label className={cn('flex flex-col gap-1 text-sm font-semibold', className)}>
            {label ?? t('video_studio.form.visibility')}
            <select value={value} disabled={busy} onChange={(e) => change(e.target.value)} className={cn(inputClass, 'min-h-11 py-1.5')}>
                {VISIBILITIES.map((v) => (
                    <option key={v} value={v} disabled={v === 'public' && block !== null && value !== 'public'}>
                        {t(`media_visibility.${v}`)}
                    </option>
                ))}
            </select>
            <FieldError message={error} />
        </label>
    );
}

/** Deletes one of the owner's media after a confirmation (its file goes with it). */
export function DeleteMediaButton({ id, kind, onDeleted }: { id: number; kind: 'video' | 'photo'; onDeleted?: () => void }) {
    const t = useT();
    const [busy, setBusy] = useState(false);
    const remove = () => {
        if (!window.confirm(t(kind === 'video' ? 'video_studio.videos.confirm_delete' : 'video_studio.videos.confirm_delete_photo'))) return;
        setBusy(true);
        router.delete(route('media.destroy', id), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => onDeleted?.(),
            onFinish: () => setBusy(false),
        });
    };

    return (
        <button type="button" onClick={remove} disabled={busy} className={linkBtn}>
            {t('video_studio.videos.delete')}
        </button>
    );
}

/** The note under a media list when "public" cannot be chosen. */
export function PublicBlockNote({ block, className }: { block: PublicBlock; className?: string }) {
    const t = useT();
    if (!block) return null;
    return <p className={cn('text-mute text-sm', className)}>{t(`video_studio.public_block.${block}`)}</p>;
}

export function duration(seconds: number | null | undefined): string {
    if (!seconds) return '';
    const h = Math.floor(seconds / 3600);
    const m = Math.floor((seconds % 3600) / 60);
    const s = String(seconds % 60).padStart(2, '0');
    return h ? `${h}:${String(m).padStart(2, '0')}:${s}` : `${m}:${s}`;
}

export { linkBtn };
