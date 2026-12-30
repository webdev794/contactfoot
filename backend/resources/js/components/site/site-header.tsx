import { useT } from '@/lib/i18n';
import { appUrl, isActivePage, pagePath, visibleMenu, type MenuEntry } from '@/lib/site';
import { cn } from '@/lib/utils';
import type { SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/react';
import { Menu, X } from 'lucide-react';
import { useEffect, useRef, useState } from 'react';
import { AccountMenu } from './account-menu';
import { LanguagePicker } from './language-picker';
import { MenuGroup } from './menu-group';
import { NotificationBell } from './notification-bell';

const linkClass =
    'flex min-h-11 items-center rounded-lg px-3.5 py-2.5 font-semibold whitespace-nowrap text-mint hover:bg-pitch-2 hover:text-white xl:px-2.5 2xl:px-3.5';
const activeLinkClass = 'bg-white text-pitch hover:bg-white hover:text-pitch';

export function SiteHeader() {
    const t = useT();
    const page = usePage<SharedData>();
    const { auth } = page.props;
    const menu = visibleMenu(auth.isAdmin, auth.user?.role);
    const [openGroup, setOpenGroup] = useState<string | null>(null);
    const [mobileOpen, setMobileOpen] = useState(false);
    const menuButton = useRef<HTMLButtonElement>(null);

    // Close the mobile menu with Escape; the focus goes back to the menu button.
    useEffect(() => {
        if (!mobileOpen) return;
        const onKey = (e: KeyboardEvent) => {
            if (e.key !== 'Escape') return;
            setMobileOpen(false);
            menuButton.current?.focus();
        };
        document.addEventListener('keydown', onKey);
        return () => document.removeEventListener('keydown', onKey);
    }, [mobileOpen]);

    return (
        <header className="bg-pitch top-0 z-30 text-white sm:sticky">
            <div className="mx-auto flex max-w-[1320px] items-center gap-2 px-[max(4vw,16px)] py-2.5 sm:gap-3">
                {/* On narrow phones the logo shrinks so the header buttons (menu, bell) stay on screen. */}
                <Link href={appUrl('/')} className="me-auto flex min-h-11 min-w-0 shrink items-center rounded-lg sm:shrink-0 xl:me-0">
                    <img
                        src={appUrl('/images/contactfoot-logo.webp')}
                        alt={t('header.logo_alt')}
                        width={226}
                        height={40}
                        className="h-auto max-h-8 w-auto max-w-full rounded-lg sm:max-h-10 xl:max-h-8 2xl:max-h-10"
                    />
                </Link>

                <nav aria-label={t('header.menu')} className="ms-auto hidden xl:block">
                    <ul className="flex items-center gap-0.5 2xl:gap-1">
                        {menu.map((entry) => (
                            <li key={entry.type === 'link' ? entry.page : entry.id}>
                                {entry.type === 'link' ? (
                                    <Link
                                        href={pagePath(entry.page)}
                                        aria-current={isActivePage(page.url, entry.page) ? 'page' : undefined}
                                        className={cn(linkClass, isActivePage(page.url, entry.page) && activeLinkClass)}
                                    >
                                        {t(`nav.${entry.page}`)}
                                    </Link>
                                ) : (
                                    <MenuGroup
                                        label={t(`nav.${entry.id}`)}
                                        open={openGroup === entry.id}
                                        onOpenChange={(o) => setOpenGroup(o ? entry.id : null)}
                                        links={entry.pages.map((p) => ({
                                            href: pagePath(p),
                                            label: t(`nav.${p}`),
                                            active: isActivePage(page.url, p),
                                        }))}
                                    />
                                )}
                            </li>
                        ))}
                    </ul>
                </nav>

                <div className="flex items-center gap-2">
                    <AccountMenu />
                    <NotificationBell />
                    <LanguagePicker className="hidden sm:block" />
                    <button
                        ref={menuButton}
                        type="button"
                        onClick={() => setMobileOpen(!mobileOpen)}
                        aria-expanded={mobileOpen}
                        aria-controls="mobile-menu"
                        aria-label={t('header.menu')}
                        className="hover:bg-pitch-2 grid min-h-11 min-w-11 place-items-center rounded-lg border border-white/50 xl:hidden"
                    >
                        {mobileOpen ? <X aria-hidden className="size-5" /> : <Menu aria-hidden className="size-5" />}
                    </button>
                </div>
            </div>

            <nav id="mobile-menu" aria-label={t('header.menu')} hidden={!mobileOpen} className="border-t border-white/15 xl:hidden">
                <MobileMenu menu={menu} url={page.url} onNavigate={() => setMobileOpen(false)} />
            </nav>
        </header>
    );
}

function MobileMenu({ menu, url, onNavigate }: { menu: MenuEntry[]; url: string; onNavigate: () => void }) {
    const t = useT();
    const item = (id: Parameters<typeof pagePath>[0]) => (
        <li key={id}>
            <Link
                href={pagePath(id)}
                onClick={onNavigate}
                aria-current={isActivePage(url, id) ? 'page' : undefined}
                className={cn(linkClass, isActivePage(url, id) && activeLinkClass)}
            >
                {t(`nav.${id}`)}
            </Link>
        </li>
    );

    return (
        <div className="mx-auto max-h-[calc(100vh-64px)] max-w-[1320px] overflow-y-auto px-[max(4vw,16px)] pt-2 pb-4">
            <ul className="grid gap-1 sm:grid-cols-2">{menu.filter((e) => e.type === 'link').map((e) => e.type === 'link' && item(e.page))}</ul>
            <div className="mt-2 grid gap-x-4 sm:grid-cols-2 lg:grid-cols-4">
                {menu.map(
                    (e) =>
                        e.type === 'group' && (
                            <section key={e.id} className="mt-3">
                                <h2 className="text-chalk px-3.5 pb-1 font-sans text-sm font-semibold tracking-wide uppercase">{t(`nav.${e.id}`)}</h2>
                                <ul className="grid gap-1">{e.pages.map(item)}</ul>
                            </section>
                        ),
                )}
            </div>
            <div className="mt-4 sm:hidden">
                <LanguagePicker className="w-full" />
            </div>
        </div>
    );
}
