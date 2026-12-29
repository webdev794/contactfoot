import { AdminShell, DecisionDialog, DecisionLine, isolate, sub, tag, type AdminFrame, type DecisionDone } from '@/components/admin/admin-shell';
import { panel } from '@/components/network/directory';
import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { ageFrom, FieldError, inputClass, yearsAgo } from '@/components/passport/fields';
import { useLocale, useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { router } from '@inertiajs/react';
import { longDate, shortDate } from '@shared/i18n';
import { FormEvent, useId, useState } from 'react';

/**
 * A member account as the team sees it (AdminAccounts::card): the email is shown to find the right person (admin
 * only); never a password or phone number. `locked`: no button (own account, administrator accounts). `dob`: the date of
 * birth of a player's or coach's passport, which the team may correct (B33 follow-up), and `dob_last` its latest correction.
 */
interface Account {
    id: number;
    name: string;
    email: string;
    role: string;
    status: 'active' | 'suspended';
    joined_on: string | null;
    clubs: string[];
    locked: 'own_account' | 'admin_account' | null;
    last: { decision: 'suspended' | 'reactivated'; on: string | null; by: string | null; reason: string | null } | null;
    dob: { date: string; age: number; minor: boolean } | null;
    dob_last: { on: string | null; by: string | null; reason: string | null; from: string | null; to: string | null } | null;
}

interface Props extends AdminFrame {
    query: string;
    suspendedOnly: boolean;
    queryTooShort: boolean;
    results: { accounts: Account[]; more: boolean } | null;
    suspendedCount: number;
    options: { minQuery: number; maxQuery: number; maxResults: number; maxReason: number; minReason: number; minAge: number; maxAge: number };
}

type Action = 'suspend' | 'reactivate';

export default function AdminAccounts(props: Props) {
    const t = useT();
    const { number } = useLocale();
    const { options, results } = props;
    const [q, setQ] = useState(props.query);
    const [pending, setPending] = useState<{ account: Account; action: Action } | null>(null);
    const [errors, setErrors] = useState<Record<number, string>>({});
    const [dobFor, setDobFor] = useState<Account | null>(null);

    const search = (e: FormEvent) => {
        e.preventDefault();
        router.get(route('admin.accounts'), { q: q.trim() || undefined, suspended: props.suspendedOnly ? 1 : undefined }, { preserveState: true });
    };

    const toggleSuspended = (on: boolean) =>
        router.get(route('admin.accounts'), { q: props.query || undefined, suspended: on ? 1 : undefined }, { preserveState: true });

    const send = (account: Account, action: Action, reason: string | null, done: DecisionDone) => {
        setErrors((e) => ({ ...e, [account.id]: '' }));
        router.post(
            route(action === 'suspend' ? 'admin.accounts.suspend' : 'admin.accounts.reactivate', account.id),
            { status: account.status, reason },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => done.onSuccess(),
                onError: (e) => {
                    // A reason the server refused stays in the popup; anything else (changed meanwhile, own account…) on the row.
                    if (e.reason === 'admin.errors.reason') {
                        done.onError(e.reason);
                        return;
                    }
                    done.onSuccess();
                    setErrors((all) => ({ ...all, [account.id]: e.reason ?? e.status ?? Object.values(e)[0] ?? 'admin.errors.changed' }));
                },
                onFinish: () => done.onFinish(),
            },
        );
    };

    const name = pending ? isolate(pending.account.name) : '';

    return (
        <AdminShell tab="accounts" frame={props}>
            <section className={panel} aria-labelledby="admin-accounts-title">
                <h2 id="admin-accounts-title" className={sub}>
                    {t('admin.accounts.title')}
                </h2>
                <p className="text-mute mt-1 max-w-[80ch] text-sm">{t('admin.accounts.intro')}</p>

                <form onSubmit={search} className="mt-4 flex flex-wrap items-end gap-2.5" role="search">
                    <label className="flex min-w-0 flex-1 basis-64 flex-col gap-1 text-sm font-semibold">
                        {t('admin.accounts.search_label')}
                        <input
                            type="search"
                            className={inputClass}
                            value={q}
                            maxLength={options.maxQuery}
                            autoComplete="off"
                            dir="auto"
                            onChange={(e) => setQ(e.target.value)}
                        />
                    </label>
                    <button type="submit" className={btnPitch}>
                        {t('admin.accounts.search')}
                    </button>
                </form>
                <label className="mt-3 flex min-h-11 items-center gap-3 text-[15px]">
                    <input
                        type="checkbox"
                        className="accent-pitch size-5 shrink-0"
                        checked={props.suspendedOnly}
                        onChange={(e) => toggleSuspended(e.target.checked)}
                    />
                    {t('admin.accounts.suspended_only', { count: number(props.suspendedCount) })}
                </label>
            </section>

            <div className="mt-4" aria-live="polite">
                {props.queryTooShort ? (
                    <p className={cn(panel, 'text-mute')}>{t('admin.accounts.too_short', { min: number(options.minQuery) })}</p>
                ) : results === null ? (
                    <p className={cn(panel, 'text-mute')}>{t('admin.accounts.start')}</p>
                ) : results.accounts.length === 0 ? (
                    <p className={cn(panel, 'text-mute')}>{t('admin.accounts.none')}</p>
                ) : (
                    <>
                        <p className="text-mute text-sm">
                            {t('admin.accounts.found', { count: number(results.accounts.length) })}
                            {results.more && ` · ${t('admin.accounts.more', { shown: number(options.maxResults) })}`}
                        </p>
                        <ul className="mt-2 grid grid-cols-1 gap-3 lg:grid-cols-2">
                            {results.accounts.map((a) => (
                                <li key={a.id}>
                                    <AccountCard
                                        account={a}
                                        error={errors[a.id]}
                                        onAct={(action) => setPending({ account: a, action })}
                                        onCorrectDob={() => setDobFor(a)}
                                    />
                                </li>
                            ))}
                        </ul>
                    </>
                )}
            </div>

            <DecisionDialog
                open={pending !== null}
                title={pending ? t(`admin.accounts.${pending.action}_title`, { name }) : ''}
                text={pending ? t(`admin.accounts.${pending.action}_text`) : ''}
                reasonHint={t('admin.reason.hint_member')}
                confirmLabel={pending ? t(`admin.accounts.${pending.action}_send`) : ''}
                danger={pending?.action === 'suspend'}
                limits={options}
                onSubmit={(reason, done) => pending && send(pending.account, pending.action, reason, done)}
                onClose={() => setPending(null)}
            />

            <DobDialog
                account={dobFor}
                options={options}
                onClose={() => setDobFor(null)}
                onRowError={(id, key) => setErrors((all) => ({ ...all, [id]: key }))}
            />
        </AdminShell>
    );
}

function AccountCard({
    account: a,
    error,
    onAct,
    onCorrectDob,
}: {
    account: Account;
    error?: string;
    onAct: (action: Action) => void;
    onCorrectDob: () => void;
}) {
    const t = useT();
    const { intl, number } = useLocale();
    const suspended = a.status === 'suspended';
    const titleId = `admin-account-${a.id}`;

    return (
        <article className={cn(panel, 'flex h-full flex-col gap-2')} aria-labelledby={titleId}>
            <div className="flex flex-wrap items-center gap-2">
                <h3 id={titleId} className="min-w-0 text-[19px] leading-tight break-words" dir="auto">
                    {a.name}
                </h3>
                <span className={tag}>{t(`roles.${a.role}`)}</span>
                <span className={cn(tag, suspended ? 'bg-alert text-white' : 'bg-mint text-[#0b5d3b]')}>
                    {t(`admin.accounts.status.${a.status}`)}
                </span>
            </div>
            <p className="text-sm break-words">
                <span className="sr-only">{t('admin.accounts.email')} </span>
                {/* Left to right inside the line, aligned with the page (right in Arabic). */}
                <span dir="ltr">{a.email}</span>
            </p>
            <p className="text-mute text-sm">
                {[a.joined_on ? t('admin.accounts.joined', { date: shortDate(a.joined_on, intl) }) : '', ...a.clubs.map((c) => isolate(c))]
                    .filter(Boolean)
                    .join(' · ')}
            </p>
            {a.dob && (
                <p className="flex flex-wrap items-center gap-2 text-sm">
                    {t('admin.dob.label', { date: longDate(a.dob.date, intl), age: number(a.dob.age) })}
                    {a.dob.minor && <span className={cn(tag, 'bg-sun/30')}>{t('admin.dob.minor_tag')}</span>}
                </p>
            )}
            {a.dob_last && (
                <div>
                    <span className={cn(tag, 'bg-soft')}>
                        {t('admin.dob.last', {
                            from: a.dob_last.from ? longDate(a.dob_last.from, intl) : '',
                            to: a.dob_last.to ? longDate(a.dob_last.to, intl) : '',
                        })}
                    </span>
                    <DecisionLine on={a.dob_last.on} by={a.dob_last.by} reason={a.dob_last.reason} />
                </div>
            )}
            {a.last && (
                <div>
                    <span className={cn(tag, a.last.decision === 'suspended' ? 'bg-alert/15 text-alert' : 'bg-soft')}>
                        {t(`admin.accounts.last.${a.last.decision}`)}
                    </span>
                    <DecisionLine on={a.last.on} by={a.last.by} reason={a.last.reason} />
                </div>
            )}
            <FieldError message={error || undefined} />
            <div className="mt-auto flex flex-wrap items-center gap-2 pt-1">
                {a.locked ? (
                    <p className="text-mute text-sm">{t(`admin.accounts.locked.${a.locked}`)}</p>
                ) : suspended ? (
                    <button type="button" className={btnPitch} aria-describedby={titleId} onClick={() => onAct('reactivate')}>
                        {t('admin.accounts.reactivate')}
                    </button>
                ) : (
                    <button type="button" className={btnGhost} aria-describedby={titleId} onClick={() => onAct('suspend')}>
                        {t('admin.accounts.suspend')}
                    </button>
                )}
                {!a.locked && a.dob && (
                    <button type="button" className={btnGhost} aria-describedby={titleId} onClick={onCorrectDob}>
                        {t('admin.dob.correct')}
                    </button>
                )}
            </div>
        </article>
    );
}

const ADULT_AGE = 18;

/**
 * B33 follow-up (decisions.md 2026-12-29): correct the date of birth of a player's or coach's passport, with a reason shown
 * to the member. The popup shows the date now, the new age, and what changes when the new date crosses 18 (the server
 * applies the passport's under-18 rules). Errors about the date stay in the popup; "changed meanwhile" goes on the card.
 */
function DobDialog({
    account,
    options,
    onClose,
    onRowError,
}: {
    account: Account | null;
    options: Props['options'];
    onClose: () => void;
    onRowError: (id: number, key: string) => void;
}) {
    const t = useT();
    const { intl, number } = useLocale();
    const id = useId();
    const [date, setDate] = useState('');
    const [shownFor, setShownFor] = useState<number | null>(null);
    if ((account?.id ?? null) !== shownFor) {
        // A new popup starts empty.
        setShownFor(account?.id ?? null);
        setDate('');
    }
    const dob = account?.dob ?? null;
    const age = ageFrom(date);
    const crosses = dob && age !== null && date !== dob.date ? (age < ADULT_AGE ? !dob.minor && 'to_minor' : dob.minor && 'to_adult') : false;

    const send = (reason: string | null, done: DecisionDone) => {
        if (!account || !dob) return;
        router.post(
            route('admin.accounts.dob', account.id),
            { shown: dob.date, date_of_birth: date, reason },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => done.onSuccess(),
                onError: (e) => {
                    const key = e.reason ?? e.date_of_birth ?? e.shown ?? Object.values(e)[0] ?? 'admin.errors.changed';
                    // The date or the reason can be corrected in the popup; anything else (changed meanwhile…) on the card.
                    if (key === 'admin.errors.reason' || /^admin\.errors\.dob_/.test(key)) {
                        done.onError(key);
                        return;
                    }
                    done.onSuccess();
                    onRowError(account.id, key);
                },
                onFinish: () => done.onFinish(),
            },
        );
    };

    return (
        <DecisionDialog
            open={account !== null}
            title={account ? t('admin.dob.title', { name: isolate(account.name) }) : ''}
            text={t('admin.dob.text')}
            reasonHint={t('admin.reason.hint_member')}
            confirmLabel={t('admin.dob.send')}
            limits={options}
            validate={() =>
                !/^\d{4}-\d{2}-\d{2}$/.test(date) ? 'admin.errors.dob_invalid' : date === dob?.date ? 'admin.errors.dob_same' : undefined
            }
            onSubmit={send}
            onClose={onClose}
        >
            {dob && (
                <div className="flex flex-col gap-1">
                    <p className="text-sm">{t('admin.dob.current', { date: longDate(dob.date, intl), age: number(dob.age) })}</p>
                    <label htmlFor={`${id}-dob`} className="mt-1 text-sm font-semibold">
                        {t('admin.dob.new')}
                    </label>
                    <input
                        id={`${id}-dob`}
                        type="date"
                        className={inputClass}
                        value={date}
                        min={yearsAgo(options.maxAge)}
                        max={yearsAgo(options.minAge)}
                        aria-describedby={`${id}-age`}
                        onChange={(e) => setDate(e.target.value)}
                    />
                    <p id={`${id}-age`} className="text-mute text-[13px]" aria-live="polite">
                        {age !== null ? t('admin.dob.new_age', { age: number(age) }) : ''}
                    </p>
                    {crosses && <p className="bg-sun/20 rounded-lg p-2.5 text-sm">{t(`admin.dob.${crosses}`)}</p>}
                </div>
            )}
        </DecisionDialog>
    );
}
