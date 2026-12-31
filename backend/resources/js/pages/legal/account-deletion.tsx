import { LegalContact, legalLink, LegalPage, LegalSection } from '@/components/legal/legal-page';
import { panel } from '@/components/network/directory';
import { btnSun } from '@/components/opportunities/offer-card';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import type { SharedData } from '@/types';
import { Link, usePage } from '@inertiajs/react';

/**
 * Account deletion (/account-deletion, decisions.md 2026-12-28): the page Google Play asks for. Public, no sign-in: how
 * to erase the account in the app or on the website (the account dialog's "Erase my data", or Settings › Profile ›
 * Delete account), what is deleted and what is kept (User::booted, B79), and how to ask by email without signing in.
 * Signed-in members get a button to the delete section of their Settings.
 */
export default function AccountDeletion({ updated }: { updated: string }) {
    const t = useT();
    const user = usePage<SharedData>().props.auth.user;
    const names = {
        passport: t('nav.passport'),
        career: t('nav.career'),
        community: t('nav.community'),
        account: t('header.account'),
        erase: t('account.erase_data'),
        confirm: t('account.confirm_erase'),
        copy: t('account.copy_data'),
        settings: t('header.settings'),
        profile: t('settings.nav.profile'),
        delete: t('settings.delete.heading'),
        deleted: t('messages.deleted_user'),
        file_deleted: t('messages.attach.removed'),
    };
    const items = (section: string, keys: string[]) => keys.map((key) => t(`deletion.${section}.${key}`, names));

    return (
        <LegalPage title={t('deletion.title')} subtitle={t('deletion.subtitle')} updated={updated}>
            {user && (
                <div className={cn(panel, 'flex flex-wrap items-center gap-3')}>
                    <p className="me-auto text-[15px]">{t('deletion.signed_in')}</p>
                    <Link href={`${route('profile.edit')}#delete-account`} className={btnSun}>
                        {t('deletion.go_settings')}
                    </Link>
                </div>
            )}
            <LegalSection id="how" title={t('deletion.how.title')} items={items('how', ['app', 'web', 'settings', 'copy', 'now'])} />
            <LegalSection
                id="deleted"
                title={t('deletion.deleted.title')}
                items={items('deleted', ['profile', 'message_files', 'guardian', 'community', 'conversations'])}
            />
            <LegalSection id="kept" title={t('deletion.kept.title')} items={items('kept', ['messages', 'reported', 'reports', 'club'])} />
            <LegalSection id="email" title={t('deletion.email.title')}>
                <p className="mt-2 text-[15px]">{t('deletion.email.text')}</p>
                <LegalContact />
            </LegalSection>
            <p className="text-[15px]">
                {t('deletion.privacy')}{' '}
                <Link href={route('privacy')} className={legalLink}>
                    {t('privacy.title')}
                </Link>
            </p>
        </LegalPage>
    );
}
