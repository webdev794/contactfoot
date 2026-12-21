import { useT } from '@/lib/i18n';
import { appUrl } from '@/lib/site';
import { cn } from '@/lib/utils';

/**
 * The site's own logo (same picture as the public header), used by the Settings side menu and the sign-in pages (B109;
 * replaced the starter kit's Laravel logo). Base-aware path: the site may run in a subfolder (/ContactFoot).
 * In the collapsed side menu only the ball on its left side shows.
 */
export default function AppLogo({ className }: { className?: string }) {
    const t = useT();

    return (
        <img
            src={appUrl('/images/contactfoot-logo.webp')}
            alt={t('header.logo_alt')}
            width={226}
            height={40}
            className={cn('h-8 w-auto max-w-full rounded-md object-cover object-left group-data-[collapsible=icon]:w-8', className)}
        />
    );
}
