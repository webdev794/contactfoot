import { DeleteMediaButton, VisibilitySelect, type PublicBlock } from '@/components/media/media-controls';
import { btnPitch } from '@/components/opportunities/offer-card';
import { FieldError } from '@/components/passport/fields';
import { useT } from '@/lib/i18n';
import { initials } from '@/lib/site';
import { cn } from '@/lib/utils';
import { router } from '@inertiajs/react';
import { Camera } from 'lucide-react';
import { useRef, useState } from 'react';

/** PassportController::photoData: the owner's photo (short-lived link) and the upload rules. */
export interface PhotoData {
    current: { id: number; url: string | null; visibility: string; public: boolean } | null;
    maxMb: number;
    minSide: number;
    accept: string;
}

/** The round photo of a passport or card, else the initials (the old look). */
export function Avatar({ url, name, className }: { url: string | null | undefined; name: string; className?: string }) {
    // The link that failed to load: a new link (new photo, page reloaded) is tried again (B287).
    const [failed, setFailed] = useState<string | null>(null);
    if (url && url !== failed) {
        // alt="": the name is written next to it.
        return <img src={url} alt="" onError={() => setFailed(url)} className={cn('shrink-0 rounded-full object-cover', className)} />;
    }
    return (
        <div aria-hidden className={cn('bg-sun font-display grid shrink-0 place-items-center rounded-full font-extrabold text-[#2b2000]', className)}>
            {initials(name)}
        </div>
    );
}

/**
 * My passport › Profile photo (decisions.md 2026-12-29): one photo, chosen and sent at once (a new one replaces the old),
 * who sees it (the media visibility: public refused under 18 and without a date of birth) and Remove. The server re-saves
 * every photo (resized, without its hidden data) on the private disk; the page only gets short-lived links.
 */
export function ProfilePhotoPanel({ data, name, block, isPlayer }: { data: PhotoData; name: string; block: PublicBlock; isPlayer: boolean }) {
    const t = useT();
    const input = useRef<HTMLInputElement>(null);
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | undefined>();
    const photo = data.current;

    const send = (file: File | undefined) => {
        if (input.current) input.current.value = '';
        if (!file) return;
        setError(undefined);
        // The server checks again; this only saves sending a file that is sure to be refused.
        if (file.size > data.maxMb * 1048576) {
            setError('passport.photo.errors.too_big');
            return;
        }
        setBusy(true);
        router.post(
            route('passport.photo'),
            { photo: file },
            {
                forceFormData: true,
                preserveScroll: true,
                preserveState: true,
                onError: (errors) => setError(errors.photo ?? Object.values(errors)[0]),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <section id="photo" className="border-line bg-surface scroll-mt-24 rounded-[14px] border p-[18px]">
            <h2 className="text-[24px]">{t('passport.photo.title')}</h2>
            <div className="mt-3 flex flex-wrap items-start gap-4">
                <Avatar url={photo?.url} name={name} className="size-24 text-[40px]" />
                <div className="flex min-w-0 flex-1 basis-48 flex-col items-start gap-2">
                    <input
                        ref={input}
                        type="file"
                        accept={data.accept}
                        className="hidden"
                        tabIndex={-1}
                        aria-hidden
                        disabled={busy}
                        onChange={(e) => send(e.target.files?.[0])}
                    />
                    <button
                        type="button"
                        onClick={() => input.current?.click()}
                        disabled={busy}
                        className={cn(btnPitch, 'gap-2 disabled:opacity-60')}
                    >
                        <Camera className="size-4" aria-hidden />
                        {busy ? t('passport.photo.sending') : photo ? t('passport.photo.replace') : t('passport.photo.add')}
                    </button>
                    {photo && <DeleteMediaButton id={photo.id} kind="photo" />}
                </div>
            </div>
            <div aria-live="polite">
                <FieldError message={error} />
            </div>
            {photo && (
                <VisibilitySelect id={photo.id} value={photo.visibility} block={block} label={t('passport.photo.visibility')} className="mt-3" />
            )}
            <p className="text-mute mt-3 text-sm">{t('passport.photo.rules', { mb: data.maxMb, min: data.minSide })}</p>
            <p className="text-mute mt-1 text-sm">
                {block === 'minor'
                    ? t('passport.photo.minor')
                    : photo?.public
                      ? t(isPlayer ? 'passport.photo.who_public_player' : 'passport.photo.who_public')
                      : t('passport.photo.who_clubs')}
            </p>
        </section>
    );
}
