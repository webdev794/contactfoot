import { AccountMenu, btnGhost, openAuthDialog } from '@/components/site/account-menu';
import { AssistantButton } from '@/components/site/assistant-button';
import { RequestNotice } from '@/components/site/request-notice';
import { SiteHeader } from '@/components/site/site-header';
import { useAppMode } from '@/lib/app-mode';
import { useT } from '@/lib/i18n';
import { appUrl, CONTACT } from '@/lib/site';
import type { SharedData } from '@/types';
import { Link, router, usePage } from '@inertiajs/react';
import { ReactNode } from 'react';

/**
 * Public website frame: header, page content, green footer and the floating AI assistant button. In app mode (the page is
 * shown inside the phone app, decisions.md 2026-12-24) the header, footer and floating button are left out: the app has
 * its own tabs, menu, language picker and bell. The account dialog stays (the pages' "Sign in" buttons open it) and a
 * short account bar at the end of the page keeps "My account" and "Sign out" (or "Sign in") reachable.
 */
export default function SiteLayout({ hero, children }: { hero?: ReactNode; children: ReactNode }) {
    const t = useT();
    const appMode = useAppMode();

    if (appMode) {
        return (
            <div className="bg-page text-ink flex min-h-screen flex-col overflow-x-clip" data-app-mode="">
                <AccountMenu trigger={false} />
                {hero}
                <main id="main" className="mx-auto w-full max-w-[1320px] flex-1 px-[max(4vw,16px)] pt-6 pb-6">
                    {children}
                </main>
                <AppAccountBar />
                <RequestNotice />
            </div>
        );
    }

    return (
        <div className="bg-page text-ink flex min-h-screen flex-col overflow-x-clip">
            <a
                href="#main"
                className="bg-sun sr-only z-50 rounded-lg px-4 py-2 font-semibold text-[#2b2000] focus:not-sr-only focus:absolute focus:start-4 focus:top-4"
            >
                {t('header.skip')}
            </a>
            <SiteHeader />
            {hero}
            <main id="main" className="mx-auto w-full max-w-[1320px] flex-1 px-[max(4vw,16px)] pt-6 pb-12">
                {children}
            </main>
            <footer className="bg-pitch text-chalk text-sm">
                <div className="mx-auto flex max-w-[1320px] flex-wrap justify-between gap-5 px-[max(4vw,16px)] pt-[22px] pb-[84px]">
                    <span>{t('footer.copyright', { year: new Date().getFullYear() })}</span>
                    <span className="flex flex-wrap gap-x-3">
                        <Link href={route('privacy')} className="hover:text-white hover:underline">
                            {t('privacy.title')}
                        </Link>
                        <Link href={route('account_deletion')} className="hover:text-white hover:underline">
                            {t('deletion.link')}
                        </Link>
                    </span>
                    <span className="flex flex-wrap gap-x-3">
                        <a href={`mailto:${CONTACT.email}`} className="hover:text-white hover:underline">
                            {CONTACT.email}
                        </a>
                        <a href={`tel:${CONTACT.phone.replace(/\s/g, '')}`} dir="ltr" className="hover:text-white hover:underline">
                            {CONTACT.phone}
                        </a>
                    </span>
                </div>
            </footer>
            <AssistantButton />
            <RequestNotice />
        </div>
    );
}

/** App mode only: the account actions of the hidden header, at the end of every page. */
function AppAccountBar() {
    const t = useT();
    const user = usePage<SharedData>().props.auth.user;

    const signOut = () => {
        router.flushAll();
        router.post(appUrl('/logout'));
    };

    return (
        <section aria-label={t('header.account')} className="border-line border-t">
            <div className="mx-auto flex max-w-[1320px] flex-wrap items-center gap-2.5 px-[max(4vw,16px)] py-4">
                {user ? (
                    <>
                        <span className="text-mute me-auto min-w-0 text-sm [overflow-wrap:anywhere]">
                            {t('app_mode.signed_in_as', { name: `\u2068${user.name}\u2069` })}
                        </span>
                        <button type="button" onClick={() => openAuthDialog('signin')} className={btnGhost}>
                            {t('header.account')}
                        </button>
                        <button type="button" onClick={signOut} className={btnGhost}>
                            {t('account.sign_out')}
                        </button>
                    </>
                ) : (
                    <>
                        <button type="button" onClick={() => openAuthDialog('signin')} className={btnGhost}>
                            {t('header.sign_in')}
                        </button>
                        <button type="button" onClick={() => openAuthDialog('create')} className={btnGhost}>
                            {t('account.create_submit')}
                        </button>
                    </>
                )}
                {/* The footer with these links is hidden in the app; Google Play asks that both pages stay reachable. */}
                <span className="text-mute flex basis-full flex-wrap gap-x-3 text-sm">
                    <Link href={route('privacy')} className="underline underline-offset-2">
                        {t('privacy.title')}
                    </Link>
                    <Link href={route('account_deletion')} className="underline underline-offset-2">
                        {t('deletion.link')}
                    </Link>
                </span>
            </div>
        </section>
    );
}
