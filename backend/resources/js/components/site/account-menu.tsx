import InputError from '@/components/input-error';
import { NewTabLink } from '@/components/site/new-tab-link';
import { useAppMode } from '@/lib/app-mode';
import { getJson } from '@/lib/http';
import { useT } from '@/lib/i18n';
import { appUrl, firstName, initials } from '@/lib/site';
import { cn } from '@/lib/utils';
import type { SharedData, User } from '@/types';
import { Link, router, useForm, usePage } from '@inertiajs/react';
import * as Dialog from '@radix-ui/react-dialog';
import type { Role } from '@shared';
import roles from '@shared/codes/roles.json';
import { UserRound } from 'lucide-react';
import { FormEvent, ReactNode, useEffect, useState } from 'react';

type AuthMode = 'signin' | 'create';

// Account types offered at sign-up, in the demo's order (codes/roles.json). Never admin: staff accounts are made by hand.
// The JSON is imported directly (not the @shared index) so the header doesn't pull in every code list.
const SELF_SERVICE_ROLES = (roles as Role[]).filter((r) => r !== 'admin');

// Lets other parts of the page (e.g. Home's "Create my account") open the sign-in dialog; `role` preselects the
// account type of "Create my account" (e.g. Network › Photographers "Sign up as a photographer").
const openListeners = new Set<(mode: AuthMode, role?: Role) => void>();
export function openAuthDialog(mode: AuthMode, role?: Role) {
    openListeners.forEach((l) => l(mode, role));
}

const headerButton =
    'flex min-h-11 items-center gap-2 rounded-lg border border-white/50 px-3 py-2 font-semibold text-white hover:bg-pitch-2 xl:whitespace-nowrap';
export const btn = 'inline-flex min-h-11 items-center justify-center rounded-[10px] px-4 py-2.5 font-semibold disabled:opacity-60';
export const btnGhost = cn(btn, 'border-line text-ink hover:border-pitch-2 border bg-transparent');
const btnSun = cn(btn, 'bg-sun text-[#2b2000] hover:brightness-95');
const btnPitch = cn(btn, 'bg-pitch hover:bg-pitch-2 text-white');
const inputClass = 'min-h-11 rounded-[10px] border border-line bg-surface px-3 py-2.5 text-base font-normal text-ink';

/**
 * Header account button: "Sign in" dialog for guests, account dialog (My data, sign out) when signed in. In app mode the
 * header is hidden: the dialog stays (without its button) so that the pages' "Sign in" / "Create my account" buttons
 * (openAuthDialog) still open it.
 */
export function AccountMenu({ trigger = true }: { trigger?: boolean }) {
    const t = useT();
    const { auth } = usePage<SharedData>().props;
    const [open, setOpen] = useState(false);
    const [mode, setMode] = useState<AuthMode>('signin');
    const [presetRole, setPresetRole] = useState<Role | undefined>(undefined);

    useEffect(() => {
        const listener = (m: AuthMode, role?: Role) => {
            setMode(m);
            setPresetRole(role && role !== 'admin' ? role : undefined);
            setOpen(true);
        };
        openListeners.add(listener);
        return () => {
            openListeners.delete(listener);
        };
    }, []);

    const user = auth.user;

    return (
        <Dialog.Root open={open} onOpenChange={setOpen}>
            {trigger && (
                <Dialog.Trigger asChild>
                    {user ? (
                        // The name read out is in the sr-only text (no aria-label that differs from the visible first name, WCAG 2.5.3).
                        <button type="button" className={cn(headerButton, 'text-chalk')}>
                            <span className="sr-only">{`${t('header.account')}: ${user.name}`}</span>
                            <span
                                aria-hidden
                                className="bg-sun grid size-7 place-items-center rounded-full text-[13px] font-extrabold text-[#2b2000]"
                            >
                                {initials(user.name)}
                            </span>
                            <span aria-hidden className="hidden max-w-32 truncate text-white sm:inline xl:hidden 2xl:inline">
                                {firstName(user.name)}
                            </span>
                        </button>
                    ) : (
                        // Phones (below 640 px): person icon only, so the header stays on one line (B15).
                        <button
                            type="button"
                            className={cn(headerButton, 'max-sm:min-w-11 max-sm:justify-center max-sm:px-0 sm:whitespace-nowrap')}
                            onClick={() => {
                                setMode('signin');
                                setPresetRole(undefined);
                            }}
                            aria-label={t('header.sign_in')}
                            title={t('header.sign_in')}
                        >
                            <UserRound aria-hidden className="size-5 sm:hidden" />
                            <span className="max-sm:sr-only">{t('header.sign_in')}</span>
                        </button>
                    )}
                </Dialog.Trigger>
            )}
            <Dialog.Portal>
                <Dialog.Overlay className="fixed inset-0 z-50 bg-[rgba(5,20,12,.6)]" />
                <Dialog.Content
                    aria-describedby={undefined}
                    className="bg-surface text-ink fixed top-1/2 left-1/2 z-50 max-h-[92vh] w-[min(520px,92vw)] -translate-x-1/2 -translate-y-1/2 overflow-y-auto rounded-2xl p-[22px] shadow-xl"
                >
                    {user ? (
                        <AccountPanel user={user} onClose={() => setOpen(false)} />
                    ) : (
                        <AuthForms mode={mode} setMode={setMode} role={presetRole} onDone={() => setOpen(false)} />
                    )}
                </Dialog.Content>
            </Dialog.Portal>
        </Dialog.Root>
    );
}

function Field({ label, error, children }: { label: ReactNode; error?: string; children: ReactNode }) {
    return (
        <label className="mt-3 flex flex-col gap-1 text-sm font-semibold">
            {label}
            {children}
            <InputError message={error} />
        </label>
    );
}

/* ---------- guest: sign in / create my account ---------- */

function AuthForms({ mode, setMode, role, onDone }: { mode: AuthMode; setMode: (m: AuthMode) => void; role?: Role; onDone: () => void }) {
    const t = useT();
    // In the phone app (app mode) "Remember me" starts ticked: members stay signed in on the phone.
    const appMode = useAppMode();
    const signin = useForm({ email: '', password: '', remember: appMode as boolean, stay: true });
    const create = useForm({
        name: '',
        email: '',
        phone: '',
        role: (role ?? 'player') as string,
        password: '',
        password_confirmation: '',
        stay: true,
    });

    const submitSignin = (e: FormEvent) => {
        e.preventDefault();
        signin.post(appUrl('/login'), { preserveScroll: true, onSuccess: onDone, onFinish: () => signin.reset('password') });
    };
    const submitCreate = (e: FormEvent) => {
        e.preventDefault();
        create.post(appUrl('/register'), {
            preserveScroll: true,
            onSuccess: onDone,
            onFinish: () => create.reset('password', 'password_confirmation'),
        });
    };

    const switchLink = (to: AuthMode, label: string) => (
        <button type="button" onClick={() => setMode(to)} className="text-pitch-2 mt-4 min-h-11 font-semibold underline">
            {label}
        </button>
    );

    if (mode === 'signin') {
        return (
            <form onSubmit={submitSignin} noValidate>
                <Dialog.Title className="font-display text-[28px] leading-tight font-extrabold">{t('account.sign_in_title')}</Dialog.Title>
                <Field label={t('account.email')} error={signin.errors.email}>
                    <input
                        type="email"
                        required
                        autoFocus
                        autoComplete="email"
                        value={signin.data.email}
                        onChange={(e) => signin.setData('email', e.target.value)}
                        className={inputClass}
                    />
                </Field>
                <Field label={t('account.password')} error={signin.errors.password}>
                    <input
                        type="password"
                        required
                        autoComplete="current-password"
                        value={signin.data.password}
                        onChange={(e) => signin.setData('password', e.target.value)}
                        className={inputClass}
                    />
                </Field>
                <div className="mt-3 flex flex-wrap items-center justify-between gap-2">
                    <label className="flex min-h-11 items-center gap-2.5 font-medium">
                        <input
                            type="checkbox"
                            checked={signin.data.remember}
                            onChange={(e) => signin.setData('remember', e.target.checked)}
                            className="size-5 accent-[#0f7349]"
                        />
                        {t('account.remember')}
                    </label>
                    <Link href={appUrl('/forgot-password')} onClick={onDone} className="text-pitch-2 font-semibold underline">
                        {t('account.forgot_password')}
                    </Link>
                </div>
                <div className="mt-4 flex flex-wrap justify-end gap-2.5">
                    <Dialog.Close className={btnGhost}>{t('account.cancel')}</Dialog.Close>
                    <button type="submit" disabled={signin.processing} className={btnSun}>
                        {t('account.sign_in_submit')}
                    </button>
                </div>
                {switchLink('create', t('account.no_account'))}
            </form>
        );
    }

    return (
        <form onSubmit={submitCreate} noValidate>
            <Dialog.Title className="font-display text-[28px] leading-tight font-extrabold">{t('account.create_title')}</Dialog.Title>
            <Field label={t('account.full_name')} error={create.errors.name}>
                <input
                    required
                    autoFocus
                    autoComplete="name"
                    value={create.data.name}
                    onChange={(e) => create.setData('name', e.target.value)}
                    className={inputClass}
                />
            </Field>
            <Field label={t('account.email')} error={create.errors.email}>
                <input
                    type="email"
                    required
                    autoComplete="email"
                    value={create.data.email}
                    onChange={(e) => create.setData('email', e.target.value)}
                    className={inputClass}
                />
            </Field>
            <Field
                label={
                    <span>
                        {t('account.phone')} <span className="text-mute font-normal">({t('account.optional')})</span>
                    </span>
                }
                error={create.errors.phone}
            >
                <input
                    type="tel"
                    inputMode="tel"
                    dir="ltr"
                    autoComplete="tel"
                    placeholder="+225 …"
                    value={create.data.phone}
                    onChange={(e) => create.setData('phone', e.target.value)}
                    className={cn(inputClass, 'text-start')}
                />
            </Field>
            <Field label={t('account.i_am')} error={create.errors.role}>
                <select value={create.data.role} onChange={(e) => create.setData('role', e.target.value)} className={inputClass}>
                    {SELF_SERVICE_ROLES.map((r) => (
                        <option key={r} value={r}>
                            {t(`roles.${r}`)}
                        </option>
                    ))}
                </select>
            </Field>
            <div className="grid gap-x-3 sm:grid-cols-2">
                <Field label={t('account.password')} error={create.errors.password}>
                    <input
                        type="password"
                        required
                        autoComplete="new-password"
                        value={create.data.password}
                        onChange={(e) => create.setData('password', e.target.value)}
                        className={inputClass}
                    />
                </Field>
                <Field label={t('account.password_confirm')} error={create.errors.password_confirmation}>
                    <input
                        type="password"
                        required
                        autoComplete="new-password"
                        value={create.data.password_confirmation}
                        onChange={(e) => create.setData('password_confirmation', e.target.value)}
                        className={inputClass}
                    />
                </Field>
            </div>
            {/* The privacy policy, in a new tab so what was typed here stays (in the phone app, in the same view). */}
            <p className="text-mute mt-3 text-[13px]">
                {t('legal.signup_note')}{' '}
                <NewTabLink
                    href={route('privacy')}
                    newTabLabel={t('compare_offers.new_tab')}
                    className="text-pitch-2 dark:text-sun font-semibold underline"
                >
                    {t('privacy.title')}
                </NewTabLink>
            </p>
            <div className="mt-4 flex flex-wrap justify-end gap-2.5">
                <Dialog.Close className={btnGhost}>{t('account.cancel')}</Dialog.Close>
                <button type="submit" disabled={create.processing} className={btnSun}>
                    {t('account.create_submit')}
                </button>
            </div>
            {switchLink('signin', t('account.have_account'))}
        </form>
    );
}

/* ---------- signed in: name, role, my data, sign out ---------- */

function AccountPanel({ user, onClose }: { user: User; onClose: () => void }) {
    const t = useT();
    const appMode = useAppMode();
    const [message, setMessage] = useState<{ text: string; error?: boolean } | null>(null);
    const [copying, setCopying] = useState(false);
    const [erasing, setErasing] = useState(false);
    const erase = useForm({ password: '' });

    const copyData = async () => {
        setCopying(true);
        setMessage(null);
        try {
            const data = await getJson<unknown>(appUrl('/account/export'));
            const text = JSON.stringify(data, null, 2);
            try {
                if (!navigator.clipboard) throw new Error('no clipboard');
                await navigator.clipboard.writeText(text);
                setMessage({ text: t('account.copied') });
            } catch {
                const url = URL.createObjectURL(new Blob([text], { type: 'application/json' }));
                const a = document.createElement('a');
                a.href = url;
                a.download = 'contactfoot-my-data.json';
                a.click();
                URL.revokeObjectURL(url);
                setMessage({ text: t('account.downloaded') });
            }
        } catch {
            setMessage({ text: t('account.export_failed'), error: true });
        } finally {
            setCopying(false);
        }
    };

    const confirmErase = (e: FormEvent) => {
        e.preventDefault();
        erase.delete(appUrl('/settings/profile'), {
            preserveScroll: true,
            onSuccess: () => {
                onClose();
                router.flushAll();
            },
            onFinish: () => erase.reset('password'),
        });
    };

    const signOut = () => {
        onClose();
        router.flushAll();
        router.post(appUrl('/logout'));
    };

    return (
        <div>
            <Dialog.Title className="font-display text-[28px] leading-tight font-extrabold">{user.name}</Dialog.Title>
            <p className="text-mute mt-2 text-sm">{t(`roles.${user.role ?? 'player'}`)}</p>

            <h3 className="mt-4 text-xl">{t('account.my_data')}</h3>
            <p className="text-mute mt-1 text-sm">{t('account.my_data_text')}</p>
            <div className="mt-3 flex flex-wrap gap-2.5">
                {appMode ? (
                    // In the phone app: a plain file download (contactfoot-my-data.json, Content-Disposition from the server),
                    // which the app hands to the phone; a script-made file or the clipboard may not work in a WebView.
                    <a href={appUrl('/account/export')} download="contactfoot-my-data.json" className={btnGhost}>
                        {t('account.copy_data')}
                    </a>
                ) : (
                    <button type="button" onClick={copyData} disabled={copying} className={btnGhost}>
                        {t('account.copy_data')}
                    </button>
                )}
                <button type="button" onClick={() => setErasing(true)} aria-expanded={erasing} className={btnGhost}>
                    {t('account.erase_data')}
                </button>
            </div>

            {erasing && (
                <form onSubmit={confirmErase} className="mt-3 rounded-[10px] bg-[color-mix(in_srgb,var(--color-alert)_12%,var(--color-surface))] p-3">
                    <Field label={t('account.erase_password')} error={erase.errors.password}>
                        <input
                            type="password"
                            required
                            autoFocus
                            autoComplete="current-password"
                            value={erase.data.password}
                            onChange={(e) => erase.setData('password', e.target.value)}
                            className={inputClass}
                        />
                    </Field>
                    <div className="mt-3 flex flex-wrap justify-end gap-2.5">
                        <button type="button" onClick={() => setErasing(false)} className={btnGhost}>
                            {t('account.cancel')}
                        </button>
                        <button type="submit" disabled={erase.processing} className={cn(btn, 'bg-alert text-white hover:brightness-95')}>
                            {t('account.confirm_erase')}
                        </button>
                    </div>
                </form>
            )}

            <div className="mt-4 flex flex-wrap justify-end gap-2.5">
                <Link href={appUrl('/settings/profile')} onClick={onClose} className={cn(btnGhost, 'me-auto')}>
                    {t('header.settings')}
                </Link>
                <button type="button" onClick={signOut} className={btnGhost}>
                    {t('account.sign_out')}
                </button>
                <Dialog.Close className={btnPitch}>{t('account.close')}</Dialog.Close>
            </div>

            {message && (
                <div role="status" className={cn('mt-3 rounded-[10px] p-3 font-semibold', message.error ? 'text-alert' : 'bg-soft')}>
                    {message.text}
                </div>
            )}
        </div>
    );
}
