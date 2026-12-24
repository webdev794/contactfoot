import { NotificationFeed } from '@/components/site/notification-bell';
import { SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { useT } from '@/lib/i18n';
import { Head } from '@inertiajs/react';

/**
 * Notifications as a page (Website app mode, decisions.md 2026-12-24): the phone app's bell opens it, because the website's
 * header with its bell is hidden in the app. The same list as the bell's panel (the latest 10, marked read on opening).
 */
export default function AppNotifications() {
    const t = useT();

    return (
        <SiteLayout hero={<SiteHero title={t('notifications.title')} subtitle={t('app_mode.notifications_text')} />}>
            <Head title={t('notifications.title')} />
            <section className="border-line bg-surface mx-auto max-w-2xl rounded-[14px] border px-5 py-3">
                <NotificationFeed active />
            </section>
        </SiteLayout>
    );
}
