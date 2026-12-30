import { AdminShell, DecisionDialog, isolate, sub, tag, type AdminFrame } from '@/components/admin/admin-shell';
import { fieldLabel, panel } from '@/components/network/directory';
import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { FieldError, inputClass } from '@/components/passport/fields';
import { useLocale, useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { router } from '@inertiajs/react';
import { shortDate } from '@shared/i18n';
import { FormEvent, useState } from 'react';

/**
 * Administration › Two-factor sign-in (decisions.md 2026-12-30; Admin\TwoFactorController, App\Services\AdminTwoFactors):
 * the admin's own set-up — a time-based key shown in groups of four and as an otpauth:// link (no QR code), confirmed with
 * one code; then 8 recovery codes shown once — and the team's admin accounts, where an admin who uses it resets another
 * admin's (lost phone; never one's own). Errors are translation keys.
 */
type State = 'off' | 'setup' | 'on';

interface Props extends AdminFrame {
    required: boolean;
    own: { state: State; since: string | null; recoveryLeft: number | null; key: string | null; uri: string | null };
    recoveryCodes: string[] | null;
    admins: { id: number; name: string; email: string; me: boolean; suspended: boolean; state: State; since: string | null }[];
    canReset: boolean;
}

function CopyButton({ text, label }: { text: string; label: string }) {
    const t = useT();
    const [copied, setCopied] = useState(false);
    if (typeof navigator === 'undefined' || !navigator.clipboard) return null;
    return (
        <button
            type="button"
            className={btnGhost}
            onClick={() =>
                navigator.clipboard.writeText(text).then(
                    () => setCopied(true),
                    () => setCopied(false),
                )
            }
        >
            {copied ? t('admin.two_factor.copied') : label}
        </button>
    );
}

/** A code form (set-up confirmation, new recovery codes): 6 digits from the app. */
function CodeForm({ routeName, label, submit }: { routeName: string; label: string; submit: string }) {
    const [code, setCode] = useState('');
    const [error, setError] = useState<string | undefined>(undefined);
    const [busy, setBusy] = useState(false);
    const send = (e: FormEvent) => {
        e.preventDefault();
        setBusy(true);
        setError(undefined);
        router.post(route(routeName), { code } as never, {
            preserveScroll: true,
            onError: (errors) => setError(Object.values(errors)[0]),
            onFinish: () => {
                setBusy(false);
                setCode('');
            },
        });
    };
    return (
        <form onSubmit={send} className="mt-2 flex flex-wrap items-end gap-2.5" noValidate>
            <label className={cn(fieldLabel, 'w-44')}>
                {label}
                <input
                    className={inputClass}
                    value={code}
                    onChange={(e) => setCode(e.target.value)}
                    inputMode="numeric"
                    autoComplete="one-time-code"
                    maxLength={12}
                    dir="ltr"
                    aria-invalid={!!error || undefined}
                />
            </label>
            <button type="submit" className={btnPitch} disabled={busy || code.trim() === ''}>
                {submit}
            </button>
            <div className="basis-full">
                <FieldError message={error} />
            </div>
        </form>
    );
}

export default function AdminTwoFactor(props: Props) {
    const t = useT();
    const { intl } = useLocale();
    const { own, recoveryCodes, admins, canReset } = props;
    const [error, setError] = useState<string | undefined>(undefined);
    const [resetting, setResetting] = useState<Props['admins'][number] | null>(null);
    const date = (iso: string | null) => (iso ? shortDate(iso, intl) : '');

    const start = () => {
        setError(undefined);
        router.post(route('admin.two_factor.start'), {}, { preserveScroll: true, onError: (errors) => setError(Object.values(errors)[0]) });
    };

    return (
        <AdminShell tab="two_factor" frame={props}>
            <section className={panel} aria-labelledby="admin-two-factor-title">
                <h2 id="admin-two-factor-title" className={sub}>
                    {t('admin.two_factor.title')}
                </h2>
                <p className="text-mute mt-1 max-w-[80ch] text-sm">{t('admin.two_factor.intro')}</p>

                {own.state === 'off' && (
                    <div className="mt-3">
                        <p className="text-[15px]">{t('admin.two_factor.state_off')}</p>
                        <button type="button" className={cn(btnPitch, 'mt-2')} onClick={start}>
                            {t('admin.two_factor.start')}
                        </button>
                    </div>
                )}

                {own.state === 'setup' && own.key && (
                    <div className="mt-3 flex flex-col gap-2">
                        <p className="text-[15px]">{t('admin.two_factor.step1')}</p>
                        <div className="flex flex-wrap items-center gap-2.5">
                            <span className="text-mute text-sm">{t('admin.two_factor.key_label')}</span>
                            <code
                                dir="ltr"
                                className="bg-soft rounded-[10px] px-3 py-2 font-mono text-[17px] font-semibold tracking-wider [overflow-wrap:anywhere]"
                            >
                                {own.key}
                            </code>
                            <CopyButton text={own.key.replace(/\s/g, '')} label={t('admin.two_factor.copy_key')} />
                        </div>
                        {own.uri && (
                            <p>
                                <a href={own.uri} className="text-pitch-2 dark:text-sun font-semibold underline">
                                    {t('admin.two_factor.link')}
                                </a>
                            </p>
                        )}
                        <p className="text-mute max-w-[80ch] text-sm">{t('admin.two_factor.link_hint')}</p>
                        <p className="mt-2 text-[15px]">{t('admin.two_factor.step2')}</p>
                        <CodeForm
                            routeName="admin.two_factor.confirm"
                            label={t('admin.two_factor.code_label')}
                            submit={t('admin.two_factor.confirm')}
                        />
                        <div>
                            <button type="button" className={btnGhost} onClick={start}>
                                {t('admin.two_factor.restart')}
                            </button>
                        </div>
                    </div>
                )}

                {own.state === 'on' && (
                    <div className="mt-3">
                        <p className="text-[15px] font-semibold">{t('admin.two_factor.state_on', { date: date(own.since) })}</p>
                        <p className="text-mute mt-1 text-sm">{t('admin.two_factor.recovery_left', { count: own.recoveryLeft ?? 0 })}</p>
                    </div>
                )}

                {recoveryCodes && recoveryCodes.length > 0 && (
                    <div className="bg-sun/40 mt-4 rounded-[10px] p-3" role="status">
                        <h3 className="font-display text-lg">{t('admin.two_factor.codes_title')}</h3>
                        <p className="mt-1 text-sm">{t('admin.two_factor.codes_text')}</p>
                        <ul dir="ltr" className="mt-2 grid grid-cols-2 gap-x-6 gap-y-1 font-mono text-[16px] font-semibold sm:inline-grid">
                            {recoveryCodes.map((code) => (
                                <li key={code}>{code}</li>
                            ))}
                        </ul>
                        <div className="mt-2">
                            <CopyButton text={recoveryCodes.join('\n')} label={t('admin.two_factor.copy_codes')} />
                        </div>
                    </div>
                )}

                {own.state === 'on' && (
                    <div className="mt-4">
                        <h3 className="font-display text-lg">{t('admin.two_factor.renew_title')}</h3>
                        <p className="text-mute mt-1 text-sm">{t('admin.two_factor.renew_text')}</p>
                        <CodeForm
                            routeName="admin.two_factor.recovery_codes"
                            label={t('admin.two_factor.code_label')}
                            submit={t('admin.two_factor.renew')}
                        />
                        <p className="text-mute mt-2 text-sm">{t('admin.two_factor.lost')}</p>
                    </div>
                )}
                <FieldError message={error} />
            </section>

            <section className={cn(panel, 'mt-4')} aria-labelledby="admin-two-factor-team">
                <h2 id="admin-two-factor-team" className={sub}>
                    {t('admin.two_factor.team_title')}
                </h2>
                <p className="text-mute mt-1 max-w-[80ch] text-sm">{t('admin.two_factor.team_text')}</p>
                <ul className="divide-line mt-3 divide-y">
                    {admins.map((a) => (
                        <li key={a.id} className="flex flex-wrap items-center justify-between gap-2 py-2.5">
                            <div className="min-w-0 [overflow-wrap:anywhere]">
                                <p className="font-semibold">
                                    <bdi>{a.name}</bdi> {a.me && <span className="text-mute font-normal">{t('admin.two_factor.you')}</span>}
                                </p>
                                <p className="text-mute text-sm" dir="ltr">
                                    {a.email}
                                </p>
                            </div>
                            <div className="flex flex-wrap items-center gap-2">
                                {a.suspended && <span className={tag}>{t('admin.two_factor.suspended')}</span>}
                                <span className={cn(tag, a.state === 'on' ? 'bg-mint' : a.state === 'off' ? 'bg-sun/50' : '')}>
                                    {t(`admin.two_factor.team_state.${a.state}`, { date: date(a.since) })}
                                </span>
                                {canReset && !a.me && a.state !== 'off' && (
                                    <button type="button" className={btnGhost} onClick={() => setResetting(a)}>
                                        {t('admin.two_factor.reset')}
                                    </button>
                                )}
                            </div>
                        </li>
                    ))}
                </ul>
            </section>

            <DecisionDialog
                open={resetting !== null}
                title={resetting ? t('admin.two_factor.reset_title', { name: isolate(resetting.name) }) : ''}
                text={t('admin.two_factor.reset_text')}
                confirmLabel={t('admin.two_factor.reset')}
                danger
                limits={{ minReason: 0, maxReason: 0 }}
                onClose={() => setResetting(null)}
                onSubmit={(_reason, done) => {
                    if (!resetting) return;
                    router.post(
                        route('admin.two_factor.reset', { user: resetting.id }),
                        {},
                        {
                            preserveScroll: true,
                            onError: (errors) => done.onError(Object.values(errors)[0]),
                            onSuccess: () => done.onSuccess(),
                            onFinish: () => done.onFinish(),
                        },
                    );
                }}
            />
        </AdminShell>
    );
}
