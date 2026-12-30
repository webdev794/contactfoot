import { Head } from '@inertiajs/react';

import AppearanceTabs from '@/components/appearance-tabs';
import HeadingSmall from '@/components/heading-small';
import { DataSaverSetting } from '@/components/media/data-saver-setting';
import { type BreadcrumbItem } from '@/types';

import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { useT } from '@/lib/i18n';
import { appUrl } from '@/lib/site';

export default function Appearance() {
    const t = useT();
    const breadcrumbs: BreadcrumbItem[] = [{ title: t('settings.appearance.title'), href: appUrl('/settings/appearance') }];
    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('settings.appearance.title')} />

            <SettingsLayout>
                <div className="space-y-6">
                    <HeadingSmall title={t('settings.appearance.title')} description={t('settings.appearance.text')} />
                    <AppearanceTabs />
                    <DataSaverSetting />
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
