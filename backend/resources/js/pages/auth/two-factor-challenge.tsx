import { Head, Link, useForm } from '@inertiajs/react';
import { LoaderCircle } from 'lucide-react';
import { FormEventHandler } from 'react';

import InputError from '@/components/input-error';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AuthLayout from '@/layouts/auth-layout';
import { useT } from '@/lib/i18n';

/**
 * The second step of an admin's sign-in (decisions.md 2026-12-30): a code from the authenticator app or a recovery code,
 * in one field (TwoFactorChallengeController; errors are translation keys).
 */
export default function TwoFactorChallenge() {
    const t = useT();
    const { data, setData, post, processing, errors, reset } = useForm({ code: '' });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post(route('two_factor.challenge.store'), { onFinish: () => reset('code') });
    };

    return (
        <AuthLayout title={t('two_factor.challenge.title')} description={t('two_factor.challenge.text')}>
            <Head title={t('two_factor.challenge.title')} />

            <form onSubmit={submit} noValidate>
                <div className="space-y-6">
                    <div className="grid gap-2">
                        <Label htmlFor="code">{t('two_factor.challenge.label')}</Label>
                        <Input
                            id="code"
                            name="code"
                            dir="ltr"
                            inputMode="text"
                            autoComplete="one-time-code"
                            autoCapitalize="none"
                            spellCheck={false}
                            maxLength={64}
                            value={data.code}
                            autoFocus
                            aria-invalid={!!errors.code || undefined}
                            onChange={(e) => setData('code', e.target.value)}
                        />
                        <InputError message={errors.code} />
                    </div>

                    <Button className="w-full" disabled={processing || data.code.trim() === ''}>
                        {processing && <LoaderCircle className="h-4 w-4 animate-spin" />}
                        {t('two_factor.challenge.submit')}
                    </Button>

                    <p className="text-center text-sm">
                        <Link href={route('login')} className="text-pitch-2 dark:text-sun font-semibold underline">
                            {t('two_factor.challenge.back')}
                        </Link>
                    </p>
                </div>
            </form>
        </AuthLayout>
    );
}
