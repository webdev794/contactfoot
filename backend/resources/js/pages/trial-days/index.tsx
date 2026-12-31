import { DirectoryDialog, fieldLabel, linkBtn, panel } from '@/components/network/directory';
import { chip } from '@/components/news/article-meta';
import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { CountryOptions, FieldError, inputClass } from '@/components/passport/fields';
import { openAuthDialog } from '@/components/site/account-menu';
import { MessageButton } from '@/components/site/message-button';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import { AttendanceControls, AttendanceWindow, ClubAttendanceRow, PastTrialDay, PastTrialDays } from '@/components/trial-days/attendance';
import SiteLayout from '@/layouts/site-layout';
import { ageRangeVariant } from '@/lib/age-range';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { pagePath } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { otherYear } from '@shared/i18n';
import { FormEvent, useEffect, useMemo, useState } from 'react';

type Mode = 'guest' | 'player' | 'club' | 'other';
type Status = 'published' | 'cancelled' | 'hidden' | 'removed';

interface TrialDay {
    id: number;
    title: string;
    city: string;
    country: string;
    venue: string | null;
    /** Y-m-d, local date at the venue. */
    date: string | null;
    /** HH:MM, local time at the venue. */
    time: string | null;
    position: string | null;
    age_min: number | null;
    age_max: number | null;
    capacity: number;
    spots_left: number;
    description: string | null;
    club: { name: string | null; country: string | null; academy: boolean };
    status: Status;
    open: boolean;
    example: boolean;
    /** A women's football trial day (Football › Women's football). */
    womens: boolean;
    // players
    registration?: { id: number; status: 'registered' | 'withdrawn' } | null;
    block?: string | null;
}

interface ClubTrialDay extends TrialDay {
    club_verified: boolean;
    past: boolean;
    /** B117: hidden after an "asks for money" report: the club can't write to the registered players through it. */
    messaging_blocked: boolean;
    /** Part 2: the organising club may edit it (published, not past, club verified). */
    editable: boolean;
    /** Attendance (decisions.md 2026-12-30): the club marks attendance now (from the day after, 14 days). */
    attendance_open: boolean;
    attendance_reason: string | null;
    attendance_until: string | null;
    registered: (ClubAttendanceRow & {
        registered_at: string | null;
        player: { name: string | null; age: number | null; position: string | null; country: string | null };
    })[];
}

interface Options {
    positions: string[];
    countries: { code: string; continent: string }[];
    continents: string[];
    today: string;
    maxDate: string;
    maxCapacity: number;
    reportTypes: string[];
}

interface Props {
    stats: { open_offers: number; countries_covered: number; new_today: number };
    mode: Mode;
    role: string | null;
    selectedId: number | null;
    events: TrialDay[];
    registrations: TrialDay[];
    /** Attendance: the player's trial days that are over, with what the club marked. */
    pastRegistrations?: PastTrialDay[];
    clubEvents: ClubTrialDay[];
    /** Part 2: a parent or guardian's children (links that count) with their upcoming registrations, read only (and past ones). */
    wardRegistrations: { ward: { id: number; name: string }; events: TrialDay[]; past?: PastTrialDay[] }[];
    clubs: { id: number; name: string; country: string; verified: boolean }[];
    options: Options;
}

const tag = 'inline-flex items-center rounded-full bg-mint px-2.5 py-0.5 text-[13px] font-semibold text-pitch';
const warnTag = 'inline-flex items-center rounded-full bg-alert px-2.5 py-0.5 text-[13px] font-semibold text-white';

function useDates() {
    const { intl } = useLocale();
    return useMemo(() => {
        const day = new Intl.DateTimeFormat(intl, { day: 'numeric' });
        const month = new Intl.DateTimeFormat(intl, { month: 'short' });
        const full = new Intl.DateTimeFormat(intl, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' });
        const at = (d: string) => new Date(`${d}T12:00:00`);
        return {
            day: (d: string | null) => (d ? day.format(at(d)) : ''),
            month: (d: string | null) => (d ? month.format(at(d)) : ''),
            full: (d: string | null) => (d ? full.format(at(d)) : ''),
        };
    }, [intl]);
}

/** "Ages 16–20" / "Ages 16+" / "Up to age 20", or null. */
function useAgeText() {
    const t = useT();
    return (d: Pick<TrialDay, 'age_min' | 'age_max'>) => {
        const variant = ageRangeVariant(d.age_min, d.age_max);
        return variant
            ? t({ between: 'virtual_trials.ages', from: 'opportunities.ages_from', to: 'opportunities.ages_to' }[variant], {
                  min: d.age_min ?? '',
                  max: d.age_max ?? '',
              })
            : null;
    };
}

export default function TrialDays(props: Props) {
    const { stats, mode, events, registrations, clubEvents } = props;
    const t = useT();
    const { number } = useLocale();
    const [registering, setRegistering] = useState<TrialDay | null>(null);
    const [reporting, setReporting] = useState<TrialDay | null>(null);
    const [creating, setCreating] = useState(false);
    const wardRegistrations = props.wardRegistrations ?? [];
    const hasExamples = [...events, ...registrations, ...clubEvents, ...wardRegistrations.flatMap((w) => w.events)].some((d) => d.example);

    // A bell link (?event=<id>) scrolls to the event.
    useEffect(() => {
        if (props.selectedId) document.getElementById(`trial-day-${props.selectedId}`)?.scrollIntoView({ block: 'center' });
    }, [props.selectedId]);

    return (
        <SiteLayout
            hero={
                <SiteHero
                    title={t('pages.trial_days.title')}
                    subtitle={t('pages.trial_days.subtitle')}
                    aside={
                        <div className="flex flex-nowrap gap-4 sm:flex-wrap sm:gap-[22px]">
                            <HeroStat value={number(stats.open_offers)} label={t('home.stats.open_offers')} />
                            <HeroStat value={number(stats.countries_covered)} label={t('home.stats.countries_covered')} />
                            <HeroStat value={number(stats.new_today)} label={t('home.stats.new_today')} />
                        </div>
                    }
                />
            }
        >
            <Head title={t('nav.trial_days')} />
            <Notice mode={mode} role={props.role} />

            {mode === 'club' && (
                <section className="mb-6" aria-labelledby="td-club">
                    <div className="mb-3 flex flex-wrap items-center justify-between gap-3">
                        <h2 id="td-club" className="text-[26px]">
                            {t('trial_days.club.title')}
                        </h2>
                        <button
                            type="button"
                            onClick={() => setCreating((v) => !v)}
                            className={creating ? btnGhost : btnPitch}
                            aria-expanded={creating}
                        >
                            {creating ? t('virtual_trials.cancel') : t('trial_days.club.new')}
                        </button>
                    </div>
                    {creating && <TrialDayForm clubs={props.clubs} options={props.options} onDone={() => setCreating(false)} />}
                    {clubEvents.length === 0 ? (
                        <p className={cn(panel, 'text-mute')}>{t(props.clubs.length === 0 ? 'trial_days.club.no_club' : 'trial_days.club.empty')}</p>
                    ) : (
                        <ul className="flex flex-col gap-3">
                            {clubEvents.map((d) => (
                                <ClubEvent key={d.id} event={d} selected={d.id === props.selectedId} clubs={props.clubs} options={props.options} />
                            ))}
                        </ul>
                    )}
                </section>
            )}

            {mode === 'player' && registrations.length > 0 && (
                <section className="mb-6" aria-labelledby="td-mine">
                    <h2 id="td-mine" className="text-[26px]">
                        {t('trial_days.mine.title')}
                    </h2>
                    <ul>
                        {registrations.map((d) => (
                            <EventRow
                                key={d.id}
                                event={d}
                                mode={mode}
                                selected={d.id === props.selectedId}
                                onRegister={setRegistering}
                                onReport={setReporting}
                                mine
                            />
                        ))}
                    </ul>
                </section>
            )}

            {mode === 'player' && (props.pastRegistrations ?? []).length > 0 && (
                <div className="mb-6">
                    <PastTrialDays events={props.pastRegistrations ?? []} headingId="td-past" anchors />
                </div>
            )}

            {wardRegistrations.map(({ ward, events: wardEvents, past }) => (
                <section key={ward.id} className="mb-6" aria-labelledby={`td-ward-${ward.id}`}>
                    <h2 id={`td-ward-${ward.id}`} className="text-[26px] break-words">
                        {t('trial_days.ward.title', { name: ward.name })}
                    </h2>
                    <p className="text-mute text-sm">{t('trial_days.ward.note', { name: ward.name })}</p>
                    <ul>
                        {wardEvents.map((d) => (
                            <EventRow
                                key={d.id}
                                event={d}
                                mode="other"
                                selected={d.id === props.selectedId}
                                onRegister={setRegistering}
                                onReport={setReporting}
                                mine
                                readOnly
                            />
                        ))}
                    </ul>
                    <PastTrialDays events={past ?? []} headingId={`td-ward-past-${ward.id}`} />
                </section>
            ))}

            <section aria-labelledby="td-list">
                <h2 id="td-list" className={cn('text-[26px]', mode !== 'club' && registrations.length === 0 && 'sr-only')}>
                    {t('trial_days.list_title')}
                </h2>
                {events.length === 0 ? (
                    <p className={cn(panel, 'text-mute mt-2 text-center')}>{t('trial_days.empty')}</p>
                ) : (
                    <ul>
                        {events.map((d) => (
                            <EventRow
                                key={d.id}
                                event={d}
                                mode={mode}
                                selected={d.id === props.selectedId}
                                onRegister={setRegistering}
                                onReport={setReporting}
                            />
                        ))}
                    </ul>
                )}
            </section>

            <p className="text-mute mt-3 text-[13px]">{t('trial_days.note')}</p>
            {hasExamples && <p className="text-mute mt-1 text-[13px]">{t('trial_days.example_note')}</p>}

            <RegisterDialog event={registering} onClose={() => setRegistering(null)} />
            <ReportDialog event={reporting} reportTypes={props.options.reportTypes} onClose={() => setReporting(null)} />
        </SiteLayout>
    );
}

/** Guests: sign in. Other roles: a message. Players and clubs: nothing. */
function Notice({ mode, role }: { mode: Mode; role: string | null }) {
    const t = useT();
    if (mode === 'player' || mode === 'club') return null;
    return (
        <section className={cn(panel, 'mb-4 flex flex-wrap items-center justify-between gap-3')}>
            <p className="text-mute max-w-[70ch]">
                {mode === 'guest' ? t('trial_days.guest') : t('trial_days.other_role', { role: role ? t(`roles.${role}`) : '' })}
            </p>
            {mode === 'guest' && (
                <button type="button" onClick={() => openAuthDialog('signin')} className={btnPitch}>
                    {t('opportunities.card.sign_in')}
                </button>
            )}
        </section>
    );
}

/** Big day number and short month (football_trialdays.png). */
function DateBlock({ date }: { date: string | null }) {
    const dates = useDates();
    const { intl } = useLocale();
    return (
        <div className="text-pitch dark:text-sun w-14 flex-none text-center" aria-hidden>
            <b className="font-display block text-[40px] leading-none">{dates.day(date)}</b>
            <span className="font-display text-ink text-[17px] font-bold">{dates.month(date)}</span>
            {date && otherYear(date, intl) && <span className="text-mute block text-[13px] font-semibold">{otherYear(date, intl)}</span>}
        </div>
    );
}

function EventMeta({ event: d }: { event: TrialDay }) {
    const t = useT();
    const labels = useLabels();
    const dates = useDates();
    const age = useAgeText()(d);
    const organiser = d.club.country ? `${d.club.name} (${labels.country(d.club.country)})` : d.club.name;
    return (
        <>
            <p className="text-mute mt-0.5 flex flex-wrap gap-x-3 gap-y-0.5 text-sm">
                <span className="sr-only">{dates.full(d.date)}</span>
                {d.time && <span dir="ltr">{d.time}</span>}
                <span>{labels.country(d.country)}</span>
                <span dir="auto">{organiser}</span>
                <span>{t('trial_days.free')}</span>
            </p>
            <p className="text-mute mt-0.5 flex flex-wrap gap-x-3 gap-y-0.5 text-sm">
                <span>{d.position ? labels.position(d.position) : t('virtual_trials.any_position')}</span>
                {age && <span>{age}</span>}
                {d.venue && <span dir="auto">{d.venue}</span>}
            </p>
        </>
    );
}

function EventRow({
    event: d,
    mode,
    selected,
    mine,
    readOnly,
    onRegister,
    onReport,
}: {
    event: TrialDay;
    mode: Mode;
    selected: boolean;
    mine?: boolean;
    /** Part 2: a guardian's copy of their child's registration (no buttons). */
    readOnly?: boolean;
    onRegister: (d: TrialDay) => void;
    onReport: (d: TrialDay) => void;
}) {
    const t = useT();
    const [open, setOpen] = useState(selected);
    const registered = d.registration?.status === 'registered';
    const stopped = d.status !== 'published';

    return (
        <li
            id={mine ? undefined : `trial-day-${d.id}`}
            className={cn('border-line flex flex-wrap items-start gap-4 border-b py-4', selected && 'bg-mint/40 rounded-[12px] px-2')}
        >
            <DateBlock date={d.date} />
            <div className="min-w-0 flex-1">
                <h3 className="text-[clamp(20px,2.2vw,24px)] break-words" dir="auto">
                    {d.city} · {d.title}
                </h3>
                <EventMeta event={d} />
                <div className="mt-1.5 flex flex-wrap gap-1.5">
                    {stopped ? (
                        <span className={warnTag}>{t(`trial_days.status_note.${d.status}`)}</span>
                    ) : (
                        <span className={tag}>{t('trial_days.verified')}</span>
                    )}
                    {readOnly && !stopped && <span className={tag}>{t('trial_days.registered')}</span>}
                    {!stopped && !readOnly && (
                        <span className={cn(tag, d.spots_left === 0 && 'bg-line text-ink')}>
                            {d.spots_left === 0 ? t('trial_days.full') : t('trial_days.spots_left', { count: d.spots_left })}
                        </span>
                    )}
                    {d.womens && <span className={tag}>{t('opportunities.tag.womens')}</span>}
                    {d.example && <span className={chip}>{t('news.example')}</span>}
                </div>
                {d.description && (
                    <>
                        {/* Accessibility part 2: "Programme" is 44 px tall on phones, so its tap area never runs into the
                            "Message the club" button right under it (registered players). */}
                        <button type="button" onClick={() => setOpen((v) => !v)} aria-expanded={open} className={cn(linkBtn, 'mt-1 min-h-11')}>
                            {open ? t('trial_days.less') : t('trial_days.more')}
                        </button>
                        {open && (
                            <p className="mt-1 max-w-[75ch] text-sm break-words whitespace-pre-line" dir="auto">
                                {d.description}
                            </p>
                        )}
                    </>
                )}
                {mode === 'player' && registered && !stopped && d.registration && (
                    <div className="mt-1 flex flex-wrap items-center gap-x-4">
                        <MessageButton url={route('messages.trial_day', d.registration.id)} label={t('messages.start.club')} />
                        <WithdrawButton event={d} />
                    </div>
                )}
            </div>
            {!readOnly && (
                <div className="flex flex-col items-end gap-1">
                    <Action event={d} mode={mode} onRegister={onRegister} />
                    {mode !== 'guest' && !stopped && (
                        <button type="button" onClick={() => onReport(d)} className="text-mute min-h-11 text-sm underline underline-offset-2">
                            {t('opportunities.report.button')}
                        </button>
                    )}
                </div>
            )}
        </li>
    );
}

function Action({ event: d, mode, onRegister }: { event: TrialDay; mode: Mode; onRegister: (d: TrialDay) => void }) {
    const t = useT();
    if (d.status !== 'published') {
        return (
            <button type="button" disabled className={btnGhost}>
                {t('trial_days.blocked')}
            </button>
        );
    }
    if (mode === 'guest') {
        return (
            <button type="button" onClick={() => openAuthDialog('signin')} className={btnPitch}>
                {t('trial_days.register')}
            </button>
        );
    }
    if (mode !== 'player') return null;
    if (d.registration?.status === 'registered') {
        return <span className={cn(btnGhost, 'border-pitch text-pitch dark:border-sun dark:text-sun')}>{t('trial_days.registered')}</span>;
    }
    if (d.spots_left === 0 && d.block === 'full') {
        return (
            <button type="button" disabled className={btnGhost}>
                {t('trial_days.full')}
            </button>
        );
    }
    return (
        <button type="button" onClick={() => onRegister(d)} className={btnPitch}>
            {t('trial_days.register')}
        </button>
    );
}

function WithdrawButton({ event: d }: { event: TrialDay }) {
    const t = useT();
    const [confirm, setConfirm] = useState(false);
    const [error, setError] = useState<string | undefined>();
    const withdraw = () =>
        router.delete(route('trial_days.withdraw', d.id), {
            preserveScroll: true,
            onError: (e) => setError(e.register ?? Object.values(e)[0]),
        });
    return (
        <span className="inline-flex flex-wrap items-center gap-2">
            {confirm ? (
                <>
                    <button type="button" onClick={withdraw} className={cn(linkBtn, 'min-h-11')}>
                        {t('trial_days.withdraw_yes')}
                    </button>
                    <button type="button" onClick={() => setConfirm(false)} className="text-mute min-h-11 text-sm underline underline-offset-2">
                        {t('virtual_trials.cancel')}
                    </button>
                </>
            ) : (
                <button type="button" onClick={() => setConfirm(true)} className="text-mute min-h-11 text-sm underline underline-offset-2">
                    {t('trial_days.withdraw')}
                </button>
            )}
            <FieldError message={error} />
        </span>
    );
}

/** Text for a refusal; age_out_of_range names the event's range ("This trial day is for players aged 16–20"). */
function blockText(t: ReturnType<typeof useT>, d: TrialDay, reason: string): string {
    const variant = reason === 'age_out_of_range' ? ageRangeVariant(d.age_min, d.age_max) : null;
    return variant ? t(`trial_days.errors.age_${variant}`, { min: d.age_min ?? '', max: d.age_max ?? '' }) : t(`trial_days.errors.${reason}`);
}

function RegisterDialog({ event, onClose }: { event: TrialDay | null; onClose: () => void }) {
    const t = useT();
    return (
        <DirectoryDialog open={event !== null} onClose={onClose} title={t('trial_days.dialog.title')}>
            {event && <RegisterBody key={event.id} event={event} onClose={onClose} />}
        </DirectoryDialog>
    );
}

function RegisterBody({ event, onClose }: { event: TrialDay; onClose: () => void }) {
    const t = useT();
    const dates = useDates();
    const [error, setError] = useState<string | undefined>();
    const [busy, setBusy] = useState(false);
    const reason = event.block ?? null;
    const toPassport = reason === 'date_of_birth_required' || reason === 'guardian_required';
    const register = () => {
        setError(undefined);
        setBusy(true);
        router.post(
            route('trial_days.register', event.id),
            {},
            {
                preserveScroll: true,
                onSuccess: onClose,
                onError: (e) => setError(e.register ?? Object.values(e)[0]),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <>
            <p className="mt-1 font-semibold break-words" dir="auto">
                {event.city} · {event.title}
            </p>
            <p className="text-mute text-sm">{[dates.full(event.date), event.time, event.club.name].filter(Boolean).join(' · ')}</p>
            {reason ? (
                <>
                    <p role="note" className="bg-sun/40 mt-4 rounded-[10px] p-3 text-sm">
                        {blockText(t, event, reason)}
                    </p>
                    <div className="mt-5 flex flex-wrap justify-end gap-2.5">
                        <button type="button" onClick={onClose} className={btnGhost}>
                            {t('opportunities.close')}
                        </button>
                        {toPassport && (
                            <Link
                                href={pagePath('passport') + (reason === 'date_of_birth_required' ? '?edit=1' : '?guardian=1')}
                                className={btnPitch}
                            >
                                {t('nav.passport')}
                            </Link>
                        )}
                    </div>
                </>
            ) : (
                <>
                    <ul className="mt-4 flex list-disc flex-col gap-1.5 ps-5 text-sm">
                        <li>{t('trial_days.dialog.shared')}</li>
                        <li>{t('trial_days.dialog.guardian')}</li>
                        <li>{t('trial_days.dialog.free')}</li>
                    </ul>
                    {error && (
                        <p role="alert" className="text-alert mt-3 text-sm">
                            {error.startsWith('trial_days.errors.') ? blockText(t, event, error.slice('trial_days.errors.'.length)) : t(error)}
                        </p>
                    )}
                    <div className="mt-5 flex flex-wrap justify-end gap-2.5">
                        <button type="button" onClick={onClose} className={btnGhost}>
                            {t('opportunities.apply_dialog.cancel')}
                        </button>
                        <button type="button" onClick={register} disabled={busy} className={btnPitch}>
                            {t('trial_days.dialog.confirm')}
                        </button>
                    </div>
                </>
            )}
        </>
    );
}

function ReportDialog({ event, reportTypes, onClose }: { event: TrialDay | null; reportTypes: string[]; onClose: () => void }) {
    const t = useT();
    return (
        <DirectoryDialog open={event !== null} onClose={onClose} title={t('trial_days.report.title')}>
            {event && <ReportForm key={event.id} event={event} reportTypes={reportTypes} onClose={onClose} />}
        </DirectoryDialog>
    );
}

function ReportForm({ event, reportTypes, onClose }: { event: TrialDay; reportTypes: string[]; onClose: () => void }) {
    const t = useT();
    const [sent, setSent] = useState(false);
    const form = useForm({ type: '', anonymous: false as boolean, description: '' });
    const errors = form.errors as Record<string, string | undefined>;
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('trial_days.report', event.id), { preserveScroll: true, onSuccess: () => setSent(true) });
    };

    if (sent) {
        return (
            <>
                <p className="mt-4" role="status">
                    {t('trial_days.report.thanks')}
                </p>
                <div className="mt-5 flex justify-end">
                    <button type="button" onClick={onClose} className={btnPitch}>
                        {t('opportunities.close')}
                    </button>
                </div>
            </>
        );
    }

    return (
        <form onSubmit={submit} noValidate>
            <p className="text-mute mt-1 text-sm break-words" dir="auto">
                {event.city} · {event.title} · {event.club.name}
            </p>
            <label className={cn(fieldLabel, 'mt-4')}>
                {t('opportunities.report.reason')}
                <select value={form.data.type} onChange={(e) => form.setData('type', e.target.value)} className={inputClass} required>
                    <option value="" disabled>
                        {t('reports.choose_reason')}
                    </option>
                    {reportTypes.map((type) => (
                        <option key={type} value={type}>
                            {t(`report_types.${type}`)}
                        </option>
                    ))}
                </select>
                <FieldError message={errors.type} />
            </label>
            <label className={cn(fieldLabel, 'mt-3')}>
                {t('opportunities.report.details')}
                <textarea
                    value={form.data.description}
                    onChange={(e) => form.setData('description', e.target.value)}
                    rows={3}
                    maxLength={1000}
                    className={inputClass}
                />
                <FieldError message={errors.description} />
            </label>
            <label className="mt-3 flex items-center gap-2 text-sm font-semibold">
                <input
                    type="checkbox"
                    className="size-5"
                    checked={form.data.anonymous}
                    onChange={(e) => form.setData('anonymous', e.target.checked)}
                />
                {t('opportunities.report.anonymous')}
            </label>
            {errors.report && (
                <FieldError
                    message={errors.report === 'not_available' ? 'trial_days.report.not_available' : `opportunities.report.${errors.report}`}
                />
            )}
            <div className="mt-5 flex flex-wrap justify-end gap-2.5">
                <button type="button" onClick={onClose} className={btnGhost}>
                    {t('opportunities.apply_dialog.cancel')}
                </button>
                <button type="submit" disabled={form.processing || !form.data.type} className={btnPitch}>
                    {t('opportunities.report.send')}
                </button>
            </div>
        </form>
    );
}

// ---- Clubs ---------------------------------------------------------------

function ClubEvent({ event: d, selected, clubs, options }: { event: ClubTrialDay; selected: boolean; clubs: Props['clubs']; options: Options }) {
    const t = useT();
    const labels = useLabels();
    const dates = useDates();
    const [confirm, setConfirm] = useState(false);
    const [editing, setEditing] = useState(false);
    const [error, setError] = useState<string | undefined>();
    const [open, setOpen] = useState(selected || d.registered.length > 0);
    const statusKey = d.status !== 'published' ? `trial_days.club.status.${d.status}` : d.past ? 'trial_days.club.past' : null;

    const cancel = () =>
        router.post(
            route('trial_days.cancel', d.id),
            {},
            {
                preserveScroll: true,
                onError: (e) => setError(e.trial_day ?? Object.values(e)[0]),
                onSuccess: () => {
                    setConfirm(false);
                    setEditing(false);
                },
            },
        );

    return (
        <li id={`trial-day-${d.id}`} className={cn(panel, 'flex flex-wrap items-start gap-4', selected && 'border-pitch')}>
            <DateBlock date={d.date} />
            <div className="min-w-0 flex-1">
                <h3 className="text-[clamp(20px,2.2vw,24px)] break-words" dir="auto">
                    {d.city} · {d.title}
                </h3>
                <EventMeta event={d} />
                <div className="mt-1.5 flex flex-wrap gap-1.5">
                    <span className={tag}>{t('trial_days.club.registered', { count: d.capacity - d.spots_left, capacity: d.capacity })}</span>
                    {statusKey && (
                        <span className={cn(tag, d.status === 'hidden' || d.status === 'removed' ? 'bg-alert text-white' : 'bg-line text-ink')}>
                            {t(statusKey)}
                        </span>
                    )}
                    {d.womens && <span className={tag}>{t('opportunities.tag.womens')}</span>}
                    {d.example && <span className={chip}>{t('news.example')}</span>}
                </div>
                {!d.club_verified && <p className="bg-sun/40 mt-2 rounded-[10px] p-2.5 text-sm">{t('trial_days.club.not_verified')}</p>}

                {d.club_verified && (
                    <div className="mt-2">
                        <button type="button" onClick={() => setOpen((v) => !v)} aria-expanded={open} className={cn(linkBtn, 'min-h-11')}>
                            {open ? t('trial_days.club.hide_list') : t('trial_days.club.show_list')}
                        </button>
                        {open && d.past && d.registered.length > 0 && (
                            <AttendanceWindow open={d.attendance_open} reason={d.attendance_reason} until={d.attendance_until} />
                        )}
                        {open &&
                            (d.registered.length === 0 ? (
                                <p className="text-mute mt-1 text-sm">{t('trial_days.club.no_registrations')}</p>
                            ) : (
                                <ul className="mt-1">
                                    {d.registered.map((r) => (
                                        <li key={r.id} className="border-line flex flex-wrap items-center justify-between gap-x-3 border-t py-2">
                                            <span>
                                                <b dir="auto">{r.player.name}</b>{' '}
                                                <span className="text-mute text-sm">
                                                    {[
                                                        r.player.age !== null ? t('virtual_trials.club.age_count', { count: r.player.age }) : null,
                                                        labels.position(r.player.position),
                                                        labels.country(r.player.country),
                                                        t('trial_days.club.registered_on', { date: dates.full(r.registered_at) }),
                                                    ]
                                                        .filter(Boolean)
                                                        .join(' · ')}
                                                </span>
                                            </span>
                                            {!d.messaging_blocked && (
                                                <MessageButton
                                                    url={route('messages.trial_day', r.id)}
                                                    label={t('messages.start.player', { name: r.player.name ?? '' })}
                                                />
                                            )}
                                            {d.past && d.status === 'published' && <AttendanceControls row={r} open={d.attendance_open} />}
                                        </li>
                                    ))}
                                </ul>
                            ))}
                        {open && d.messaging_blocked && d.registered.length > 0 && (
                            <p className="bg-sun/40 mt-2 rounded-[10px] p-2.5 text-sm">{t('messages.errors.under_review')}</p>
                        )}
                        {open && <p className="text-mute mt-2 text-[13px]">{t('trial_days.club.privacy')}</p>}
                    </div>
                )}
            </div>
            {d.status === 'published' && !d.past && (
                // B115: on a phone the cancel button goes under the event (beside it, it squeezed the text to one word a line).
                <div className="flex w-full flex-wrap items-center justify-end gap-x-3 gap-y-1 sm:w-auto sm:flex-col sm:items-end">
                    {d.editable && !confirm && (
                        <button type="button" onClick={() => setEditing((v) => !v)} className={editing ? btnGhost : btnPitch} aria-expanded={editing}>
                            {/* B263: "Close without saving", never "Cancel" beside "Cancel this trial day". */}
                            {editing ? t('trial_days.edit.close') : t('trial_days.edit.button')}
                        </button>
                    )}
                    {confirm ? (
                        <>
                            <button type="button" onClick={cancel} className={cn(btnGhost, 'border-alert text-alert')}>
                                {t('trial_days.club.cancel_yes')}
                            </button>
                            <button
                                type="button"
                                onClick={() => setConfirm(false)}
                                className="text-mute min-h-11 text-sm underline underline-offset-2"
                            >
                                {t('trial_days.club.cancel_no')}
                            </button>
                        </>
                    ) : (
                        <button type="button" onClick={() => setConfirm(true)} className={btnGhost}>
                            {t('trial_days.club.cancel')}
                        </button>
                    )}
                    <FieldError message={error} />
                </div>
            )}
            {/* B264: the form stays open once the event can no longer be edited (hidden, cancelled or over meanwhile), so the
                refused save shows its reason (trial_days.errors.edit_*) and keeps the typed values; it has its own Close then. */}
            {editing && (
                <div className="w-full">
                    <TrialDayForm clubs={clubs} options={options} event={d} onDone={() => setEditing(false)} />
                </div>
            )}
        </li>
    );
}

/**
 * Posting a trial day, or (part 2) editing one of the club's own: then only the date, time, place, details and number of
 * places change (TrialDay::EDITABLE); the club, position, ages and women's tag stay as posted.
 */
function TrialDayForm({ clubs, options, event, onDone }: { clubs: Props['clubs']; options: Options; event?: ClubTrialDay; onDone: () => void }) {
    const t = useT();
    const labels = useLabels();
    const verified = clubs.filter((c) => c.verified);
    const first = verified[0] ?? clubs[0];
    const registered = event ? event.capacity - event.spots_left : 0;
    const form = useForm({
        club_id: first ? String(first.id) : '',
        title: event?.title ?? '',
        city: event?.city ?? '',
        country: event?.country ?? '',
        venue: event?.venue ?? '',
        event_date: event?.date ?? '',
        start_time: event?.time ?? '',
        position: '',
        age_min: '',
        age_max: '',
        capacity: event ? String(event.capacity) : '',
        description: event?.description ?? '',
        is_womens: false as boolean,
        free_trial_declared: false as boolean,
    });
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({
            ...d,
            position: d.position || null,
            venue: d.venue || null,
            start_time: d.start_time || null,
            description: d.description || null,
            age_min: d.age_min === '' ? null : Number(d.age_min),
            age_max: d.age_max === '' ? null : Number(d.age_max),
            capacity: d.capacity === '' ? null : Number(d.capacity),
        }));
        if (event) {
            form.transform((d) => ({
                title: d.title,
                city: d.city,
                country: d.country,
                venue: d.venue || null,
                event_date: d.event_date,
                start_time: d.start_time || null,
                capacity: d.capacity === '' ? null : Number(d.capacity),
                description: d.description || null,
            }));
            form.patch(route('trial_days.update', event.id), { preserveScroll: true, onSuccess: onDone });
            return;
        }
        form.post(route('trial_days.store'), { preserveScroll: true, onSuccess: onDone });
    };

    if (!event && clubs.length === 0) return <p className={cn(panel, 'text-mute mb-4')}>{t('trial_days.club.no_club')}</p>;
    if (!event && verified.length === 0) return <p className={cn(panel, 'mb-4')}>{t('trial_days.errors.club_not_verified')}</p>;

    const text = (name: 'title' | 'city' | 'venue', max: number, placeholder?: string) => (
        <input
            value={form.data[name]}
            onChange={(e) => form.setData(name, e.target.value)}
            maxLength={max}
            className={inputClass}
            placeholder={placeholder}
            dir="auto"
        />
    );

    return (
        <form onSubmit={submit} noValidate className={cn(event ? 'border-line mt-3 border-t pt-3' : cn(panel, 'mb-4'), 'grid gap-3 sm:grid-cols-2')}>
            <h3 className="text-[22px] sm:col-span-2">{t(event ? 'trial_days.edit.title' : 'trial_days.club.new')}</h3>
            {event && <p className="text-mute text-sm sm:col-span-2">{t('trial_days.edit.note')}</p>}
            {!event && verified.length > 1 && (
                <label className={cn(fieldLabel, 'sm:col-span-2')}>
                    {t('trial_days.form.club')}
                    <select value={form.data.club_id} onChange={(e) => form.setData('club_id', e.target.value)} className={inputClass}>
                        {verified.map((c) => (
                            <option key={c.id} value={c.id}>
                                {c.name}
                            </option>
                        ))}
                    </select>
                    <FieldError message={errors.club_id} />
                </label>
            )}
            <label className={cn(fieldLabel, 'sm:col-span-2')}>
                {t('trial_days.form.title')}
                {text('title', 120, t('trial_days.form.title_example'))}
                <FieldError message={errors.title} />
            </label>
            <label className={fieldLabel}>
                {t('trial_days.form.city')}
                {text('city', 80)}
                <FieldError message={errors.city} />
            </label>
            <label className={fieldLabel}>
                {t('trial_days.form.country')}
                <select value={form.data.country} onChange={(e) => form.setData('country', e.target.value)} className={inputClass}>
                    <option value="" disabled>
                        {t('trial_days.form.choose')}
                    </option>
                    <CountryOptions options={options} />
                </select>
                <FieldError message={errors.country} />
            </label>
            <label className={cn(fieldLabel, 'sm:col-span-2')}>
                {t('trial_days.form.venue')}
                {text('venue', 160)}
                <FieldError message={errors.venue} />
            </label>
            <label className={fieldLabel}>
                {t('trial_days.form.date')}
                <input
                    type="date"
                    min={options.today}
                    max={options.maxDate}
                    value={form.data.event_date}
                    onChange={(e) => form.setData('event_date', e.target.value)}
                    className={inputClass}
                />
                <FieldError message={errors.event_date} />
            </label>
            <label className={fieldLabel}>
                {t('trial_days.form.time')}
                <input type="time" value={form.data.start_time} onChange={(e) => form.setData('start_time', e.target.value)} className={inputClass} />
                <FieldError message={errors.start_time} />
            </label>
            {!event && (
                <label className={fieldLabel}>
                    {t('trial_days.form.position')}
                    <select value={form.data.position} onChange={(e) => form.setData('position', e.target.value)} className={inputClass}>
                        <option value="">{t('virtual_trials.any_position')}</option>
                        {options.positions.map((p) => (
                            <option key={p} value={p}>
                                {labels.position(p)}
                            </option>
                        ))}
                    </select>
                    <FieldError message={errors.position} />
                </label>
            )}
            <label className={fieldLabel}>
                {t('trial_days.form.capacity')}
                <input
                    type="number"
                    min={Math.max(1, registered)}
                    max={options.maxCapacity}
                    value={form.data.capacity}
                    onChange={(e) => form.setData('capacity', e.target.value)}
                    className={inputClass}
                />
                {event && registered > 0 && (
                    <span className="text-mute text-[13px] font-normal">{t('trial_days.edit.capacity_min', { count: registered })}</span>
                )}
                <FieldError message={errors.capacity === 'trial_days.errors.capacity_below_registered' ? undefined : errors.capacity} />
                {errors.capacity === 'trial_days.errors.capacity_below_registered' && (
                    <p className="text-alert text-sm" role="alert">
                        {t('trial_days.errors.capacity_below_registered', { count: registered })}
                    </p>
                )}
            </label>
            {!event && (
                <div className="grid grid-cols-2 gap-3 sm:col-span-2 sm:max-w-md">
                    <label className={fieldLabel}>
                        {t('trial_days.form.age_min')}
                        <input
                            type="number"
                            min={14}
                            max={45}
                            value={form.data.age_min}
                            onChange={(e) => form.setData('age_min', e.target.value)}
                            className={inputClass}
                        />
                    </label>
                    <label className={fieldLabel}>
                        {t('trial_days.form.age_max')}
                        <input
                            type="number"
                            min={14}
                            max={45}
                            value={form.data.age_max}
                            onChange={(e) => form.setData('age_max', e.target.value)}
                            className={inputClass}
                        />
                    </label>
                    <div className="col-span-2">
                        <FieldError message={errors.age_min ?? errors.age_max} />
                    </div>
                </div>
            )}
            <label className={cn(fieldLabel, 'sm:col-span-2')}>
                {t('trial_days.form.description')}
                <textarea
                    value={form.data.description}
                    onChange={(e) => form.setData('description', e.target.value)}
                    rows={4}
                    maxLength={2000}
                    className={inputClass}
                    dir="auto"
                />
                <FieldError message={errors.description} />
            </label>
            {!event && (
                <>
                    <label className="flex items-start gap-2 text-sm sm:col-span-2">
                        <input
                            type="checkbox"
                            checked={form.data.is_womens}
                            onChange={(e) => form.setData('is_womens', e.target.checked)}
                            className="mt-1 size-4"
                        />
                        <span>{t('trial_days.form.womens')}</span>
                    </label>
                    {/* B317: the declaration's error right after its box, so the box gets aria-invalid / aria-describedby. */}
                    <div className="sm:col-span-2">
                        <label className="flex items-start gap-2 text-sm">
                            <input
                                type="checkbox"
                                checked={form.data.free_trial_declared}
                                onChange={(e) => form.setData('free_trial_declared', e.target.checked)}
                                className="mt-1 size-4"
                            />
                            <span>{t('trial_days.form.free')}</span>
                        </label>
                        <FieldError message={errors.free_trial_declared} />
                    </div>
                </>
            )}
            <div className="sm:col-span-2">
                {/* A refused rule of the whole event (club not verified, under review…): no single field. */}
                <FieldError message={errors.trial_day} />
                {event && registered > 0 && <p className="text-mute mb-1 text-[13px]">{t('trial_days.edit.players_told')}</p>}
                <div className="flex flex-wrap items-center gap-x-3 gap-y-1">
                    <button type="submit" disabled={form.processing} className={cn(btnPitch, 'mt-1')}>
                        {t(event ? 'trial_days.edit.save' : 'trial_days.form.publish')}
                    </button>
                    {/* B264: the card's Edit / Close button is gone once the event can't be edited: close the form here. */}
                    {event && !event.editable && (
                        <button type="button" onClick={onDone} className={cn(btnGhost, 'mt-1')}>
                            {t('trial_days.edit.close')}
                        </button>
                    )}
                </div>
            </div>
        </form>
    );
}
