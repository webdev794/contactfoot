import { useAppMode } from '@/lib/app-mode';
import { opensNewTab } from '@shared/links';
import type { AnchorHTMLAttributes, ReactNode } from 'react';

type Props = Omit<AnchorHTMLAttributes<HTMLAnchorElement>, 'target' | 'href'> & {
    href: string;
    /** Screen-reader text added after the link when it opens a new tab (e.g. "(opens in a new tab)"). */
    newTabLabel?: string;
    children: ReactNode;
};

/**
 * A link the website opens in a new tab (so what was typed on the page stays, or to keep the page open). Inside the phone
 * app (Website app mode, decisions.md 2026-12-24) a link to the same site opens in the same view instead, so it stays in
 * the app (a WebView has no tabs); links to other sites keep target="_blank" and the app opens them in the phone's browser.
 */
export function NewTabLink({ href, newTabLabel, rel = 'noopener noreferrer', children, ...rest }: Props) {
    const appMode = useAppMode();
    const pageUrl = typeof window === 'undefined' ? 'http://localhost/' : window.location.href;
    const newTab = opensNewTab(href, pageUrl, appMode);

    return (
        <a href={href} {...(newTab ? { target: '_blank', rel } : {})} {...rest}>
            {children}
            {newTab && newTabLabel && <span className="sr-only"> {newTabLabel}</span>}
        </a>
    );
}
