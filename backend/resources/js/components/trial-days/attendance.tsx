import { yearLabel } from '@/components/career/club-confirmations';
import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { FieldError } from '@/components/passport/fields';
import { useLocale, useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { router } from '@inertiajs/react';
import { shortDate } from '@shared/i18n';
import { useState } from 'react';

/**
 * Trial days: attendance (decisions.md 2026-12-30). After its event, the organising club marks each registered player
 * present or absent (from the day after, for 14 days) and checks the career entries a player present asked to be
 * checked; the player (and a guardian whose link counts) sees the mark and the club that made it.
 */

export type Attendance = 'present' | 'absent' | null;

export interface AttendanceEntry {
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
    /** open: not checked by the club; checked: checked at this event; undone: the Contactfoot team undid the club's check. */
    state: 'open' | 'checked' | 'undone';
}

export interface ClubAttendanceRow {
    id: number;
    attendance: Attendance;
    attendance_on: string | null;
    entries: AttendanceEntry[];
    player: { name: string | null; age: number | null };
}

export interface PastTrialDay {
    id: number;
    title: string;
    city: string;
    date: string | null;
    club: string;
    status: string;
    attendance: Attendance;
    attendance_on: string | null;
    /** Y-m-d: the last day the club can mark attendance. */
    attendance_until: string | null;
}

/** Bidi isolation for names inside translated sentences (Arabic page, Latin club names). */
const isolate = (text: string) => `\u2068${text}\u2069`;

const tag = 'inline-flex items-center rounded-full bg-mint px-2.5 py-0.5 text-[13px] font-semibold text-pitch';

/** The window note above a past event's list (club side). */
export function AttendanceWindow({ open, reason, until }: { open: boolean; reason: string | null; until: string | null }) {
    const t = useT();
    const { intl } = useLocale();
    if (open) return <p className="text-mute mt-1 text-sm">{t('trial_days.attendance.open', { date: until ? shortDate(until, intl) : '' })}</p>;
    if (reason === 'attendance_closed') return <p className="text-mute mt-1 text-sm">{t('trial_days.attendance.closed')}</p>;
    return null;
}

/** Present / Absent for one registered player, and the entries to check when present (club side). */
export function AttendanceControls({ row, open }: { row: ClubAttendanceRow; open: boolean }) {
    const t = useT();
    const { intl } = useLocale();
    const [error, setError] = useState<string | undefined>();
    const [busy, setBusy] = useState(false);
    const name = row.player.name ?? '';
    const groupId = `attendance-${row.id}`;

    const mark = (attendance: 'present' | 'absent') => {
        setBusy(true);
        router.patch(
            route('trial_days.attendance', row.id),
            { attendance },
            {
                preserveScroll: true,
                onError: (e) => setError(e.attendance ?? Object.values(e)[0]),
                onSuccess: () => setError(undefined),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <div className="w-full">
            {open ? (
                <div role="group" aria-labelledby={groupId} className="flex flex-wrap items-center gap-2">
                    <span id={groupId} className="text-mute text-sm">
                        {t('trial_days.attendance.label', { name: isolate(name) })}
                    </span>
                    {(['present', 'absent'] as const).map((a) => (
                        <button
                            key={a}
                            type="button"
                            disabled={busy}
                            aria-pressed={row.attendance === a}
                            onClick={() => mark(a)}
                            className={cn(
                                row.attendance === a ? btnPitch : btnGhost,
                                a === 'absent' && row.attendance === a && 'bg-alert border-alert',
                            )}
                        >
                            {t(`trial_days.attendance.${a}`)}
                        </button>
                    ))}
                </div>
            ) : (
                <p className="text-sm">
                    <span className={cn(tag, row.attendance === 'absent' && 'bg-line text-ink', row.attendance === null && 'bg-line text-mute')}>
                        {t(`trial_days.attendance.${row.attendance ?? 'not_marked'}`)}
                    </span>
                </p>
            )}
            {row.attendance_on && <p className="text-mute mt-1 text-[13px]">{shortDate(row.attendance_on, intl)}</p>}
            <FieldError message={error} />
            {row.attendance === 'present' && <EntryChecks row={row} open={open} />}
        </div>
    );
}

function EntryChecks({ row, open }: { row: ClubAttendanceRow; open: boolean }) {
    const t = useT();
    const [errors, setErrors] = useState<Record<number, string>>({});
    const [busy, setBusy] = useState<number | null>(null);
    const name = row.player.name ?? '';
    const minor = row.player.age !== null && row.player.age < 18;

    const act = (e: AttendanceEntry, check: boolean) => {
        setBusy(e.id);
        const opts = {
            preserveScroll: true,
            onError: (err: Record<string, string>) => setErrors((x) => ({ ...x, [e.id]: err.entry_check ?? Object.values(err)[0] })),
            onSuccess: () => setErrors((x) => ({ ...x, [e.id]: '' })),
            onFinish: () => setBusy(null),
        };
        const url = route(check ? 'trial_days.entry_check' : 'trial_days.entry_uncheck', [row.id, e.id]);
        if (check) router.post(url, { version: e.version }, opts);
        else router.delete(url, { data: { version: e.version }, ...opts });
    };

    return (
        <div className="border-line mt-2 rounded-[10px] border p-2.5">
            <p className="text-sm font-semibold break-words">{t('trial_days.attendance.entries_title', { name: isolate(name) })}</p>
            {row.entries.length === 0 ? (
                <p className="text-mute text-sm">{t(minor ? 'trial_days.attendance.minor_note' : 'trial_days.attendance.no_entries')}</p>
            ) : (
                <>
                    <p className="text-mute text-[13px]">{t('trial_days.attendance.entries_note', { level: t('verification_levels.trial_day') })}</p>
                    <ul>
                        {row.entries.map((e) => {
                            const stats = (['matches', 'goals', 'assists'] as const).filter((k) => e[k] != null);
                            const entryId = `attendance-entry-${row.id}-${e.id}`;
                            return (
                                <li
                                    key={e.id}
                                    className="border-line flex flex-wrap items-start justify-between gap-2 border-t py-2 first:border-t-0"
                                >
                                    <div className="min-w-0 flex-1 basis-56">
                                        <p id={entryId} className="flex flex-wrap items-center gap-x-2 gap-y-1">
                                            <b dir="ltr">{yearLabel(e)}</b>
                                            <span dir="auto" className="min-w-0 font-semibold [overflow-wrap:anywhere]">
                                                {e.club_name}
                                            </span>
                                            <span className={tag}>{t(`career_types.${e.type}`)}</span>
                                            {e.state === 'checked' && (
                                                <span className={cn(tag, 'bg-sun text-[#2b2000]')}>{t('trial_days.attendance.checked')}</span>
                                            )}
                                            {e.state === 'undone' && (
                                                <span className={cn(tag, 'bg-line text-ink')}>{t('trial_days.attendance.undone')}</span>
                                            )}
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
                                        <FieldError message={errors[e.id] || undefined} />
                                    </div>
                                    {open && e.state !== 'undone' && (
                                        <button
                                            type="button"
                                            disabled={busy === e.id}
                                            aria-describedby={entryId}
                                            onClick={() => act(e, e.state !== 'checked')}
                                            className={e.state === 'checked' ? btnGhost : btnPitch}
                                        >
                                            {t(e.state === 'checked' ? 'trial_days.attendance.uncheck' : 'trial_days.attendance.check')}
                                        </button>
                                    )}
                                </li>
                            );
                        })}
                    </ul>
                </>
            )}
        </div>
    );
}

/** The player's (or a ward's) trial days that are over: what the organising club marked, and which club. */
export function PastTrialDays({ events, headingId, anchors = false }: { events: PastTrialDay[]; headingId: string; anchors?: boolean }) {
    const t = useT();
    const { intl } = useLocale();
    if (events.length === 0) return null;
    const today = new Date().toISOString().slice(0, 10);

    return (
        <section className="mt-3" aria-labelledby={headingId}>
            <h3 id={headingId} className="text-[20px]">
                {t('trial_days.past.title')}
            </h3>
            <ul>
                {events.map((d) => {
                    const club = isolate(d.club);
                    const on = d.attendance_on ? shortDate(d.attendance_on, intl) : '';
                    const text =
                        d.attendance === 'present'
                            ? t('trial_days.past.present', { club, date: on })
                            : d.attendance === 'absent'
                              ? t('trial_days.past.absent', { club, date: on })
                              : d.status === 'published' && d.attendance_until && d.attendance_until >= today
                                ? t('trial_days.past.waiting', { club, date: shortDate(d.attendance_until, intl) })
                                : t('trial_days.past.not_marked');
                    return (
                        <li key={d.id} id={anchors ? `trial-day-${d.id}` : undefined} className="border-line border-t py-2">
                            <p className="font-semibold break-words" dir="auto">
                                {d.city} · {d.title}
                            </p>
                            <p className="text-mute text-sm">
                                {d.date ? shortDate(d.date, intl) : ''} · <span dir="auto">{d.club}</span>
                            </p>
                            <p className={cn('text-sm', d.attendance === 'absent' && 'text-alert')}>{text}</p>
                        </li>
                    );
                })}
            </ul>
        </section>
    );
}
