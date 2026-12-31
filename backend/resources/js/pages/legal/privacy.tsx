import { LegalContact, legalLink, LegalPage, LegalSection } from '@/components/legal/legal-page';
import { useT } from '@/lib/i18n';
import { Link } from '@inertiajs/react';

/**
 * Privacy policy (/privacy, decisions.md 2026-12-28): what Contactfoot collects and why, written from what the site
 * really stores; who sees what (minors' rules), how long it is kept, Copy my data and Erase, contact. Public draft for
 * the client's lawyer. Menu and button names come from their own keys, so the text follows them.
 */
export default function Privacy({ updated, sessionMinutes }: { updated: string; sessionMinutes: number }) {
    const t = useT();
    const names = {
        passport: t('nav.passport'),
        career: t('nav.career'),
        community: t('nav.community'),
        value: t('nav.value'),
        trial_days: t('nav.trial_days'),
        scholarships: t('nav.scholarships'),
        settings: t('header.settings'),
        account: t('header.account'),
        copy: t('account.copy_data'),
        remember: t('account.remember'),
        deleted: t('messages.deleted_user'),
    };
    const items = (section: string, keys: string[], extra: Record<string, string | number> = {}) =>
        keys.map((key) => t(`privacy.${section}.${key}`, { ...names, ...extra }));

    return (
        <LegalPage title={t('privacy.title')} subtitle={t('privacy.subtitle')} updated={updated}>
            <p className="text-[15px]">{t('privacy.intro')}</p>
            <LegalSection
                id="collect"
                title={t('privacy.collect.title')}
                items={items('collect', [
                    'account',
                    'birth',
                    'passport',
                    'media',
                    'activity',
                    'message_files',
                    'reports',
                    'guardian',
                    'clubs',
                    'technical',
                    'not',
                ])}
            />
            <LegalSection id="why" title={t('privacy.why.title')} items={items('why', ['service', 'safety', 'verify', 'notify', 'never'])} />
            <LegalSection id="who" title={t('privacy.who.title')} items={items('who', ['public', 'talent', 'minors', 'private', 'team'])} />
            <LegalSection
                id="services"
                title={t('privacy.services.title')}
                items={items('services', ['hosting', 'fonts', 'email', 'video', 'push'])}
            />
            <LegalSection id="cookies" title={t('privacy.cookies.title')}>
                <p className="mt-2 text-[15px]">{t('privacy.cookies.text', names)}</p>
            </LegalSection>
            <LegalSection
                id="keep"
                title={t('privacy.keep.title')}
                items={items('keep', ['account', 'session', 'after'], { minutes: sessionMinutes })}
            />
            <LegalSection
                id="rights"
                title={t('privacy.rights.title')}
                items={[
                    t('privacy.rights.copy', names),
                    t('privacy.rights.edit', names),
                    <>
                        {t('privacy.rights.erase')}{' '}
                        <Link href={route('account_deletion')} className={legalLink}>
                            {t('deletion.link')}
                        </Link>
                    </>,
                    t('privacy.rights.ask'),
                ]}
            />
            <LegalSection id="security" title={t('privacy.security.title')}>
                <p className="mt-2 text-[15px]">{t('privacy.security.text')}</p>
            </LegalSection>
            <LegalSection id="contact" title={t('privacy.contact.title')}>
                <p className="mt-2 text-[15px]">{t('privacy.contact.text')}</p>
                <LegalContact />
                <p className="text-mute mt-3 text-[13px]">{t('privacy.changes')}</p>
            </LegalSection>
        </LegalPage>
    );
}
