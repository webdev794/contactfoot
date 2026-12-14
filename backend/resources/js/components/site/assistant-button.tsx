import { useT } from '@/lib/i18n';
import { X } from 'lucide-react';
import { useEffect, useId, useRef, useState } from 'react';

/** Floating yellow "AI assistant" button; the assistant itself is not built yet, so the panel says so. */
export function AssistantButton() {
    const t = useT();
    const [open, setOpen] = useState(false);
    const panelId = useId();
    const closeRef = useRef<HTMLButtonElement>(null);

    useEffect(() => {
        if (!open) return;
        closeRef.current?.focus();
        const onKey = (e: KeyboardEvent) => e.key === 'Escape' && setOpen(false);
        document.addEventListener('keydown', onKey);
        return () => document.removeEventListener('keydown', onKey);
    }, [open]);

    return (
        <>
            {open && (
                <section
                    id={panelId}
                    aria-label={t('assistant.title')}
                    className="border-line bg-surface text-ink fixed end-4 bottom-20 z-30 w-[min(380px,calc(100vw-32px))] overflow-hidden rounded-[14px] border shadow-[0_12px_30px_rgba(0,0,0,.25)]"
                >
                    <div className="bg-pitch flex items-center justify-between gap-2 px-4 py-2 text-white">
                        <b>{t('assistant.title')}</b>
                        <button
                            ref={closeRef}
                            type="button"
                            onClick={() => setOpen(false)}
                            aria-label={t('header.close')}
                            className="hover:bg-pitch-2 grid min-h-11 min-w-11 place-items-center rounded-lg"
                        >
                            <X aria-hidden className="size-5" />
                        </button>
                    </div>
                    <div className="p-4">
                        <span className="bg-sun inline-block rounded-full px-2.5 py-0.5 text-[13px] font-semibold text-[#3a2a00]">
                            {t('coming_soon.badge')}
                        </span>
                        <p className="mt-3">{t('assistant.coming_soon')}</p>
                    </div>
                </section>
            )}
            <button
                type="button"
                onClick={() => setOpen(!open)}
                aria-expanded={open}
                aria-controls={panelId}
                className="bg-sun fixed end-3 bottom-3 z-30 min-h-11 rounded-full px-3.5 py-2.5 font-semibold text-[#2b2000] shadow-[0_6px_18px_rgba(0,0,0,.3)] hover:brightness-95 sm:end-4 sm:bottom-4 sm:px-5 sm:py-3"
            >
                {open ? t('assistant.close') : t('assistant.button')}
            </button>
        </>
    );
}
