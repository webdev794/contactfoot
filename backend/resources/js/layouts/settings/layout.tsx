import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import { Separator } from '@/components/ui/separator';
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
    ];

    return (
        <div className="px-4 py-6">
            <Heading title={t('header.settings')} description={t('settings.description')} />

            <div className="flex flex-col space-y-8 lg:flex-row lg:space-y-0 lg:space-x-12">
                <aside className="w-full max-w-xl lg:w-48">
                    <nav className="flex flex-col space-y-1 space-x-0">
                        {sidebarNavItems.map((item) => (
                            <Button
                                key={item.url}
                                size="sm"
                                variant="ghost"
                                asChild
                                className={cn('w-full justify-start', {
                                    'bg-muted': currentPath === item.url,
                                })}
                            >
                                <Link href={item.url} prefetch>
                                    {item.title}
                                </Link>
                            </Button>
                        ))}
                    </nav>
                    {/* App mode (inside the phone app): the website's header with the account menu is hidden, so "Copy my data"
                        (a plain file download) and "Sign out" are here. */}
                    {appMode && (
                        <div className="mt-4 flex flex-wrap gap-2 lg:flex-col">
                            <Button variant="outline" size="sm" asChild>
                                <a href={appUrl('/account/export')} download="contactfoot-my-data.json">
                                    {t('account.copy_data')}
                                </a>
                            </Button>
                            <Button
                                variant="outline"
                                size="sm"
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

                <Separator className="my-6 md:hidden" />

                <div className="flex-1 md:max-w-2xl">
                    <section className="max-w-xl space-y-12">{children}</section>
                </div>
            </div>
        </div>
    );
}
