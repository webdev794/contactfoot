import { Button } from '@/components/ui/button';
import { useAppMode } from '@/lib/app-mode';
import { useT } from '@/lib/i18n';
import { appUrl } from '@/lib/site';
import { cn } from '@/lib/utils';
import { type NavItem } from '@/types';
import { Link, router } from '@inertiajs/react';

export default function SettingsLayout({ children }: { children: React.ReactNode }) {
    const t = useT();
    const appMode = useAppMode();
    const currentPath = window.location.pathname;
    const sidebarNavItems: NavItem[] = [
        { title: t('settings.nav.profile'), url: appUrl('/settings/profile'), icon: null },
        { title: t('account.password'), url: appUrl('/settings/password'), icon: null },
        { title: t('settings.nav.appearance'), url: appUrl('/settings/appearance'), icon: null },
        { title: t('settings.nav.emails'), url: appUrl('/settings/emails'), icon: null },
    ];

    return (
        // The title and description are in the green band (AppLayout); the tabs are a row on a phone, a column from lg.
        <div className="flex min-w-0 flex-col gap-6 lg:flex-row lg:gap-10">
            <aside className="w-full min-w-0 lg:w-52 lg:shrink-0">
                <nav aria-label={t('header.settings')} className="flex flex-wrap gap-2 lg:flex-col">
                    {sidebarNavItems.map((item) => (
                        <Button
                            key={item.url}
                            variant="ghost"
                            asChild
                            className={cn('border-line text-ink hover:border-pitch-2 justify-start border lg:w-full', {
                                'bg-soft border-pitch-2 text-pitch-2 dark:text-sun': currentPath === item.url,
                            })}
                        >
                            <Link href={item.url} prefetch aria-current={currentPath === item.url ? 'page' : undefined}>
                                {item.title}
                            </Link>
                        </Button>
                    ))}
                </nav>
                {/* App mode (inside the phone app): the website's header with the account menu is hidden, so "Copy my data"
                        (a plain file download) and "Sign out" are here. */}
                {appMode && (
                    <div className="mt-4 flex flex-wrap gap-2 lg:flex-col">
                        <Button variant="outline" size="sm" asChild className="min-h-11">
                            <a href={appUrl('/account/export')} download="contactfoot-my-data.json">
                                {t('account.copy_data')}
                            </a>
                        </Button>
                        <Button
                            variant="outline"
                            size="sm"
                            className="min-h-11"
                            onClick={() => {
                                router.flushAll();
                                router.post(appUrl('/logout'));
                            }}
                        >
                            {t('account.sign_out')}
                        </Button>
                    </div>
                )}
            </aside>

            <div className="min-w-0 flex-1 lg:max-w-2xl">
                <section className="border-line bg-surface min-w-0 space-y-12 rounded-[14px] border p-[18px] [overflow-wrap:anywhere] sm:p-6">
                    {children}
                </section>
            </div>
        </div>
    );
}
