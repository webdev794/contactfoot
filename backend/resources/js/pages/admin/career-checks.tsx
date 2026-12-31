import { AdminShell, DecisionDialog, DecisionLine, isolate, sub, tag, type AdminFrame, type DecisionDone } from '@/components/admin/admin-shell';
import { yearLabel } from '@/components/career/club-confirmations';
import { CoachPeriod, useEntryFacts, type CoachEntry } from '@/components/career/coach-entry';
import { panel } from '@/components/network/directory';
import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { FieldError, inputClass } from '@/components/passport/fields';
import { NewTabLink } from '@/components/site/new-tab-link';
import { useScrollIntoView } from '@/hooks/use-scroll-into-view';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { cn } from '@/lib/utils';
import { Link, router, usePage } from '@inertiajs/react';
import { shortDate } from '@shared/i18n';
import { FormEvent, useRef, useState } from 'react';

/**
 * Administration › Career checks (part 3c, decisions.md 2026-12-28; AdminCareerChecks): find a player and mark an entry
 * of their My career "Checked at a trial day" or back to "Declared", with a reason the player reads. Each entry shows
 * its level, the club's decision on this version (a rejection too: the team sees it, other clubs never do) and the
 * team's last decision. A decision goes back with the entry's version (admin.errors.changed when it changed meanwhile).
 * The email is shown to find the right person (admin only); never a phone number or the date of birth.
 */
interface CheckEntry {
    id: number;
    version: string;
    year: number;
    end_year: number | null;
    type: string;
    club_name: string;
    details: string | null;
    matches: number | null;
    goals: number | null;
    assists: number | null;
    level: 'declared' | 'trial_day' | 'club_confirmed';
    requested_on: string | null;
    team_checked_on: string | null;
    /** Trial days: attendance: the organising club's check at its trial day (not undone by the team). */
    trial_check: { club: string; event: string; event_date: string | null; on: string | null; by: string | null; counts: boolean } | null;
    club: { name: string; status: 'confirmed' | 'rejected'; on: string | null; counts: boolean } | null;
    last: { decision: 'checked' | 'declared'; on: string | null; by: string | null; reason: string | null } | null;
}

interface Player {
    id: number;
    name: string;
    email: string | null;
    status: 'active' | 'suspended' | null;
    minor: boolean;
    entries: CheckEntry[];
}

/** AdminCoachChecks::card (decisions.md 2026-12-30): a coach's main licence, career entries and diplomas. */
interface CoachCheckEntry extends CoachEntry {
    id: number;
    version: string;
    verification: 'declared' | 'team_checked';
    requested_on: string | null;
    team_checked_on: string | null;
    last: { decision: 'checked' | 'declared'; on: string | null; by: string | null; reason: string | null } | null;
}

interface CoachCheckDiploma {
    id: number;
    version: string;
    title: string;
    issuer: string;
    year: number;
    document: string | null;
    document_missing: boolean;
    status: 'declared' | 'verified' | 'refused';
    requested_on: string | null;
    last: { decision: 'verified' | 'refused'; on: string | null; by: string | null; reason: string | null } | null;
}

interface Coach {
    id: number;
    name: string;
    email: string | null;
    status: 'active' | 'suspended' | null;
    minor: boolean;
    licence: { name: string; state: 'checked' | 'not_confirmed' | 'declared' } | null;
    entries: CoachCheckEntry[];
    diplomas: CoachCheckDiploma[];
}

interface Props extends AdminFrame {
    /** Players' My career entries, or coaches' entries and diplomas (?who=coaches). */
    who: 'players' | 'coaches';
    coachResults: { coaches: Coach[]; more: boolean } | null;
    coachRequestedCount: number;
    query: string;
    requestedOnly: boolean;
    queryTooShort: boolean;
    results: { players: Player[]; more: boolean } | null;
    requestedCount: number;
    options: { minQuery: number; maxQuery: number; maxResults: number; maxReason: number; minReason: number };
}

type Decision = 'trial_day' | 'declared';

export default function AdminCareerChecks(props: Props) {
    const t = useT();
    const { number } = useLocale();
    const { options, results } = props;
    const [q, setQ] = useState(props.query);
    const [pending, setPending] = useState<{ entry: CheckEntry; decision: Decision } | null>(null);
    const [errors, setErrors] = useState<Record<number, string>>({});
    // B314: a diploma's document missing on the server when opened (CoachDiplomasController::open sends the admin here,
    // searching for that coach): the message, kept in view (the link opened a new tab).
    const docError = (usePage().props.errors as Record<string, string> | undefined)?.document;
    const missing = docError === 'diplomas.errors.missing';
    const missingRef = useRef<HTMLParagraphElement>(null);
    useScrollIntoView(missingRef, missing);

    const coaches = props.who === 'coaches';
    const who = coaches ? 'coaches' : undefined;
    const search = (e: FormEvent) => {
        e.preventDefault();
        router.get(
            route('admin.career_checks'),
            { who, q: q.trim() || undefined, requested: props.requestedOnly ? 1 : undefined },
            { preserveState: true },
        );
    };
    const toggleRequested = (on: boolean) =>
        router.get(route('admin.career_checks'), { who, q: props.query || undefined, requested: on ? 1 : undefined }, { preserveState: true });

    const send = (entry: CheckEntry, decision: Decision, reason: string | null, done: DecisionDone) => {
        setErrors((e) => ({ ...e, [entry.id]: '' }));
        router.post(
            route('admin.career_checks.decide', entry.id),
            { decision, version: entry.version, reason },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => done.onSuccess(),
                onError: (e) => {
                    if (e.reason === 'admin.errors.reason') {
                        done.onError(e.reason);
                        return;
                    }
                    done.onSuccess();
                    setErrors((all) => ({ ...all, [entry.id]: e.decision ?? e.version ?? Object.values(e)[0] ?? 'admin.errors.changed' }));
                },
                onFinish: () => done.onFinish(),
            },
        );
    };

    const entryName = pending ? isolate(`${pending.entry.club_name} (${yearLabel(pending.entry)})`) : '';

    return (
        <AdminShell tab="career_checks" frame={props}>
            <section className={panel} aria-labelledby="admin-career-title">
                <h2 id="admin-career-title" className={sub}>
                    {t('admin.career.title')}
                </h2>
                {missing && (
                    <p ref={missingRef} role="alert" className="bg-alert/10 text-alert mt-2 rounded-[10px] px-3 py-2.5 text-[15px] font-semibold">
                        {t('diplomas.errors.missing')}
                    </p>
                )}
                <div role="group" aria-label={t('admin.career.who_label')} className="mt-3 flex flex-wrap gap-2">
                    {(['players', 'coaches'] as const).map((w) => (
                        <Link
                            key={w}
                            href={route('admin.career_checks', w === 'coaches' ? { who: 'coaches' } : {})}
                            aria-current={props.who === w ? 'page' : undefined}
                            className={props.who === w ? btnPitch : btnGhost}
                        >
                            {t(w === 'coaches' ? 'admin.career.who_coaches' : 'admin.career.who_players')}
                        </Link>
                    ))}
                </div>
                <p className="text-mute mt-3 max-w-[80ch] text-sm">{t(coaches ? 'admin.career.coach_intro' : 'admin.career.intro')}</p>
                <form onSubmit={search} className="mt-4 flex flex-wrap items-end gap-2.5" role="search">
                    <label className="flex min-w-0 flex-1 basis-64 flex-col gap-1 text-sm font-semibold">
                        {t(coaches ? 'admin.career.coach_search_label' : 'admin.career.search_label')}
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
                        checked={props.requestedOnly}
                        onChange={(e) => toggleRequested(e.target.checked)}
                    />
                    {coaches
                        ? t('admin.career.coach_requested_only', { count: props.coachRequestedCount })
                        : t('admin.career.requested_only', { count: props.requestedCount })}
                </label>
            </section>

            {coaches ? (
                <CoachChecks props={props} />
            ) : (
                <div className="mt-4" aria-live="polite">
                    {props.queryTooShort ? (
                        <p className={cn(panel, 'text-mute')}>{t('admin.accounts.too_short', { min: number(options.minQuery) })}</p>
                    ) : results === null ? (
                        <p className={cn(panel, 'text-mute')}>{t('admin.career.start')}</p>
                    ) : results.players.length === 0 ? (
                        <p className={cn(panel, 'text-mute')}>{t('admin.career.none')}</p>
                    ) : (
                        <>
                            {results.more && <p className="text-mute text-sm">{t('admin.career.more', { shown: number(options.maxResults) })}</p>}
                            <ul className="mt-2 grid grid-cols-1 gap-3">
                                {results.players.map((p) => (
                                    <li key={p.id}>
                                        <PlayerCard player={p} errors={errors} onAct={(entry, decision) => setPending({ entry, decision })} />
                                    </li>
                                ))}
                            </ul>
                        </>
                    )}
                </div>
            )}

            <DecisionDialog
                open={pending !== null}
                title={
                    pending ? t(pending.decision === 'trial_day' ? 'admin.career.mark_title' : 'admin.career.unmark_title', { entry: entryName }) : ''
                }
                text={
                    pending
                        ? pending.decision === 'trial_day'
                            ? t('admin.career.mark_text')
                            : [
                                  pending.entry.team_checked_on ? t('admin.career.unmark_text') : '',
                                  pending.entry.trial_check ? t('admin.career.unmark_club_text') : '',
                              ]
                                  .filter(Boolean)
                                  .join(' ')
                        : ''
                }
                reasonHint={t('admin.reason.hint_member')}
                confirmLabel={pending ? t(pending.decision === 'trial_day' ? 'admin.career.mark' : 'admin.career.unmark') : ''}
                danger={pending?.decision === 'declared'}
                limits={options}
                onSubmit={(reason, done) => pending && send(pending.entry, pending.decision, reason, done)}
                onClose={() => setPending(null)}
            />
        </AdminShell>
    );
}

function PlayerCard({
    player: p,
    errors,
    onAct,
}: {
    player: Player;
    errors: Record<number, string>;
    onAct: (entry: CheckEntry, decision: Decision) => void;
}) {
    const t = useT();
    const { intl } = useLocale();
    const titleId = `admin-career-player-${p.id}`;
    const date = (d: string | null) => (d ? shortDate(d, intl) : '');

    return (
        <article className={cn(panel, 'flex flex-col gap-2')} aria-labelledby={titleId}>
            <div className="flex flex-wrap items-center gap-2">
                <h3 id={titleId} className="min-w-0 text-[19px] leading-tight break-words" dir="auto">
                    {p.name}
                </h3>
                {p.minor && <span className={tag}>{t('admin.career.minor')}</span>}
                {p.status === 'suspended' && <span className={cn(tag, 'bg-alert text-white')}>{t('admin.accounts.status.suspended')}</span>}
            </div>
            {p.email && (
                <p className="text-sm break-words">
                    <span dir="ltr">{p.email}</span>
                </p>
            )}
            {p.entries.length === 0 ? (
                <p className="text-mute text-sm">{t('admin.career.no_entries')}</p>
            ) : (
                <ol>
                    {p.entries.map((e) => {
                        const entryId = `admin-career-entry-${e.id}`;
                        const stats = (['matches', 'goals', 'assists'] as const).filter((k) => e[k] != null);
                        const club = e.club ? isolate(e.club.name) : '';
                        return (
                            <li key={e.id} className="border-line flex flex-wrap items-start justify-between gap-3 border-t py-3 first:border-t-0">
                                <div className="min-w-0 flex-1 basis-64">
                                    <p id={entryId} className="flex flex-wrap items-center gap-x-2 gap-y-1">
                                        <b dir="ltr">{yearLabel(e)}</b>
                                        <span dir="auto" className="min-w-0 font-semibold [overflow-wrap:anywhere]">
                                            {e.club_name}
                                        </span>
                                        <span className={tag}>{t(`career_types.${e.type}`)}</span>
                                        <span className={cn(tag, e.level !== 'declared' && 'bg-sun text-[#2b2000]')}>
                                            {t(`verification_levels.${e.level}`)}
                                        </span>
                                    </p>
                                    {stats.length > 0 && (
                                        <p className="text-mute text-sm">
                                            {stats.map((k) => t(`career.stat.${k}_count`, { count: e[k] ?? 0 })).join(' · ')}
                                        </p>
                                    )}
                                    {e.details && (
                                        <p className="text-sm break-words" dir="auto">
                                            {e.details}
                                        </p>
                                    )}
                                    <p className="text-mute text-sm">
                                        {[
                                            e.requested_on ? t('admin.career.requested', { date: date(e.requested_on) }) : '',
                                            e.team_checked_on ? t('admin.career.team_checked', { date: date(e.team_checked_on) }) : '',
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </p>
                                    {e.trial_check && (
                                        <p className={cn('text-sm [overflow-wrap:anywhere]', e.trial_check.counts ? 'text-mute' : 'text-alert')}>
                                            {t('admin.career.club_trial_check', {
                                                club: isolate(e.trial_check.club),
                                                event: isolate(e.trial_check.event),
                                                date: date(e.trial_check.event_date),
                                                by: isolate(e.trial_check.by ?? '—'),
                                            })}
                                            {!e.trial_check.counts && ` ${t('admin.career.club_trial_not_counting')}`}
                                        </p>
                                    )}
                                    {e.club && (
                                        <p
                                            className={cn(
                                                'text-sm [overflow-wrap:anywhere]',
                                                e.club.status === 'rejected' ? 'text-alert' : 'text-mute',
                                            )}
                                        >
                                            {e.club.status === 'rejected'
                                                ? t('admin.career.club_rejected', { club, date: date(e.club.on) })
                                                : e.club.counts
                                                  ? t('admin.career.club_confirmed', { club, date: date(e.club.on) })
                                                  : t('admin.career.club_not_counting', { club, date: date(e.club.on) })}
                                        </p>
                                    )}
                                    {e.last && (
                                        <div className="mt-1">
                                            <span className={tag}>{t(`admin.career.last.${e.last.decision}`)}</span>
                                            <DecisionLine on={e.last.on} by={e.last.by} reason={e.last.reason} />
                                        </div>
                                    )}
                                    <FieldError message={errors[e.id] || undefined} />
                                </div>
                                <div className="flex flex-wrap gap-2">
                                    {e.team_checked_on || e.trial_check ? (
                                        <button type="button" className={btnGhost} aria-describedby={entryId} onClick={() => onAct(e, 'declared')}>
                                            {t('admin.career.unmark')}
                                        </button>
                                    ) : (
                                        <button type="button" className={btnPitch} aria-describedby={entryId} onClick={() => onAct(e, 'trial_day')}>
                                            {t('admin.career.mark')}
                                        </button>
                                    )}
                                </div>
                            </li>
                        );
                    })}
                </ol>
            )}
        </article>
    );
}

type CoachPending =
    | { type: 'entry'; entry: CoachCheckEntry; decision: 'team_checked' | 'declared' }
    | { type: 'diploma'; diploma: CoachCheckDiploma; decision: 'verified' | 'refused' };

/** Coaches' section (decisions.md 2026-12-30): search results, the decisions and their popup. */
function CoachChecks({ props }: { props: Props }) {
    const t = useT();
    const { number } = useLocale();
    const { options, coachResults } = props;
    const [pending, setPending] = useState<CoachPending | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const send = (p: CoachPending, reason: string | null, done: DecisionDone) => {
        const key = p.type === 'entry' ? `e${p.entry.id}` : `d${p.diploma.id}`;
        setErrors((e) => ({ ...e, [key]: '' }));
        router.post(
            p.type === 'entry' ? route('admin.career_checks.coach_entry', p.entry.id) : route('admin.career_checks.diploma', p.diploma.id),
            { decision: p.decision, version: p.type === 'entry' ? p.entry.version : p.diploma.version, reason },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => done.onSuccess(),
                onError: (e) => {
                    if (e.reason === 'admin.errors.reason') {
                        done.onError(e.reason);
                        return;
                    }
                    done.onSuccess();
                    setErrors((all) => ({ ...all, [key]: e.decision ?? e.version ?? Object.values(e)[0] ?? 'admin.errors.changed' }));
                },
                onFinish: () => done.onFinish(),
            },
        );
    };

    const name = pending
        ? pending.type === 'entry'
            ? isolate(`${pending.entry.club_name} (${pending.entry.start_year})`)
            : isolate(`${pending.diploma.title} (${pending.diploma.year})`)
        : '';
    const dialog = (() => {
        if (!pending) return { title: '', text: '', confirm: '', reason: false, danger: false };
        if (pending.type === 'entry') {
            const check = pending.decision === 'team_checked';
            return {
                title: t(check ? 'admin.career.coach_mark_title' : 'admin.career.coach_unmark_title', { entry: name }),
                text: t(check ? 'admin.career.coach_mark_text' : 'admin.career.coach_unmark_text'),
                confirm: t(check ? 'admin.career.coach_mark' : 'admin.career.unmark'),
                reason: true,
                danger: !check,
            };
        }
        const verify = pending.decision === 'verified';
        return {
            title: t(verify ? 'admin.career.diploma_verify_title' : 'admin.career.diploma_refuse_title', { diploma: name }),
            text: t(verify ? 'admin.career.diploma_verify_text' : 'admin.career.diploma_refuse_text'),
            confirm: t(verify ? 'admin.career.diploma_verify' : 'admin.career.diploma_refuse'),
            reason: !verify,
            danger: !verify,
        };
    })();

    return (
        <>
            <div className="mt-4" aria-live="polite">
                {props.queryTooShort ? (
                    <p className={cn(panel, 'text-mute')}>{t('admin.accounts.too_short', { min: number(options.minQuery) })}</p>
                ) : coachResults === null ? (
                    <p className={cn(panel, 'text-mute')}>{t('admin.career.coach_start')}</p>
                ) : coachResults.coaches.length === 0 ? (
                    <p className={cn(panel, 'text-mute')}>{t('admin.career.coach_none')}</p>
                ) : (
                    <>
                        {coachResults.more && <p className="text-mute text-sm">{t('admin.career.more', { shown: number(options.maxResults) })}</p>}
                        <ul className="mt-2 grid grid-cols-1 gap-3">
                            {coachResults.coaches.map((c) => (
                                <li key={c.id}>
                                    <CoachCard coach={c} errors={errors} onAct={setPending} />
                                </li>
                            ))}
                        </ul>
                    </>
                )}
            </div>
            <DecisionDialog
                open={pending !== null}
                title={dialog.title}
                text={dialog.text}
                reasonHint={dialog.reason ? t('admin.reason.hint_member') : undefined}
                confirmLabel={dialog.confirm}
                danger={dialog.danger}
                limits={options}
                onSubmit={(reason, done) => pending && send(pending, reason, done)}
                onClose={() => setPending(null)}
            />
        </>
    );
}

function CoachCard({ coach: c, errors, onAct }: { coach: Coach; errors: Record<string, string>; onAct: (p: CoachPending) => void }) {
    const t = useT();
    const { intl } = useLocale();
    const label = useLabels();
    const facts = useEntryFacts();
    const titleId = `admin-career-coach-${c.id}`;
    const date = (d: string | null) => (d ? shortDate(d, intl) : '');

    return (
        <article className={cn(panel, 'flex flex-col gap-2')} aria-labelledby={titleId}>
            <div className="flex flex-wrap items-center gap-2">
                <h3 id={titleId} className="min-w-0 text-[19px] leading-tight break-words" dir="auto">
                    {c.name}
                </h3>
                {c.minor && <span className={tag}>{t('admin.career.minor')}</span>}
                {c.status === 'suspended' && <span className={cn(tag, 'bg-alert text-white')}>{t('admin.accounts.status.suspended')}</span>}
            </div>
            {c.email && (
                <p className="text-sm break-words">
                    <span dir="ltr">{c.email}</span>
                </p>
            )}
            {c.licence && (
                <p className="flex flex-wrap items-center gap-2 text-sm [overflow-wrap:anywhere]">
                    {t('admin.career.licence_line', { licence: isolate(c.licence.name) })}
                    <span
                        className={cn(
                            tag,
                            c.licence.state === 'checked' && 'bg-sun text-[#2b2000]',
                            c.licence.state === 'not_confirmed' && 'bg-alert text-white',
                        )}
                    >
                        {c.licence.state === 'checked'
                            ? t('passport.licence_checked')
                            : c.licence.state === 'not_confirmed'
                              ? t('passport.licence_not_confirmed')
                              : t('passport.licence_unchecked')}
                    </span>
                </p>
            )}

            <h4 className="mt-2 font-semibold">{t('admin.career.coach_entries')}</h4>
            {c.entries.length === 0 ? (
                <p className="text-mute text-sm">{t('admin.career.no_coach_entries')}</p>
            ) : (
                <ol>
                    {c.entries.map((e) => {
                        const entryId = `admin-coach-entry-${e.id}`;
                        return (
                            <li key={e.id} className="border-line flex flex-wrap items-start justify-between gap-3 border-t py-3 first:border-t-0">
                                <div className="min-w-0 flex-1 basis-64">
                                    <p id={entryId} className="flex flex-wrap items-center gap-x-2 gap-y-1">
                                        <b>
                                            <CoachPeriod entry={e} />
                                        </b>
                                        <span dir="auto" className="min-w-0 font-semibold [overflow-wrap:anywhere]">
                                            {e.club_name}
                                        </span>
                                        <span className={tag}>{label.position(e.role)}</span>
                                        <span className={cn(tag, e.verification === 'team_checked' && 'bg-sun text-[#2b2000]')}>
                                            {e.verification === 'team_checked' ? t('coach_career.level.team_checked') : t('coach_career.declared')}
                                        </span>
                                    </p>
                                    <p className="text-mute text-sm">{facts(e)}</p>
                                    {e.achievements && (
                                        <p className="text-sm break-words" dir="auto">
                                            {e.achievements}
                                        </p>
                                    )}
                                    {e.requested_on && (
                                        <p className="text-mute text-sm">{t('admin.career.requested', { date: date(e.requested_on) })}</p>
                                    )}
                                    {e.last && (
                                        <div className="mt-1">
                                            <span className={tag}>{t(`admin.career.last.${e.last.decision}`)}</span>
                                            <DecisionLine on={e.last.on} by={e.last.by} reason={e.last.reason} />
                                        </div>
                                    )}
                                    <FieldError message={errors[`e${e.id}`] || undefined} />
                                </div>
                                <div className="flex flex-wrap gap-2">
                                    {e.verification !== 'team_checked' && (
                                        <button
                                            type="button"
                                            className={btnPitch}
                                            aria-describedby={entryId}
                                            onClick={() => onAct({ type: 'entry', entry: e, decision: 'team_checked' })}
                                        >
                                            {t('admin.career.coach_mark')}
                                        </button>
                                    )}
                                    {(e.verification === 'team_checked' || e.requested_on) && (
                                        <button
                                            type="button"
                                            className={btnGhost}
                                            aria-describedby={entryId}
                                            onClick={() => onAct({ type: 'entry', entry: e, decision: 'declared' })}
                                        >
                                            {t('admin.career.unmark')}
                                        </button>
                                    )}
                                </div>
                            </li>
                        );
                    })}
                </ol>
            )}

            <h4 className="mt-2 font-semibold">{t('diplomas.title')}</h4>
            {c.diplomas.length === 0 ? (
                <p className="text-mute text-sm">{t('admin.career.no_diplomas')}</p>
            ) : (
                <ol>
                    {c.diplomas.map((d) => {
                        const diplomaId = `admin-coach-diploma-${d.id}`;
                        return (
                            <li key={d.id} className="border-line flex flex-wrap items-start justify-between gap-3 border-t py-3 first:border-t-0">
                                <div className="min-w-0 flex-1 basis-64">
                                    <p id={diplomaId} className="flex flex-wrap items-center gap-x-2 gap-y-1">
                                        <b dir="ltr">{d.year}</b>
                                        <span dir="auto" className="min-w-0 font-semibold [overflow-wrap:anywhere]">
                                            {d.title}
                                        </span>
                                        <span
                                            className={cn(
                                                tag,
                                                d.status === 'verified' && 'bg-sun text-[#2b2000]',
                                                d.status === 'refused' && 'bg-alert text-white',
                                            )}
                                        >
                                            {t(`diplomas.status.${d.status}`)}
                                        </span>
                                    </p>
                                    <p className="text-mute text-sm [overflow-wrap:anywhere]" dir="auto">
                                        {d.issuer}
                                    </p>
                                    <p className="text-sm">
                                        {d.document === null ? (
                                            <span className="text-mute">{t('admin.career.no_document')}</span>
                                        ) : d.document_missing ? (
                                            <span className="text-alert">{t('admin.career.document_missing')}</span>
                                        ) : (
                                            <NewTabLink
                                                href={d.document}
                                                newTabLabel={t('compare_offers.new_tab')}
                                                className="hit-area text-pitch-2 dark:text-sun inline-flex min-h-11 items-center font-semibold underline underline-offset-2"
                                            >
                                                {t('diplomas.open_document')}
                                            </NewTabLink>
                                        )}
                                    </p>
                                    {d.requested_on && (
                                        <p className="text-mute text-sm">{t('admin.career.requested', { date: date(d.requested_on) })}</p>
                                    )}
                                    {d.last && (
                                        <div className="mt-1">
                                            <span className={tag}>{t(`admin.career.last.${d.last.decision}`)}</span>
                                            <DecisionLine on={d.last.on} by={d.last.by} reason={d.last.reason} />
                                        </div>
                                    )}
                                    <FieldError message={errors[`d${d.id}`] || undefined} />
                                </div>
                                <div className="flex flex-wrap gap-2">
                                    {d.status !== 'verified' && (
                                        <button
                                            type="button"
                                            className={btnPitch}
                                            aria-describedby={diplomaId}
                                            onClick={() => onAct({ type: 'diploma', diploma: d, decision: 'verified' })}
                                        >
                                            {t('admin.career.diploma_verify')}
                                        </button>
                                    )}
                                    {d.status !== 'refused' && (
                                        <button
                                            type="button"
                                            className={btnGhost}
                                            aria-describedby={diplomaId}
                                            onClick={() => onAct({ type: 'diploma', diploma: d, decision: 'refused' })}
                                        >
                                            {t('admin.career.diploma_refuse')}
                                        </button>
                                    )}
                                </div>
                            </li>
                        );
                    })}
                </ol>
            )}
        </article>
    );
}
