import { btnPitch } from '@/components/opportunities/offer-card';
import { useLocale, useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import * as Dialog from '@radix-ui/react-dialog';
import { Download, FileText, FileX, X } from 'lucide-react';
import { useCallback, useState } from 'react';

/**
 * A message's photo or PDF (decisions.md 2026-12-31 "Messages: attachments"; App\Services\MessageFiles::shown): links go
 * through the checked route (messages.files.show), never to where the file is stored.
 */
export interface MessageFileData {
    id: number;
    kind: 'photo' | 'pdf';
    /** The sender erased their account: the file was deleted. */
    removed?: boolean;
    /** A PDF for a player under 18 (they receive photos only). */
    blocked?: boolean;
    size?: number | null;
    url?: string;
    /** Photos: the small preview shown first (data saver). */
    thumb?: string;
    width?: number | null;
    height?: number | null;
    /** PDF: the name it was sent with. */
    name?: string | null;
}

/** The longest side of a photo's preview in the conversation, in CSS pixels. */
const PREVIEW_BOX = 240;

/** "350 KB" / "2.4 MB" in the reader's language (1 MB = 1,048,576 bytes, as the upload limits). */
export function useFileSize() {
    const { intl } = useLocale();
    return useCallback(
        (bytes: number | null | undefined): string | null => {
            if (typeof bytes !== 'number' || !Number.isFinite(bytes) || bytes < 0) return null;
            const mb = bytes / 1048576;
            if (mb >= 1) {
                return new Intl.NumberFormat(intl, { style: 'unit', unit: 'megabyte', maximumFractionDigits: 1 }).format(mb);
            }
            const kb = Math.max(1, Math.round(bytes / 1024));
            return new Intl.NumberFormat(intl, { style: 'unit', unit: 'kilobyte', maximumFractionDigits: 0 }).format(kb);
        },
        [intl],
    );
}

/**
 * Data saver (the task's rule): the photo shows as its small preview first; the full photo loads only when the person
 * taps it (in a dialog). A PDF is a file row: its name, size and "Download" (the server sends it only as a download).
 */
export function MessageFile({ file, mine = false }: { file: MessageFileData; mine?: boolean }) {
    const t = useT();
    const fileSize = useFileSize();
    const [open, setOpen] = useState(false);
    const size = fileSize(file.size);

    if (file.removed || file.blocked || !file.url) {
        return (
            <span className="mb-1 flex items-center gap-1.5 text-[14px] italic opacity-80">
                <FileX className="size-4 flex-none" aria-hidden />
                {t(file.blocked ? 'messages.attach.blocked_pdf' : 'messages.attach.removed')}
            </span>
        );
    }

    if (file.kind === 'pdf') {
        const name = file.name || t('messages.attach.pdf');
        return (
            <span className={cn('mb-1 flex min-w-0 items-center gap-2 rounded-lg border p-2', mine ? 'border-white/40' : 'border-line bg-surface')}>
                <FileText className="size-6 flex-none" aria-hidden />
                <span className="min-w-0 flex-1 text-start">
                    <bdi className="block truncate text-[14px] font-semibold" dir="auto">
                        {name}
                    </bdi>
                    <span className="block text-[13px] opacity-80">
                        {t('messages.attach.pdf')}
                        {size && <> · {size}</>}
                    </span>
                </span>
                <a
                    href={file.url}
                    download
                    aria-label={t('messages.attach.download_label', { name })}
                    className="hit-area inline-flex min-h-11 flex-none items-center gap-1 px-1 text-[14px] font-semibold underline underline-offset-2"
                >
                    <Download className="size-4" aria-hidden />
                    {t('messages.attach.download')}
                </a>
            </span>
        );
    }

    // The preview's box keeps the photo's shape (no jump when it loads); never enlarged past the photo itself.
    const w = file.width ?? PREVIEW_BOX;
    const h = file.height ?? PREVIEW_BOX;
    const scale = Math.min(1, PREVIEW_BOX / Math.max(w, h, 1));
    const width = Math.max(1, Math.round(w * scale));
    const height = Math.max(1, Math.round(h * scale));
    const label = size ? `${t('messages.attach.open_photo')} (${size})` : t('messages.attach.open_photo');

    return (
        <Dialog.Root open={open} onOpenChange={setOpen}>
            <Dialog.Trigger asChild>
                <button
                    type="button"
                    aria-label={label}
                    title={label}
                    className="mb-1 grid min-h-11 min-w-11 place-items-center overflow-hidden rounded-lg bg-black/5 focus-visible:outline-2 focus-visible:outline-offset-2"
                >
                    <img
                        src={file.thumb ?? file.url}
                        alt={t('messages.attach.photo')}
                        width={width}
                        height={height}
                        loading="lazy"
                        decoding="async"
                        className="block h-auto max-w-full"
                    />
                </button>
            </Dialog.Trigger>
            <Dialog.Portal>
                <Dialog.Overlay className="fixed inset-0 z-50 bg-[rgba(5,20,12,.85)]" />
                <Dialog.Content
                    aria-describedby={undefined}
                    className="bg-surface text-ink fixed top-1/2 left-1/2 z-50 flex max-h-[94vh] w-[min(1100px,96vw)] -translate-x-1/2 -translate-y-1/2 flex-col gap-3 overflow-auto rounded-2xl p-3 shadow-xl sm:p-4"
                >
                    <div className="flex items-center justify-between gap-3">
                        <Dialog.Title className="font-sans text-base font-bold">{t('messages.attach.photo')}</Dialog.Title>
                        <Dialog.Close className="hit-area grid size-11 place-items-center rounded-full" aria-label={t('opportunities.close')}>
                            <X className="size-5" aria-hidden />
                        </Dialog.Close>
                    </div>
                    {/* Loaded only now, after the tap (data saver). */}
                    <img src={file.url} alt={t('messages.attach.photo')} className="mx-auto block max-h-[78vh] max-w-full object-contain" />
                    <div className="flex justify-end">
                        <Dialog.Close className={btnPitch}>{t('opportunities.close')}</Dialog.Close>
                    </div>
                </Dialog.Content>
            </Dialog.Portal>
        </Dialog.Root>
    );
}
