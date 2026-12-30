import { postJson } from '@/lib/http';
import { useT } from '@/lib/i18n';
import { appUrl } from '@/lib/site';
import { cn } from '@/lib/utils';
import type { SharedData } from '@/types';
import { usePage } from '@inertiajs/react';
import { useState } from 'react';

/** Language <select>: saves the choice (cookie, and the user's language when signed in), then reloads (with ?lang= updated, B308). */
export function LanguagePicker({ className }: { className?: string }) {
    const t = useT();
    const { locale, locales } = usePage<SharedData>().props;
    const [busy, setBusy] = useState(false);

    const change = async (value: string) => {
        setBusy(true);
        try {
            await postJson(appUrl('/locale'), { locale: value });
        } finally {
            // B308: an address with ?lang= would set the old language again on reload, so it gets the new one.
            const url = new URL(window.location.href);
            if (url.searchParams.has('lang')) {
                url.searchParams.set('lang', value);
                window.location.replace(url.toString());
            } else {
                window.location.reload();
            }
        }
    };

    return (
        <select
            value={locale}
            disabled={busy}
            onChange={(e) => change(e.target.value)}
            aria-label={t('header.language')}
            className={cn(
                'bg-pitch-2 min-h-11 rounded-lg border border-white/50 px-2.5 py-2 font-semibold text-white [&>option]:bg-white [&>option]:text-[#10201a]',
                className,
            )}
        >
            {locales.map((l) => (
                <option key={l.code} value={l.code} lang={l.code}>
                    {l.name}
                </option>
            ))}
        </select>
    );
}
