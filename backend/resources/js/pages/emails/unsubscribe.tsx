// The bell emails' unsubscribe link (decisions.md 2026-12-30 "Bell emails"): no sign-in, nothing about the account shown.
// Opening the link changes nothing (mail scanners open links); one button stops this kind of email, the other all of them.
import { Head, Link, router } from '@inertiajs/react';
import { useState } from 'react';

import { Button } from '@/components/ui/button';
import AuthLayout from '@/layouts/auth-layout';
import { useT } from '@/lib/i18n';

type Props = {
    state: 'ask' | 'invalid';
    kind: 'updates' | 'messages';
    done: 'updates' | 'messages' | 'all' | null;
    action: string | null;
};

export default function Unsubscribe({ state, kind, done, action }: Props) {
    const t = useT();
    const [processing, setProcessing] = useState(false);

    const send = (choice: 'this' | 'all') => {
        if (!action) return;
        router.post(action, { choice }, { preserveScroll: true, onStart: () => setProcessing(true), onFinish: () => setProcessing(false) });
    };

    const settings = (
        <p className="text-sm">
            <Link href={route('emails.edit')} className="text-pitch-2 dark:text-sun font-semibold underline">
                {t('emails.unsubscribe.settings')}
            </Link>
        </p>
    );

    if (state === 'invalid') {
        return (
            <AuthLayout title={t('emails.unsubscribe.invalid_title')} description={t('emails.unsubscribe.invalid_text')}>
                <Head title={t('emails.unsubscribe.invalid_title')} />
                <div className="text-center">{settings}</div>
            </AuthLayout>
        );
    }

    const title = done ? (done === 'all' ? 'emails.unsubscribe.done_all' : 'emails.unsubscribe.done_this') : 'emails.unsubscribe.title';
    const description = done
        ? 'emails.unsubscribe.done_text'
        : kind === 'messages'
          ? 'emails.unsubscribe.messages_text'
          : 'emails.unsubscribe.updates_text';

    return (
        <AuthLayout title={t(title)} description={t(description)}>
            <Head title={t(title)} />
            <div className="space-y-4 text-center">
                {done ? (
                    <p role="status" className="sr-only">
                        {t(title)}
                    </p>
                ) : (
                    <div className="flex flex-col items-center gap-3">
                        <Button type="button" disabled={processing} className="min-h-11" onClick={() => send('this')}>
                            {t(kind === 'messages' ? 'emails.unsubscribe.stop_messages' : 'emails.unsubscribe.stop_updates')}
                        </Button>
                        <Button type="button" disabled={processing} variant="secondary" className="min-h-11" onClick={() => send('all')}>
                            {t('emails.unsubscribe.stop_all')}
                        </Button>
                    </div>
                )}
                {settings}
            </div>
        </AuthLayout>
    );
}
