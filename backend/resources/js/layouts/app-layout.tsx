import AppLayoutTemplate from '@/layouts/app/app-sidebar-layout';
import { useAppMode } from '@/lib/app-mode';
import { type BreadcrumbItem } from '@/types';

interface AppLayoutProps {
    children: React.ReactNode;
    breadcrumbs?: BreadcrumbItem[];
}

/**
 * Frame of the Settings pages (starter-kit side menu). In app mode (inside the phone app, decisions.md 2026-12-24) the
 * side menu and its top bar are left out: the app has its own menu, and the Settings tabs stay in the page.
 */
export default function AppLayout({ children, breadcrumbs, ...props }: AppLayoutProps) {
    const appMode = useAppMode();
    if (appMode) {
        return (
            <div className="bg-background text-foreground min-h-screen overflow-x-clip" data-app-mode="">
                {children}
            </div>
        );
    }

    return (
        <AppLayoutTemplate breadcrumbs={breadcrumbs} {...props}>
            {children}
        </AppLayoutTemplate>
    );
}
