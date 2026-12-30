import { initials } from '@/lib/site';
import { cn } from '@/lib/utils';
import { useState } from 'react';

/**
 * A player's round avatar on the pages clubs use (For clubs, Compare players, Free agents; decisions.md 2026-12-30):
 * the profile photo through the viewer's short-lived link (ProfilePhoto::urlFor), else the initials as before.
 * A link that fails to load (expired, photo removed) falls back to the initials.
 */
export function PlayerAvatar({
    url,
    name,
    className,
    decorative = false,
}: {
    url: string | null | undefined;
    name: string;
    className?: string;
    /** alt="" where the name is in the same label (a table's column header). */
    decorative?: boolean;
}) {
    const [failed, setFailed] = useState<string | null>(null);
    if (url && url !== failed) {
        return (
            <img
                src={url}
                alt={decorative ? '' : name}
                loading="lazy"
                decoding="async"
                onError={() => setFailed(url)}
                className={cn('block shrink-0 rounded-full object-cover', className)}
            />
        );
    }
    return (
        <span
            aria-hidden
            className={cn('bg-sun font-display flex shrink-0 items-center justify-center rounded-full font-extrabold text-[#2b2000]', className)}
        >
            {initials(name)}
        </span>
    );
}
