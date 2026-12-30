// "Confirm your email address" (Q21, decisions.md 2026-12-30): shown after a sign-up or an email change while email is
// set up (state "pending"), and as the answer of the emailed link ("confirmed" or "invalid"). The account works meanwhile;
// a confirmed address is needed to accept a parent or guardian request.
import { Head, Link, useForm } from '@inertiajs/react';
import { LoaderCircle } from 'lucide-react';
import { FormEventHandler } from 'react';

import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import AuthLayout from '@/layouts/auth-layout';
import { useT } from '@/lib/i18n';

type Props = {
    state: 'pending' | 'confirmed' | 'invalid';
    email?: string | null;
    sent?: boolean;
    status?: string | null;
    canResend?: boolean;
    continueUrl: string;
};

export default function VerifyEmail({ state, email = null, sent = true, status = null, canResend = false, continueUrl }: Props) {
    const t = useT();
    const { post, processing } = useForm({});
    const pending = state === 'pending';
    const resend = pending || canResend;

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post(route('verification.send'));
    };

    const title = state === 'confirmed' ? 'email_check.confirmed_title' : state === 'invalid' ? 'email_check.invalid_title' : 'email_check.title';
    const description = state === 'confirmed' ? 'email_check.confirmed_text' : state === 'invalid' ? 'email_check.invalid_text' : 'email_check.why';
    const sentTo = (key: string) => {
        const [before, after = ''] = t(key, { email: '\u0000' }).split('\u0000');

        return (
            <>
                {before}
                <bdi className="font-semibold">{email}</bdi>
                {after}
            </>
        );
    };

    return (
        <AuthLayout title={t(title)} description={t(description)}>
            <Head title={t(title)} />

            <div className="space-y-5 text-center">
                {pending && email && <p className="text-sm">{sentTo(sent ? 'email_check.sent_to' : 'email_check.not_sent')}</p>}

                {status === 'link_sent' && email && (
                    <p role="status" className="text-sm font-medium text-green-700">
                        {sentTo('email_check.link_sent')}
                    </p>
                )}
                {status === 'link_failed' && (
                    <p role="alert" className="bg-sun/40 rounded-[10px] p-3 text-sm">
                        {t('email_check.link_failed')}
                    </p>
                )}

                {state === 'invalid' && canResend && email && <p className="text-sm">{sentTo('email_check.invalid_resend')}</p>}

                {resend && (
                    <form onSubmit={submit}>
                        <Button disabled={processing} variant="secondary">
                            {processing && <LoaderCircle className="h-4 w-4 animate-spin" />}
                            {t('email_check.resend')}
                        </Button>
                    </form>
                )}

                <Button asChild>
                    <Link href={continueUrl}>{t(continueUrl === route('login') ? 'email_check.sign_in' : 'email_check.continue')}</Link>
                </Button>

                {resend && (
                    <p className="text-sm">
                        <TextLink href={route('profile.edit')}>{t('email_check.change')}</TextLink>
                    </p>
                )}
            </div>
        </AuthLayout>
    );
}
