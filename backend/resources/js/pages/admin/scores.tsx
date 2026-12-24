import { AdminShell, DecisionDialog, isolate, sub, tag, type AdminFrame, type DecisionDone } from '@/components/admin/admin-shell';
import { fieldLabel, panel } from '@/components/network/directory';
import { btnGhost, btnSun } from '@/components/opportunities/offer-card';
import { FieldError, inputClass } from '@/components/passport/fields';
import { useLocale, useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { router } from '@inertiajs/react';
import * as Dialog from '@radix-ui/react-dialog';
import { shortDate } from '@shared/i18n';
import { FormEvent, useState } from 'react';

/**
 * Administration › Scores (part 2b, decisions.md 2026-12-24): the matches of Football › News and scores, entered by the
 * Contactfoot team until a scores data provider is chosen. Latest kick-off first (filter by status); enter, edit or
 * remove a match (Admin\ScoresController, FootballMatch model methods with audit_log). The kick-off is typed in the
 * admin's own time and sent with its offset; scores (0 to 99) only for a live or finished match, the minute (0 to 130)
 * only while live.
 */
type MatchStatus = 'upcoming' | 'live' | 'finished' | 'postponed';

interface MatchItem {
    id: number;
    version: string;
    competition: string | null;
    home_team: string;
    away_team: string;
    status: MatchStatus;
    minute: number | null;
    home_score: number | null;
    away_score: number | null;
    kickoff_at: string | null;
    is_example: boolean;
    source: string;
}

interface Options {
    statuses: MatchStatus[];
    maxMinute: number;
    maxName: number;
    maxList: number;
    rangeDays: number;
}

interface Props extends AdminFrame {
    matches: MatchItem[];
    total: number;
    filters: { status: MatchStatus | null };
    options: Options;
}

interface MatchForm {
    competition: string;
    home_team: string;
    away_team: string;
    status: MatchStatus;
    minute: string;
    home_score: string;
    away_score: string;
    /** datetime-local value, in the admin's own time. */
    kickoff: string;
}

const statusTag: Record<MatchStatus, string> = {
    upcoming: 'bg-soft',
    live: 'bg-alert/15 text-alert',
    finished: 'bg-mint text-[#0b5d3b]',
    postponed: 'bg-soft',
};

const scored = (s: MatchStatus) => s === 'live' || s === 'finished';

/** An ISO time as the value of a datetime-local field, in the browser's time zone. */
function toLocalInput(iso: string | null): string {
    if (!iso) return '';
    const d = new Date(iso);
    if (Number.isNaN(d.getTime())) return '';
    const pad = (n: number) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}T${pad(d.getHours())}:${pad(d.getMinutes())}`;
}

export default function AdminScores(props: Props) {
    const t = useT();
    const { number, intl } = useLocale();
    const { matches, total, filters, options } = props;
    // The form: a new match (null) or the one edited.
    const [form, setForm] = useState<{ match: MatchItem | null } | null>(null);
    const [removing, setRemoving] = useState<MatchItem | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});
    // The day as the Scores panel of /news shows it (the shared date helper: weekday, year only when not this year), then the time.
    const time = new Intl.DateTimeFormat(intl, { hour: '2-digit', minute: '2-digit' });
    const when = (iso: string | null) => {
        const d = iso ? new Date(iso) : null;
        return d && !Number.isNaN(d.getTime()) ? `${shortDate(d, intl, { weekday: true })} ${time.format(d)}` : '';
    };
    const teams = (m: MatchItem) => t('admin.scores.teams', { home: isolate(m.home_team), away: isolate(m.away_team) });

    const remove = (m: MatchItem, done: DecisionDone) => {
        const key = `match-${m.id}`;
        setErrors((e) => ({ ...e, [key]: '' }));
        router.post(
            route('admin.scores.remove', { match: m.id }),
            { version: m.version },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => done.onSuccess(),
                onError: (e) => {
                    done.onSuccess();
                    setErrors((all) => ({ ...all, [key]: e.match ?? Object.values(e)[0] ?? 'admin.errors.changed' }));
                },
                onFinish: () => done.onFinish(),
            },
        );
    };

    return (
        <AdminShell tab="scores" frame={props}>
            <section className={cn(panel, 'flex flex-wrap items-start justify-between gap-3')} aria-labelledby="admin-scores-title">
                <div className="min-w-0 flex-1 basis-80">
                    <h2 id="admin-scores-title" className={sub}>
                        {t('admin.scores.title')} ({number(total)})
                    </h2>
                    <p className="text-mute mt-1 max-w-[80ch] text-sm">{t('admin.scores.intro')}</p>
                </div>
                <button type="button" className={btnSun} onClick={() => setForm({ match: null })}>
                    {t('admin.scores.add')}
                </button>
            </section>

            <div className="mt-4">
                <label className={cn(fieldLabel, 'max-w-xs')}>
                    {t('admin.scores.status_label')}
                    <select
                        className={inputClass}
                        value={filters.status ?? ''}
                        onChange={(e) =>
                            router.get(
                                route('admin.scores', e.target.value ? { status: e.target.value } : {}),
                                {},
                                { preserveScroll: true, preserveState: true },
                            )
                        }
                    >
                        <option value="">{t('news.tabs.all')}</option>
                        {options.statuses.map((s) => (
                            <option key={s} value={s}>
                                {t(`news.scores.status.${s}`)}
                            </option>
                        ))}
                    </select>
                </label>
            </div>

            <div className="mt-4" aria-live="polite">
                {matches.length === 0 ? (
                    <p className={cn(panel, 'text-mute')}>{filters.status ? t('admin.scores.none_filtered') : t('admin.scores.none')}</p>
                ) : (
                    <ul className="flex flex-col gap-3">
                        {matches.map((m) => {
                            const titleId = `admin-match-${m.id}`;
                            return (
                                <li key={m.id}>
                                    <article className={cn(panel, 'flex flex-col gap-2')} aria-labelledby={titleId}>
                                        <p className="flex flex-wrap items-center gap-2">
                                            <span className={cn(tag, statusTag[m.status])}>
                                                {m.status === 'live' && m.minute !== null
                                                    ? t('news.scores.live_minute', { minute: number(m.minute) })
                                                    : t(`news.scores.status.${m.status}`)}
                                            </span>
                                            {m.is_example && <span className={tag}>{t('news.example')}</span>}
                                            <span className="text-mute text-sm break-words">
                                                {[m.competition ? isolate(m.competition) : '', when(m.kickoff_at)].filter(Boolean).join(' · ')}
                                            </span>
                                        </p>
                                        <h3 id={titleId} className="flex flex-wrap items-baseline gap-x-3 gap-y-1 text-[19px] leading-tight">
                                            <span className="min-w-0 break-words" dir="auto">
                                                {m.home_team}
                                            </span>
                                            <b className="font-display text-pitch-2 dark:text-sun text-[22px]">
                                                {scored(m.status) && m.home_score !== null && m.away_score !== null
                                                    ? `${number(m.home_score)} – ${number(m.away_score)}`
                                                    : '–'}
                                            </b>
                                            <span className="min-w-0 break-words" dir="auto">
                                                {m.away_team}
                                            </span>
                                        </h3>
                                        <FieldError message={errors[`match-${m.id}`] || undefined} />
                                        <div className="flex flex-wrap gap-2">
                                            <button
                                                type="button"
                                                className={btnGhost}
                                                aria-describedby={titleId}
                                                onClick={() => setForm({ match: m })}
                                            >
                                                {t('admin.scores.edit')}
                                            </button>
                                            <button type="button" className={btnGhost} aria-describedby={titleId} onClick={() => setRemoving(m)}>
                                                {t('admin.scores.remove')}
                                            </button>
                                        </div>
                                    </article>
                                </li>
                            );
                        })}
                    </ul>
                )}
                {total > matches.length && <p className="text-mute mt-2 text-sm">{t('admin.scores.first', { shown: number(options.maxList) })}</p>}
            </div>

            <MatchDialog
                key={form ? `${form.match?.id ?? 'new'}-${form.match?.version ?? ''}` : 'closed'}
                open={form !== null}
                match={form?.match ?? null}
                options={options}
                onClose={() => setForm(null)}
            />

            <DecisionDialog
                open={removing !== null}
                title={removing ? t('admin.scores.remove_title', { teams: teams(removing) }) : ''}
                text={t('admin.scores.remove_text')}
                confirmLabel={t('admin.scores.remove')}
                danger
                limits={{ minReason: 0, maxReason: 0 }}
                onSubmit={(_reason, done) => removing && remove(removing, done)}
                onClose={() => setRemoving(null)}
            />
        </AdminShell>
    );
}

/** Enter or edit a match. Scores appear for a live or finished match, the minute for a live one. */
function MatchDialog({ open, match, options, onClose }: { open: boolean; match: MatchItem | null; options: Options; onClose: () => void }) {
    const t = useT();
    const [data, setData] = useState<MatchForm>(() => ({
        competition: match?.competition ?? '',
        home_team: match?.home_team ?? '',
        away_team: match?.away_team ?? '',
        status: match?.status ?? 'upcoming',
        minute: match?.minute != null ? String(match.minute) : '',
        home_score: match?.home_score != null ? String(match.home_score) : '',
        away_score: match?.away_score != null ? String(match.away_score) : '',
        kickoff: toLocalInput(match?.kickoff_at ?? null),
    }));
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const set = <K extends keyof MatchForm>(key: K, value: MatchForm[K]) => setData((d) => ({ ...d, [key]: value }));
    const num = (v: string) => (v.trim() === '' ? null : Number(v));

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const kickoff = data.kickoff ? new Date(data.kickoff) : null;
        if (!kickoff || Number.isNaN(kickoff.getTime())) {
            setErrors({ kickoff_at: 'admin.scores.errors.kickoff' });
            return;
        }
        setBusy(true);
        setErrors({});
        const payload = {
            competition: data.competition,
            home_team: data.home_team,
            away_team: data.away_team,
            status: data.status,
            minute: data.status === 'live' ? num(data.minute) : null,
            home_score: scored(data.status) ? num(data.home_score) : null,
            away_score: scored(data.status) ? num(data.away_score) : null,
            kickoff_at: kickoff.toISOString(),
            ...(match ? { version: match.version } : {}),
        };
        router.post(match ? route('admin.scores.update', { match: match.id }) : route('admin.scores.store'), payload, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => onClose(),
            onError: (errs) => setErrors(errs),
            onFinish: () => setBusy(false),
        });
    };

    const scoreError = errors.home_score ?? errors.away_score;
    const teamsError = errors.home_team ?? errors.away_team;

    return (
        <Dialog.Root open={open} onOpenChange={(o) => !o && onClose()}>
            <Dialog.Portal>
                <Dialog.Overlay className="fixed inset-0 z-50 bg-[rgba(5,20,12,.6)]" />
                <Dialog.Content
                    aria-describedby={undefined}
                    className="bg-surface text-ink fixed top-1/2 left-1/2 z-50 max-h-[92vh] w-[min(560px,94vw)] -translate-x-1/2 -translate-y-1/2 overflow-y-auto rounded-2xl p-[22px] shadow-xl"
                >
                    <Dialog.Title className="font-display text-[28px] leading-tight font-extrabold break-words">
                        {match ? t('admin.scores.edit_title') : t('admin.scores.add_title')}
                    </Dialog.Title>
                    <form onSubmit={submit} className="mt-4 flex flex-col gap-3" noValidate>
                        <label className={fieldLabel}>
                            {t('admin.scores.competition')}
                            <input
                                className={inputClass}
                                value={data.competition}
                                maxLength={options.maxName}
                                dir="auto"
                                onChange={(e) => set('competition', e.target.value)}
                                aria-invalid={!!errors.competition}
                            />
                            <FieldError message={errors.competition} />
                        </label>
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <label className={fieldLabel}>
                                {t('admin.scores.home_team')}
                                <input
                                    className={inputClass}
                                    value={data.home_team}
                                    maxLength={options.maxName}
                                    dir="auto"
                                    required
                                    onChange={(e) => set('home_team', e.target.value)}
                                    aria-invalid={!!errors.home_team}
                                />
                            </label>
                            <label className={fieldLabel}>
                                {t('admin.scores.away_team')}
                                <input
                                    className={inputClass}
                                    value={data.away_team}
                                    maxLength={options.maxName}
                                    dir="auto"
                                    required
                                    onChange={(e) => set('away_team', e.target.value)}
                                    aria-invalid={!!errors.away_team}
                                />
                            </label>
                        </div>
                        <FieldError message={teamsError} />
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <label className={fieldLabel}>
                                {t('admin.scores.kickoff')}
                                <input
                                    className={inputClass}
                                    type="datetime-local"
                                    value={data.kickoff}
                                    required
                                    onChange={(e) => set('kickoff', e.target.value)}
                                    aria-invalid={!!errors.kickoff_at}
                                />
                                <FieldError message={errors.kickoff_at} />
                            </label>
                            <label className={fieldLabel}>
                                {t('admin.scores.status_label')}
                                <select
                                    className={inputClass}
                                    value={data.status}
                                    onChange={(e) => set('status', e.target.value as MatchStatus)}
                                    aria-invalid={!!errors.status}
                                >
                                    {options.statuses.map((s) => (
                                        <option key={s} value={s}>
                                            {t(`news.scores.status.${s}`)}
                                        </option>
                                    ))}
                                </select>
                                <FieldError message={errors.status} />
                            </label>
                        </div>
                        {data.status === 'live' && (
                            <label className={cn(fieldLabel, 'max-w-[12rem]')}>
                                {t('admin.scores.minute')}
                                <input
                                    className={inputClass}
                                    type="number"
                                    inputMode="numeric"
                                    min={0}
                                    max={options.maxMinute}
                                    value={data.minute}
                                    onChange={(e) => set('minute', e.target.value)}
                                    aria-invalid={!!errors.minute}
                                />
                                <FieldError message={errors.minute} />
                            </label>
                        )}
                        {scored(data.status) && (
                            <fieldset>
                                <legend className="text-sm font-semibold">{t('admin.scores.score')}</legend>
                                <div className="mt-1 flex items-center gap-2">
                                    <input
                                        className={cn(inputClass, 'w-24')}
                                        type="number"
                                        inputMode="numeric"
                                        min={0}
                                        max={99}
                                        value={data.home_score}
                                        aria-label={t('admin.scores.home_score')}
                                        onChange={(e) => set('home_score', e.target.value)}
                                        aria-invalid={!!errors.home_score}
                                    />
                                    <span aria-hidden>–</span>
                                    <input
                                        className={cn(inputClass, 'w-24')}
                                        type="number"
                                        inputMode="numeric"
                                        min={0}
                                        max={99}
                                        value={data.away_score}
                                        aria-label={t('admin.scores.away_score')}
                                        onChange={(e) => set('away_score', e.target.value)}
                                        aria-invalid={!!errors.away_score}
                                    />
                                </div>
                                <FieldError message={scoreError} />
                            </fieldset>
                        )}
                        <p className="text-mute text-[13px]">{t('admin.scores.form_note')}</p>
                        <FieldError message={errors.match} />
                        <div className="mt-2 flex flex-wrap justify-end gap-2.5">
                            <Dialog.Close type="button" className={btnGhost}>
                                {t('admin.cancel')}
                            </Dialog.Close>
                            <button type="submit" disabled={busy} className={btnSun}>
                                {t('admin.scores.save')}
                            </button>
                        </div>
                    </form>
                </Dialog.Content>
            </Dialog.Portal>
        </Dialog.Root>
    );
}
