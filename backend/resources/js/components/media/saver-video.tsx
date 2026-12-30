import { useDataSaver } from '@/lib/data-saver';
import { useLocale, useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { sizeInMb, videoPlan } from '@shared/dataSaver';
import { Play } from 'lucide-react';
import { useMemo, useState } from 'react';

/** What the server sends for a video (VideoStorage::playback): the watch link, the data saver's low quality, the size. */
export interface Playback {
    url: string | null;
    low_url?: string | null;
    size?: number | null;
}

/**
 * The one video player of the site (decisions.md 2026-12-30): Video studio, the public player card, Virtual trials and
 * applicants on My posted offers. Data saver on: a plain frame with a Play button and the file size; nothing loads
 * before the tap, then the lowest quality plays (packages/shared/src/dataSaver.ts `videoPlan`). Off: as before.
 */
export function SaverVideo({
    video,
    label,
    className,
    autoPlay,
    onError,
}: {
    video: Playback;
    label?: string;
    /** Size and shape (both the frame and the player use it). */
    className?: string;
    /** Data saver off: start at once (the page's own "Watch" button was the tap). */
    autoPlay?: boolean;
    onError?: () => void;
}) {
    const t = useT();
    const { intl } = useLocale();
    const saver = useDataSaver();
    // The link the person tapped Play for: a new video (or a new link) shows the frame again.
    const [tappedFor, setTappedFor] = useState<string | null>(null);
    const src = saver && video.low_url ? video.low_url : video.url;
    const plan = videoPlan({ saver, tapped: tappedFor !== null && tappedFor === src, url: video.url, lowUrl: video.low_url, autoPlay });
    const mb = sizeInMb(video.size);
    const size = useMemo(
        () => (mb === null ? null : new Intl.NumberFormat(intl, { style: 'unit', unit: 'megabyte', maximumFractionDigits: 1 }).format(mb)),
        [mb, intl],
    );

    if (!plan.src) return null;

    if (!plan.mount) {
        return (
            <div className={cn('grid place-items-center bg-[#1f1f1f] p-4 text-center text-white', className)} data-testid="saver-frame">
                <div>
                    <button
                        type="button"
                        onClick={() => setTappedFor(plan.src)}
                        className="bg-sun inline-flex min-h-11 items-center gap-2 rounded-full px-5 py-2.5 font-semibold text-[#2b2000] hover:brightness-95"
                        aria-label={label ? `${t('data_saver.play')}: ${label}` : undefined}
                    >
                        <Play className="size-4" aria-hidden />
                        {t('data_saver.play')}
                        {size && <bdi className="font-normal">({size})</bdi>}
                    </button>
                    <p className="mt-2 text-xs text-white/80">{t('data_saver.frame_note')}</p>
                </div>
            </div>
        );
    }

    return (
        <video
            src={plan.src}
            controls
            playsInline
            preload={plan.preload}
            autoPlay={plan.autoPlay}
            controlsList="nodownload"
            onError={onError}
            className={cn('bg-black', className)}
            aria-label={label}
        />
    );
}
