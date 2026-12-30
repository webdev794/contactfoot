import { FieldError } from '@/components/passport/fields';
import { useDataSaver, useDataSaverChoice } from '@/lib/data-saver';
import { useT } from '@/lib/i18n';
import type { SharedData } from '@/types';
import { router, usePage } from '@inertiajs/react';
import { DATA_SAVER_CHOICES } from '@shared/dataSaver';
import { useState } from 'react';

/**
 * Data saver (decisions.md 2026-12-30): the account's choice, saved on change (PATCH settings/data-saver) and shown on
 * My passport (where the prototype has it) and Settings › Appearance (every account type). Guests: automatic, a note.
 */
export function DataSaverSetting({ className }: { className?: string }) {
    const t = useT();
    const signedIn = usePage<SharedData>().props.auth.user != null;
    const choice = useDataSaverChoice();
    const on = useDataSaver();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | undefined>();

    const change = (value: string) => {
        setBusy(true);
        setError(undefined);
        router.patch(
            route('data-saver.update'),
            { data_saver: value },
            {
                preserveScroll: true,
                preserveState: true,
                onError: (errors) => setError(errors.data_saver ?? Object.values(errors)[0]),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <fieldset className={className} id="data-saver">
            <legend className="font-semibold">{t('data_saver.title')}</legend>
            <p className="text-mute mt-1 text-sm">{t('passport.data_saver')}</p>
            {signedIn ? (
                <div className="mt-2 grid gap-1">
                    {DATA_SAVER_CHOICES.map((value) => (
                        <label key={value} className="flex min-h-10 items-center gap-2.5 text-sm">
                            <input
                                type="radio"
                                name="data_saver"
                                value={value}
                                checked={choice === value}
                                disabled={busy}
                                onChange={() => change(value)}
                                className="accent-pitch size-5 shrink-0"
                            />
                            <span>{t(`data_saver.choice.${value}`)}</span>
                        </label>
                    ))}
                </div>
            ) : (
                <p className="text-mute mt-1 text-sm">{t('data_saver.guest')}</p>
            )}
            <p className="mt-1 text-sm" aria-live="polite">
                {t(on ? 'data_saver.state_on' : 'data_saver.state_off')}
            </p>
            <FieldError message={error} />
        </fieldset>
    );
}
