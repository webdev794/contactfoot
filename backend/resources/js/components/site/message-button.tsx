import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { router } from '@inertiajs/react';
import { MessageCircle } from 'lucide-react';
import { useState } from 'react';

/**
 * Opens (or reuses) a conversation in My space › Messages: POSTs to a messages.* start route (messages.application,
 * messages.trial, messages.contact) which redirects to the conversation. When the safety rules refuse it, the
 * reason (messages.errors.*) is shown under the button.
 */
export function MessageButton({ url, label, className }: { url: string; label: string; className?: string }) {
    const t = useT();
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);

    const open = () => {
        setError(null);
        setBusy(true);
        router.post(
            url,
            {},
            {
                preserveScroll: true,
                onError: (e) => setError(e.message ?? Object.values(e)[0] ?? 'messages.errors.unavailable'),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <span className="inline-flex flex-col items-start gap-1">
            <button
                type="button"
                onClick={open}
                disabled={busy}
                className={cn(
                    'text-pitch-2 dark:text-sun inline-flex min-h-10 items-center gap-1.5 text-sm font-semibold underline underline-offset-2 disabled:opacity-60',
                    className,
                )}
            >
                <MessageCircle className="size-4" aria-hidden />
                {label}
            </button>
            {error && (
                <span role="alert" className="text-alert text-sm">
                    {t(error)}
                </span>
            )}
        </span>
    );
}
