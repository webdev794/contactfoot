import { NavMain } from '@/components/nav-main';
import { NavUser } from '@/components/nav-user';
import { Sidebar, SidebarContent, SidebarFooter, SidebarHeader, SidebarMenu, SidebarMenuButton, SidebarMenuItem } from '@/components/ui/sidebar';
import { useLocale, useT } from '@/lib/i18n';
import { appUrl } from '@/lib/site';
import { type NavItem } from '@/types';
import { Link } from '@inertiajs/react';
import { localeDir } from '@shared/i18n';
import { LayoutGrid } from 'lucide-react';
import AppLogo from './app-logo';

/**
 * Side menu of the Settings pages (starter-kit shell). B103: translated, on the right in Arabic (right-to-left); the
 * starter kit's "Repository" / "Documentation" links to Laravel's own pages are gone.
 */
export function AppSidebar() {
    const t = useT();
    const { locale } = useLocale();
    const mainNavItems: NavItem[] = [{ title: t('nav.home'), url: appUrl('/'), icon: LayoutGrid }];

    return (
        <Sidebar collapsible="icon" variant="inset" side={localeDir(locale) === 'rtl' ? 'right' : 'left'}>
            <SidebarHeader>
                <SidebarMenu>
                    <SidebarMenuItem>
                        <SidebarMenuButton size="lg" asChild>
                            <Link href={appUrl('/')} prefetch>
                                <AppLogo />
                            </Link>
                        </SidebarMenuButton>
                    </SidebarMenuItem>
                </SidebarMenu>
            </SidebarHeader>

            <SidebarContent>
                <NavMain items={mainNavItems} />
            </SidebarContent>

            <SidebarFooter className="mt-auto">
                <NavUser />
            </SidebarFooter>
        </Sidebar>
    );
}
