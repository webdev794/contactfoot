import { AdminShell, isolate, sub, tag, type AdminFrame } from '@/components/admin/admin-shell';
import { fieldLabel, panel } from '@/components/network/directory';
import { btnGhost, btnPitch, btnSun } from '@/components/opportunities/offer-card';
import { FieldError, inputClass } from '@/components/passport/fields';
import { useLocale, useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { Link, router } from '@inertiajs/react';
import { shortDate } from '@shared/i18n';
import { FormEvent, useState } from 'react';

/**
 * Administration › Settings (part 3a, Q21, decisions.md 2026-12-24): the outgoing email settings (Admin\SettingsController,
 * App\Services\MailSettings). The page never receives the saved password, only whether one is saved; leaving the field
 * empty keeps it. Without saved settings the site works as before and guardian requests are not emailed (B99).
 */
type Encryption = 'tls' | 'ssl' | 'none';

interface MailInfo {
    host: string;
    port: number;
    encryption: Encryption;
    username: string | null;
    has_password: boolean;
    password_unreadable: boolean;
    from_address: string;
    from_name: string;
    updated_at: string | null;
    updated_by: string | null;
    tested_at: string | null;
    test_ok: boolean | null;
}

interface Props extends AdminFrame {
    mail: MailInfo | null;
    ownEmail: string;
    options: { encryptions: Encryption[]; maxText: number; maxFromName: number };
    /** Admin two-factor sign-in (decisions.md 2026-12-30): the site switch, and whether this admin uses it (needed to turn it on). */
    twoFactorSwitch: { required: boolean; own: boolean };
}

const defaultPort: Record<Encryption, string> = { tls: '587', ssl: '465', none: '25' };

export default function AdminSettings(props: Props) {
    const t = useT();
    const { intl } = useLocale();
    const { mail, options } = props;
    const [form, setForm] = useState({
        host: mail?.host ?? '',
        port: mail ? String(mail.port) : '587',
        encryption: (mail?.encryption ?? 'tls') as Encryption,
        username: mail?.username ?? '',
        password: '',
        forget_password: false,
        from_address: mail?.from_address ?? '',
        from_name: mail?.from_name ?? '',
    });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState<'save' | 'test' | 'remove' | null>(null);
    const [saved, setSaved] = useState(false);
    const [confirmRemove, setConfirmRemove] = useState(false);
    const set = (k: keyof typeof form, v: string | boolean) => {
        setSaved(false);
        setForm((f) => ({ ...f, [k]: v }));
    };
    const date = (iso: string | null) => (iso ? shortDate(iso, intl) : '');

    const post = (name: string, data: Record<string, unknown>, kind: 'save' | 'test' | 'remove', after?: () => void) => {
        setBusy(kind);
        setErrors({});
        router.post(route(name), data as never, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => after?.(),
            onError: (e) => setErrors(e),
            onFinish: () => setBusy(null),
        });
    };

    const save = (e: FormEvent) => {
        e.preventDefault();
        post('admin.settings.save', { ...form, port: form.port.trim() }, 'save', () => {
            setSaved(true);
            setForm((f) => ({ ...f, password: '', forget_password: false }));
        });
    };

    const field = (k: 'host' | 'username' | 'from_address' | 'from_name', label: string, extra: Record<string, unknown> = {}) => (
        <label className={fieldLabel}>
            {label}
            <input
                className={inputClass}
                value={form[k]}
                onChange={(e) => set(k, e.target.value)}
                maxLength={k === 'from_name' ? options.maxFromName : options.maxText}
                dir="ltr"
                aria-invalid={!!errors[k]}
                {...extra}
            />
            <FieldError message={errors[k]} />
        </label>
    );

    return (
        <AdminShell tab="settings" frame={props}>
            <TwoFactorSwitch state={props.twoFactorSwitch} />
            <section className={panel} aria-labelledby="admin-settings-title">
                <h2 id="admin-settings-title" className={sub}>
                    {t('admin.settings.mail.title')}
                </h2>
                <p className="text-mute mt-1 max-w-[80ch] text-sm">{t('admin.settings.mail.intro')}</p>

                {mail === null ? (
                    <div className="bg-sun/40 mt-3 rounded-[10px] p-3 text-sm" role="status">
                        <p className="font-semibold">{t('admin.settings.mail.off_title')}</p>
                        <p className="mt-1">{t('admin.settings.mail.off_text')}</p>
                    </div>
                ) : (
                    <div className="bg-mint/60 mt-3 rounded-[10px] p-3 text-sm [overflow-wrap:anywhere]" role="status">
                        <p className="font-semibold">{t('admin.settings.mail.on_title', { host: isolate(mail.host) })}</p>
                        <p className="mt-1">{t('admin.settings.mail.on_text')}</p>
                        {mail.updated_at && (
                            <p className="text-mute mt-1">
                                {mail.updated_by
                                    ? t('admin.settings.mail.updated_by', { date: date(mail.updated_at), name: isolate(mail.updated_by) })
                                    : t('admin.settings.mail.updated', { date: date(mail.updated_at) })}
                            </p>
                        )}
                        <p className="mt-1">
                            {mail.tested_at === null ? (
                                <span className={tag}>{t('admin.settings.mail.not_tested')}</span>
                            ) : mail.test_ok ? (
                                <span className={cn(tag, 'bg-mint text-[#0b5d3b]')}>
                                    {t('admin.settings.mail.test_ok', { date: date(mail.tested_at) })}
                                </span>
                            ) : (
                                <span className={cn(tag, 'bg-alert/15 text-alert')}>
                                    {t('admin.settings.mail.test_failed', { date: date(mail.tested_at) })}
                                </span>
                            )}
                        </p>
                    </div>
                )}

                <form onSubmit={save} className="mt-4 grid gap-3 sm:grid-cols-2" noValidate>
                    {field('host', t('admin.settings.mail.host'), { placeholder: 'mail.example.com', autoComplete: 'off' })}
                    <div className="grid grid-cols-2 gap-3">
                        <label className={fieldLabel}>
                            {t('admin.settings.mail.encryption')}
                            <select
                                className={inputClass}
                                value={form.encryption}
                                onChange={(e) => {
                                    const enc = e.target.value as Encryption;
                                    // The usual port follows the encryption while the port is still a usual one.
                                    setForm((f) => ({
                                        ...f,
                                        encryption: enc,
                                        port: Object.values(defaultPort).includes(f.port) ? defaultPort[enc] : f.port,
                                    }));
                                    setSaved(false);
                                }}
                            >
                                {options.encryptions.map((x) => (
                                    <option key={x} value={x}>
                                        {t(`admin.settings.mail.encryptions.${x}`)}
                                    </option>
                                ))}
                            </select>
                            <FieldError message={errors.encryption} />
                        </label>
                        <label className={fieldLabel}>
                            {t('admin.settings.mail.port')}
                            <input
                                className={inputClass}
                                value={form.port}
                                onChange={(e) => set('port', e.target.value)}
                                inputMode="numeric"
                                maxLength={5}
                                dir="ltr"
                                aria-invalid={!!errors.port}
                            />
                            <FieldError message={errors.port} />
                        </label>
                    </div>
                    {field('username', t('admin.settings.mail.username'), { autoComplete: 'off' })}
                    <div className={fieldLabel}>
                        <label htmlFor="mail-password">{t('admin.settings.mail.password')}</label>
                        <input
                            id="mail-password"
                            type="password"
                            className={inputClass}
                            value={form.password}
                            onChange={(e) => set('password', e.target.value)}
                            maxLength={options.maxText}
                            autoComplete="new-password"
                            dir="ltr"
                            disabled={form.forget_password}
                            aria-invalid={!!errors.password}
                            aria-describedby="mail-password-note"
                        />
                        <p id="mail-password-note" className="text-mute text-[13px] font-normal">
                            {mail?.password_unreadable
                                ? t('admin.settings.mail.password_unreadable')
                                : mail?.has_password
                                  ? t('admin.settings.mail.password_saved')
                                  : t('admin.settings.mail.password_none')}
                        </p>
                        {mail?.has_password && (
                            <label className="flex items-center gap-2 text-sm font-normal">
                                <input
                                    type="checkbox"
                                    className="size-4"
                                    checked={form.forget_password}
                                    onChange={(e) => {
                                        set('forget_password', e.target.checked);
                                        if (e.target.checked) set('password', '');
                                    }}
                                />
                                {t('admin.settings.mail.forget_password')}
                            </label>
                        )}
                        <FieldError message={errors.password} />
                    </div>
                    {field('from_address', t('admin.settings.mail.from_address'), { type: 'email', placeholder: 'no-reply@example.com' })}
                    {field('from_name', t('admin.settings.mail.from_name'), { placeholder: 'Contactfoot' })}
                    <div className="flex flex-wrap items-center gap-3 sm:col-span-2">
                        <button type="submit" className={btnPitch} disabled={busy !== null}>
                            {t('admin.settings.mail.save')}
                        </button>
                        {saved && (
                            <span role="status" className="text-sm font-semibold">
                                {t('admin.settings.mail.saved')}
                            </span>
                        )}
                    </div>
                </form>
            </section>

            {mail !== null && (
                <section className={cn(panel, 'mt-4')} aria-labelledby="admin-settings-test">
                    <h2 id="admin-settings-test" className={sub}>
                        {t('admin.settings.test.title')}
                    </h2>
                    <p className="text-mute mt-1 text-sm [overflow-wrap:anywhere]">
                        {t('admin.settings.test.intro', { email: isolate(props.ownEmail) })}
                    </p>
                    <div className="mt-3 flex flex-wrap items-center gap-3">
                        <button type="button" className={btnSun} disabled={busy !== null} onClick={() => post('admin.settings.test', {}, 'test')}>
                            {busy === 'test' ? t('admin.settings.test.sending') : t('admin.settings.test.send')}
                        </button>
                    </div>
                    <FieldError message={errors.test} />

                    <h3 className="font-display mt-5 text-lg">{t('admin.settings.remove.title')}</h3>
                    <p className="text-mute mt-1 text-sm">{t('admin.settings.remove.intro')}</p>
                    <div className="mt-2 flex flex-wrap gap-2">
                        {confirmRemove ? (
                            <>
                                <button
                                    type="button"
                                    className={cn(btnPitch, 'bg-alert hover:bg-alert')}
                                    disabled={busy !== null}
                                    onClick={() =>
                                        post('admin.settings.remove', {}, 'remove', () => {
                                            setConfirmRemove(false);
                                            setForm((f) => ({ ...f, password: '', forget_password: false }));
                                        })
                                    }
                                >
                                    {t('admin.settings.remove.confirm')}
                                </button>
                                <button type="button" className={btnGhost} onClick={() => setConfirmRemove(false)}>
                                    {t('admin.settings.remove.cancel')}
                                </button>
                            </>
                        ) : (
                            <button type="button" className={btnGhost} onClick={() => setConfirmRemove(true)}>
                                {t('admin.settings.remove.button')}
                            </button>
                        )}
                    </div>
                </section>
            )}
        </AdminShell>
    );
}

/**
 * "Require two-factor sign-in for admin accounts" (decisions.md 2026-12-30): off by default (admins without it see a
 * notice), on at launch (an admin without it reaches only its set-up page). Only an admin who uses it can turn it on.
 */
function TwoFactorSwitch({ state }: { state: { required: boolean; own: boolean } }) {
    const t = useT();
    const [on, setOn] = useState(state.required);
    const [error, setError] = useState<string | undefined>(undefined);
    const [busy, setBusy] = useState(false);
    const [shown, setShown] = useState(state.required);
    if (shown !== state.required) {
        // Saved (or changed by another admin): follow the server.
        setShown(state.required);
        setOn(state.required);
    }
    const canTurnOn = state.own || state.required;
    const save = (e: FormEvent) => {
        e.preventDefault();
        setBusy(true);
        setError(undefined);
        router.post(route('admin.settings.two_factor'), { required: on } as never, {
            preserveScroll: true,
            preserveState: true,
            onError: (errors) => setError(Object.values(errors)[0]),
            onFinish: () => setBusy(false),
        });
    };

    return (
        <section className={cn(panel, 'mb-4')} aria-labelledby="admin-settings-two-factor">
            <h2 id="admin-settings-two-factor" className={sub}>
                {t('admin.two_factor.switch_title')}
            </h2>
            <form onSubmit={save} className="mt-2 flex flex-col gap-2">
                <label className="flex items-start gap-2.5 text-[15px] font-semibold">
                    <input
                        type="checkbox"
                        className="mt-0.5 size-5 shrink-0"
                        checked={on}
                        disabled={!canTurnOn}
                        onChange={(e) => setOn(e.target.checked)}
                        aria-describedby="admin-two-factor-hint"
                    />
                    {t('admin.two_factor.switch_label')}
                </label>
                <p id="admin-two-factor-hint" className="text-mute max-w-[80ch] text-sm">
                    {t('admin.two_factor.switch_hint')}
                </p>
                {!canTurnOn && (
                    <p className="text-sm">
                        {t('admin.two_factor.switch_needs_own')}{' '}
                        <Link href={route('admin.two_factor')} className="text-pitch-2 dark:text-sun font-semibold underline">
                            {t('admin.two_factor.notice_link')}
                        </Link>
                    </p>
                )}
                <FieldError message={error} />
                <div>
                    <button type="submit" className={btnPitch} disabled={busy || on === state.required}>
                        {t('admin.two_factor.switch_save')}
                    </button>
                </div>
            </form>
        </section>
    );
}
