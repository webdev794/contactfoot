import { SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { useAppMode } from '@/lib/app-mode';
import { useT } from '@/lib/i18n';
import { type BreadcrumbItem } from '@/types';

interface AppLayoutProps {
    children: React.ReactNode;
    /** Kept for the pages' calls; the website's frame shows the page title in the green band instead. */
    breadcrumbs?: BreadcrumbItem[];
}

/**
 * Frame of the Settings pages: the website's own frame (header, green "Settings" band, footer) instead of the starter
 * kit's side menu, so they look like the rest of the site (decisions.md 2026-12-28). In app mode (inside the phone app,
 * decisions.md 2026-12-24) only the band and the page: the app has its own menu, and the Settings tabs, "Copy my data"
 * and "Sign out" stay in the page.
 */
export default function AppLayout({ children }: AppLayoutProps) {
    const t = useT();
    const appMode = useAppMode();
    const hero = <SiteHero title={t('header.settings')} subtitle={t('settings.description')} />;

    if (appMode) {
        return (
            <div className="bg-page text-ink min-h-screen overflow-x-clip" data-app-mode="">
                <main id="main" tabIndex={-1} className="[box-shadow:none] outline-none">
                    {hero}
                    <div className="mx-auto w-full max-w-[1320px] px-[max(4vw,16px)] pt-6 pb-6">{children}</div>
                </main>
            </div>
        );
    }

    return <SiteLayout hero={hero}>{children}</SiteLayout>;
}
