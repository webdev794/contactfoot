import { SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';

interface AuthLayoutProps {
    children: React.ReactNode;
    name?: string;
    title?: string;
    description?: string;
}

/**
 * Frame of the sign-in pages (/login, /register, password reset, verify email, confirm password): the website's own frame
 * (header with the logo and language picker, green title band, footer; in the phone app the app-mode frame) with the form
 * in a card, so they look like the rest of the site (decisions.md 2026-12-28). The title is the page's h1, in the band.
 */
export default function AuthSimpleLayout({ children, title, description }: AuthLayoutProps) {
    return (
        <SiteLayout hero={<SiteHero title={title ?? ''} subtitle={description} />}>
            <div className="border-line bg-surface mx-auto w-full max-w-md min-w-0 rounded-[14px] border p-[18px] [overflow-wrap:anywhere] sm:p-6">
                {children}
            </div>
        </SiteLayout>
    );
}
