// Settings › Emails (decisions.md 2026-12-30 "Bell emails"): which bells Contactfoot also sends by email. Both choices on by
// default; both off = no emails. Notes: email not set up yet (nothing is sent), the address still to confirm, under 18.
import { Head, Link, useForm } from '@inertiajs/react';
import { FormEventHandler } from 'react';

import HeadingSmall from '@/components/heading-small';
import { FieldError } from '@/components/passport/fields';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import SettingsLayout from '@/layouts/settings/layout';
import { useT } from '@/lib/i18n';
import { appUrl } from '@/lib/site';
import { type BreadcrumbItem } from '@/types';

type Props = {
    choices: { updates: boolean; messages: boolean };
    email: string;
    setUp: boolean;
    unconfirmed: boolean;
    minor: boolean;
    hours: number;
};

export default function Emails({ choices, email, setUp, unconfirmed, minor, hours }: Props) {
    const t = useT();
    const breadcrumbs: BreadcrumbItem[] = [{ title: t('settings.emails.title'), href: appUrl('/settings/emails') }];
    const { data, setData, patch, processing, errors, recentlySuccessful } = useForm({ updates: choices.updates, messages: choices.messages });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        patch(route('emails.update'), { preserveScroll: true });
    };

    const [before, after = ''] = t('settings.emails.address', { email: '\u0000' }).split('\u0000');
    const none = !data.updates && !data.messages;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={t('settings.emails.title')} />

            <SettingsLayout>
                <div className="space-y-6">
                    <HeadingSmall title={t('settings.emails.title')} description={t('settings.emails.text')} />

                    {!setUp && (
                        <p role="status" className="bg-soft rounded-[10px] p-3 text-sm">
                            {t('settings.emails.not_set_up')}
                        </p>
                    )}
                    {setUp && unconfirmed && (
                        <p role="status" className="bg-sun/40 rounded-[10px] p-3 text-sm">
                            {t('settings.emails.unconfirmed')}{' '}
                            <Link href={route('verification.notice')} className="text-pitch-2 dark:text-sun font-semibold underline">
                                {t('settings.emails.confirm_link')}
                            </Link>
                        </p>
                    )}
                    {minor && <p className="bg-soft rounded-[10px] p-3 text-sm">{t('settings.emails.minor')}</p>}

                    <p className="text-sm">
                        {before}
                        <bdi className="font-semibold">{email}</bdi>
                        {after}
                    </p>

                    <form onSubmit={submit} className="space-y-4">
                        <fieldset className="space-y-3">
                            <legend className="sr-only">{t('settings.emails.title')}</legend>
                            <label className="flex items-start gap-3">
                                <input
                                    type="checkbox"
                                    checked={data.updates}
                                    onChange={(e) => setData('updates', e.target.checked)}
                                    className="accent-pitch mt-0.5 size-5 shrink-0"
                                />
                                <span>
                                    <span className="block font-semibold">{t('settings.emails.updates')}</span>
                                    <span className="text-mute block text-sm">
                                        {t(minor ? 'settings.emails.updates_text_minor' : 'settings.emails.updates_text')}
                                    </span>
                                </span>
                            </label>
                            <label className="flex items-start gap-3">
                                <input
                                    type="checkbox"
                                    checked={data.messages}
                                    onChange={(e) => setData('messages', e.target.checked)}
                                    className="accent-pitch mt-0.5 size-5 shrink-0"
                                />
                                <span>
                                    <span className="block font-semibold">{t('settings.emails.messages')}</span>
                                    <span className="text-mute block text-sm">
                                        {t(minor ? 'settings.emails.messages_text_minor' : 'settings.emails.messages_text', { hours })}
                                    </span>
                                </span>
                            </label>
                        </fieldset>
                        <p className="text-mute text-sm" aria-live="polite">
                            {t(none ? 'settings.emails.none' : 'settings.emails.bell_note')}
                        </p>
                        <FieldError message={errors.updates ?? errors.messages} />

                        <div className="flex flex-wrap items-center gap-4">
                            <Button disabled={processing} className="min-h-11">
                                {t('settings.emails.save')}
                            </Button>
                            {recentlySuccessful && (
                                <p role="status" className="text-sm text-green-700 dark:text-green-400">
                                    {t('settings.emails.saved')}
                                </p>
                            )}
                        </div>
                    </form>
                </div>
            </SettingsLayout>
        </AppLayout>
    );
}
