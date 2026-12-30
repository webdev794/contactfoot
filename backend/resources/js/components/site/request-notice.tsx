import { useT } from '@/lib/i18n';
import { router } from '@inertiajs/react';
import { X } from 'lucide-react';
import { useEffect, useState } from 'react';

/** Translation key for a refused request that would otherwise open Inertia's raw error modal. */
const MESSAGES: Record<number, string> = {
    429: 'errors.too_many_requests', // rate limit (B39)
    413: 'errors.too_big', // request over PHP's post_max_size (B38)
};

/**
 * Shows a translated notice instead of the raw "429 Too Many Requests" / "413 Content Too Large" page
 * that Inertia opens as a modal when an action is refused before reaching the controller. The page and
 * what the user typed stay as they were, so they can try again.
 */
export function RequestNotice() {
    const t = useT();
    const [key, setKey] = useState<string | null>(null);

    useEffect(
        () =>
            router.on('invalid', (event) => {
                const message = MESSAGES[event.detail.response.status];
                if (!message) return;
                event.preventDefault();
                setKey(message);
            }),
        [],
    );

    useEffect(() => {
        if (!key) return;
        const timer = window.setTimeout(() => setKey(null), 10000);
        return () => window.clearTimeout(timer);
    }, [key]);

    if (!key) return null;

    return (
        <div className="pointer-events-none fixed inset-x-0 top-4 z-[100] flex justify-center px-4">
            {/* B43: stop the click from reaching an open dialog (Radix closes it on a click outside, losing what was typed). */}
            <div
                role="alert"
                data-request-notice
                onPointerDown={(e) => e.stopPropagation()}
                className="border-sun bg-sun/95 text-pitch pointer-events-auto flex max-w-xl items-start gap-3 rounded-xl border-2 p-4 font-semibold shadow-lg"
            >
                <p className="flex-1">{t(key)}</p>
                <button
                    type="button"
                    onClick={() => setKey(null)}
                    aria-label={t('errors.close')}
                    className="-m-2 flex size-11 shrink-0 items-center justify-center rounded-lg hover:bg-black/10"
                >
                    <X className="size-4" aria-hidden />
                </button>
            </div>
        </div>
    );
}
