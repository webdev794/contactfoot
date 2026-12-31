import { duration } from '@/components/media/media-controls';
import { SaverVideo } from '@/components/media/saver-video';
import { DirectoryDialog } from '@/components/network/directory';
import { btnGhost, btnPitch, btnSun } from '@/components/opportunities/offer-card';
import { FieldError, inputClass } from '@/components/passport/fields';
import { openAuthDialog } from '@/components/site/account-menu';
import { MessageButton } from '@/components/site/message-button';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { ageRangeVariant } from '@/lib/age-range';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { pagePath } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Head, Link, router, useForm } from '@inertiajs/react';
import { Check, Play, Upload } from 'lucide-react';
import { FormEvent, useEffect, useMemo, useRef, useState } from 'react';

type Mode = 'guest' | 'player' | 'club' | 'other';
type SubmissionStatus = 'draft' | 'sent' | 'seen' | 'shortlisted' | 'declined';
/** hidden: while Contactfoot checks a report; removed: by Contactfoot (decisions.md 2026-12-31). */
type TrialStatus = 'published' | 'closed' | 'hidden' | 'removed';

interface DrillVideo {
    id: number;
    title: string | null;
    url: string | null;
    /** Data saver: the lowest quality and the file size (VideoStorage::playback). */
    low_url: string | null;
    size: number | null;
}

interface Trial {
    id: number;
    club: string | null;
    title: string;
    position: string | null;
    country: string;
    age_min: number | null;
    age_max: number | null;
    deadline: string | null;
    drills: string[];
    status: TrialStatus;
    open: boolean;
    // players
    block?: string | null;
    submission?: { id: number; status: SubmissionStatus; sent_at: string | null; videos: Record<string, DrillVideo | null> } | null;
    // clubs
    sent_count?: number;
    new_count?: number;
    club_verified?: boolean;
    /** B117: hidden after an "asks for money" report: no messages to the players through it. */
    messaging_blocked?: boolean;
}

/** A trial a child sent, as their parent or guardian sees it (read only: no video links). */
interface WardTrial extends Omit<Trial, 'submission' | 'block'> {
    submission: { status: SubmissionStatus; sent_at: string | null; videos: Record<string, boolean> };
}

/** What the report dialog names. */
type Reportable = Pick<Trial, 'id' | 'club' | 'title'>;

interface ReviewRow {
    id: number;
    status: SubmissionStatus;
    sent_at: string | null;
    player: { name: string | null; age: number | null; position: string | null; country: string | null };
    videos: { drill: string; title: string | null; url: string | null; low_url: string | null; size: number | null; missing: boolean }[];
}

interface Props {
    stats: { open_offers: number; countries_covered: number; new_today: number };
    mode: Mode;
    role: string | null;
    trials: Trial[];
    selectedId: number | null;
    review: { allowed: boolean; submissions: ReviewRow[] } | null;
    /** A parent or guardian whose link counts: the trials each child sent. */
    wardTrials?: { ward: { id: number; name: string }; trials: WardTrial[] }[];
    myVideos: { id: number; title: string | null; seconds: number | null; date: string | null }[];
    upload: { available: boolean; maxBytes: number; maxMb: number; accept: string; full: boolean } | null;
    clubs: { id: number; name: string; country: string; verified: boolean }[];
    options: {
        drills: string[];
        positions: string[];
        minDrills: number;
        maxDrills: number;
        today: string;
        maxDeadline: string;
        reportTypes: string[];
    };
}

const panel = 'rounded-[14px] border border-line bg-surface p-[18px]';
const tag = 'inline-flex items-center rounded-full bg-mint px-2.5 py-0.5 text-[13px] font-semibold text-pitch';
const soon = 'rounded-full bg-sun px-2 py-0.5 text-[12px] font-semibold text-[#3a2a00]';
const fieldLabel = 'flex flex-col gap-1 text-sm font-semibold';
const linkBtn = 'hit-area text-pitch-2 dark:text-sun min-h-11 text-sm font-semibold underline underline-offset-2';

function useDate() {
    const { intl } = useLocale();
    return useMemo(() => {
        const f = new Intl.DateTimeFormat(intl, { day: 'numeric', month: 'short', year: 'numeric' });
        return (d: string | null | undefined) => (d ? f.format(new Date(`${d}T12:00:00`)) : '');
    }, [intl]);
}

export default function VirtualTrials(props: Props) {
    const { stats, mode, trials } = props;
    const t = useT();
    const { number } = useLocale();
    const [selectedId, setSelectedId] = useState<number | null>(props.selectedId);
    const [creating, setCreating] = useState(false);
    const [reporting, setReporting] = useState<Reportable | null>(null);
    useEffect(() => setSelectedId(props.selectedId), [props.selectedId]);
    const selected = trials.find((x) => x.id === selectedId) ?? trials[0] ?? null;

    // Clubs: the review list of a trial comes from the server (?trial=<id>).
    const select = (id: number) => {
        setSelectedId(id);
        if (mode === 'club') router.get(pagePath('virtual_trials'), { trial: id }, { preserveScroll: true, preserveState: true, replace: true });
    };

    return (
        <SiteLayout
            hero={
                <SiteHero
                    title={t('pages.virtual_trials.title')}
                    subtitle={t('virtual_trials.subtitle')}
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
            <Head title={t('nav.virtual_trials')} />
            <Notice mode={mode} role={props.role} />

            {mode === 'club' && (
                <div className="mb-4 flex flex-wrap items-center justify-between gap-3">
                    <h2 className="text-[26px]">{t('virtual_trials.club.title')}</h2>
                    <button type="button" onClick={() => setCreating((v) => !v)} className={creating ? btnGhost : btnPitch} aria-expanded={creating}>
                        {creating ? t('virtual_trials.cancel') : t('virtual_trials.club.new')}
                    </button>
                </div>
            )}
            {mode === 'club' && creating && <CreateTrial clubs={props.clubs} options={props.options} onDone={() => setCreating(false)} />}

            {trials.length === 0 ? (
                <section className={cn(panel, 'text-mute text-center')}>
                    <p>{t(mode === 'club' ? 'virtual_trials.club.empty' : 'virtual_trials.empty')}</p>
                </section>
            ) : (
                <>
                    <div className="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
                        {trials.map((tr) => (
                            <TrialCard key={tr.id} trial={tr} mode={mode} active={tr.id === selected?.id} onSelect={() => select(tr.id)} />
                        ))}
                    </div>
                    {selected && <TrialDetail key={selected.id} trial={selected} {...props} onReport={setReporting} />}
                </>
            )}

            {(props.wardTrials ?? []).map(({ ward, trials: wardTrials }) => (
                <section key={ward.id} className="mt-6" aria-labelledby={`vt-ward-${ward.id}`}>
                    <h2 id={`vt-ward-${ward.id}`} className="text-[26px] break-words">
                        {t('virtual_trials.ward.title', { name: ward.name })}
                    </h2>
                    <p className="text-mute text-sm">{t('virtual_trials.ward.note', { name: ward.name })}</p>
                    <ul className="mt-2 flex flex-col gap-3">
                        {wardTrials.map((tr) => (
                            <WardTrialItem key={tr.id} trial={tr} onReport={setReporting} />
                        ))}
                    </ul>
                </section>
            ))}

            <p className="text-mute mt-4 text-[13px]">
                {t('virtual_trials.note')} <span className={soon}>{t('coming_soon.badge')}</span> {t('virtual_trials.ai_soon')}
            </p>

            <ReportDialog trial={reporting} reportTypes={props.options.reportTypes} onClose={() => setReporting(null)} />
        </SiteLayout>
    );
}

/** Guests: sign in. Coaches and other roles: a message. Players and clubs: nothing. */
function Notice({ mode, role }: { mode: Mode; role: string | null }) {
    const t = useT();
    if (mode === 'player' || mode === 'club') return null;
    return (
        <section className={cn(panel, 'mb-4 flex flex-wrap items-center justify-between gap-3')}>
            <p className="text-mute max-w-[70ch]">
                {mode === 'guest' ? t('virtual_trials.guest') : t('virtual_trials.other_role', { role: role ? t(`roles.${role}`) : '' })}
            </p>
            {mode === 'guest' ? (
                <button type="button" onClick={() => openAuthDialog('signin')} className={btnPitch}>
                    {t('opportunities.card.sign_in')}
                </button>
            ) : (
                <Link href={pagePath('opportunities')} className={btnGhost}>
                    {t('nav.opportunities')}
                </Link>
            )}
        </section>
    );
}

function statusKey(tr: Trial, mode: Mode): string | null {
    if (mode === 'club') {
        if (tr.status === 'hidden' || tr.status === 'removed') return `virtual_trials.moderation.${tr.status}_tag`;
        return tr.status === 'closed' || !tr.open ? 'virtual_trials.closed' : null;
    }
    const s = tr.submission?.status;
    if (s && s !== 'draft') return `virtual_trials.status.${s}`;
    return tr.open ? null : 'virtual_trials.closed';
}

function TrialCard({ trial: tr, mode, active, onSelect }: { trial: Trial; mode: Mode; active: boolean; onSelect: () => void }) {
    const t = useT();
    const date = useDate();
    const labels = useLabels();
    const total = tr.drills.length;
    const done = Object.values(tr.submission?.videos ?? {}).filter(Boolean).length;
    const status = statusKey(tr, mode);

    return (
        <button
            type="button"
            onClick={onSelect}
            aria-pressed={active}
            className={cn(
                'flex min-h-[150px] flex-col gap-1 rounded-[14px] border-2 p-4 text-start transition-colors',
                active ? 'border-pitch bg-mint/60' : 'border-line bg-surface hover:border-pitch-2',
            )}
        >
            <b className="text-[17px]">{tr.club}</b>
            <span dir="auto">{tr.title}</span>
            <span className="text-mute text-sm">
                {labels.country(tr.country)} · {t('virtual_trials.by', { date: date(tr.deadline) })}
            </span>
            {mode === 'club' ? (
                <span className="mt-auto flex flex-wrap gap-1.5 pt-2 text-sm">
                    <span className={tag}>{t('virtual_trials.club.received', { count: tr.sent_count ?? 0 })}</span>
                    {(tr.new_count ?? 0) > 0 && (
                        <span className={cn(tag, 'bg-sun text-[#3a2a00]')}>{t('virtual_trials.club.new_count', { count: tr.new_count ?? 0 })}</span>
                    )}
                    {status && <span className={cn(tag, 'bg-line text-ink')}>{t(status)}</span>}
                </span>
            ) : (
                <>
                    {mode === 'player' && (
                        <span className="bg-line mt-auto h-2 overflow-hidden rounded-full" aria-hidden>
                            <span className="bg-pitch block h-full" style={{ width: `${total ? (done / total) * 100 : 0}%` }} />
                        </span>
                    )}
                    <span className={cn('text-mute text-sm', mode !== 'player' && 'mt-auto')}>
                        {status ? t(status) : t('virtual_trials.drills_done_count', { done, count: total })}
                    </span>
                </>
            )}
        </button>
    );
}

/** Hidden while Contactfoot checks a report, or removed by Contactfoot: said on the trial (players, clubs, guardians). */
function ModerationNote({ status }: { status: TrialStatus }) {
    const t = useT();
    if (status !== 'hidden' && status !== 'removed') return null;
    return (
        <p role="note" className="bg-sun/40 mt-3 rounded-[10px] p-3 text-sm">
            {t(`virtual_trials.moderation.${status}`)}
        </p>
    );
}

/** The Report link: signed-in members other than the club, on a trial still on the list or one they (or their child) sent. */
function ReportButton({ onClick }: { onClick: () => void }) {
    const t = useT();
    return (
        <button type="button" onClick={onClick} className="text-mute hit-area min-h-10 text-sm underline underline-offset-2">
            {t('opportunities.report.button')}
        </button>
    );
}

function TrialDetail(props: Props & { trial: Trial; onReport: (trial: Reportable) => void }) {
    const { trial: tr, mode } = props;
    const t = useT();
    const date = useDate();
    const labels = useLabels();
    const [error, setError] = useState<string | undefined>();
    const [busy, setBusy] = useState(false);
    const sub = tr.submission ?? null;
    const draft = mode === 'player' && tr.open && !tr.block && (!sub || sub.status === 'draft');
    const done = tr.drills.filter((d) => sub?.videos[d]).length;
    const all = done === tr.drills.length;

    const ageVariant = ageRangeVariant(tr.age_min, tr.age_max);
    const ageText = ageVariant
        ? t({ between: 'virtual_trials.ages', from: 'opportunities.ages_from', to: 'opportunities.ages_to' }[ageVariant], {
              min: tr.age_min ?? '',
              max: tr.age_max ?? '',
          })
        : null;
    const meta = [
        tr.position ? labels.position(tr.position) : t('virtual_trials.any_position'),
        ageText,
        labels.country(tr.country),
        t('virtual_trials.by', { date: date(tr.deadline) }),
    ].filter(Boolean);

    const send = () => {
        setError(undefined);
        setBusy(true);
        router.post(
            route('virtual_trials.send', tr.id),
            {},
            {
                preserveScroll: true,
                onError: (e) => setError(e.trial ?? Object.values(e)[0]),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <section className={cn(panel, 'mt-4')}>
            <h2 className="text-[clamp(22px,2.6vw,26px)]" dir="auto">
                {tr.club} · {tr.title}
            </h2>
            <p className="text-mute mt-1 text-sm">{meta.join(' · ')}</p>

            <ModerationNote status={tr.status} />
            {mode === 'player' && tr.block && (!sub || sub.status === 'draft') && <BlockNote reason={tr.block} trial={tr} />}

            <ol className="mt-3 flex flex-col gap-2">
                {tr.drills.map((d, i) => (
                    <DrillRow
                        key={d}
                        trialId={tr.id}
                        index={i + 1}
                        drill={d}
                        video={sub?.videos[d] ?? null}
                        editable={draft}
                        sent={!!sub && sub.status !== 'draft'}
                        myVideos={props.myVideos}
                        upload={props.upload}
                        onError={setError}
                    />
                ))}
            </ol>

            {/* The age refusal is already explained by the block note after the reload (Q16). */}
            <FieldError message={error === 'virtual_trials.errors.age_out_of_range' && tr.block === 'age_out_of_range' ? undefined : error} />

            {mode === 'player' &&
                (sub && sub.status !== 'draft' ? (
                    <p role="status" className="bg-mint text-pitch mt-3 rounded-[10px] p-3 font-semibold">
                        {t('virtual_trials.sent_on', { club: tr.club ?? '', date: date(sub.sent_at) })}{' '}
                        {t(`virtual_trials.status_note.${sub.status}`)}{' '}
                        <MessageButton url={route('messages.trial', sub.id)} label={t('messages.start.club')} />
                    </p>
                ) : (
                    draft && (
                        <button type="button" onClick={send} disabled={!all || busy} className={cn(btnSun, 'mt-3')}>
                            {all
                                ? t('virtual_trials.send', { club: tr.club ?? '' })
                                : t('virtual_trials.upload_all_count', { count: tr.drills.length })}
                        </button>
                    )
                ))}

            {mode === 'club' && <ClubTools trial={tr} review={props.review} />}
            {(mode === 'player' || mode === 'other') &&
                (tr.open || (!!sub && sub.status !== 'draft' && tr.status !== 'hidden' && tr.status !== 'removed')) && (
                    <div className="mt-2 flex justify-end">
                        <ReportButton onClick={() => props.onReport(tr)} />
                    </div>
                )}
        </section>
    );
}

/** A trial the child sent, for their parent or guardian: what the club asked, when it was sent and the club's decision. */
function WardTrialItem({ trial: tr, onReport }: { trial: WardTrial; onReport: (trial: Reportable) => void }) {
    const t = useT();
    const date = useDate();
    const labels = useLabels();
    const sub = tr.submission;
    const meta = [
        tr.position ? labels.position(tr.position) : t('virtual_trials.any_position'),
        labels.country(tr.country),
        t('virtual_trials.by', { date: date(tr.deadline) }),
    ];

    return (
        <li className={panel}>
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div className="min-w-0">
                    <h3 className="text-[19px] leading-tight break-words" dir="auto">
                        {tr.club} · {tr.title}
                    </h3>
                    <p className="text-mute mt-1 text-sm">{meta.join(' · ')}</p>
                </div>
                <span className={tag}>{t(`virtual_trials.status.${sub.status}`)}</span>
            </div>
            <p className="mt-2 text-sm">{t('virtual_trials.sent_on', { club: tr.club ?? '', date: date(sub.sent_at) })}</p>
            <ModerationNote status={tr.status} />
            <ul className="mt-2 flex flex-wrap gap-2 text-sm">
                {tr.drills.map((d) => (
                    <li key={d} className="border-line inline-flex items-center gap-1.5 rounded-full border px-3 py-1">
                        {sub.videos[d] ? <Check className="text-pitch-2 size-3.5" aria-hidden /> : null}
                        {t(`drills.${d}.name`)}
                        {!sub.videos[d] && <span className="text-mute italic"> ({t('virtual_trials.club.deleted')})</span>}
                    </li>
                ))}
            </ul>
            {tr.status !== 'hidden' && tr.status !== 'removed' && (
                <div className="mt-1 flex justify-end">
                    <ReportButton onClick={() => onReport(tr)} />
                </div>
            )}
        </li>
    );
}

function ReportDialog({ trial, reportTypes, onClose }: { trial: Reportable | null; reportTypes: string[]; onClose: () => void }) {
    const t = useT();
    return (
        <DirectoryDialog open={trial !== null} onClose={onClose} title={t('virtual_trials.report.title')}>
            {trial && <ReportForm key={trial.id} trial={trial} reportTypes={reportTypes} onClose={onClose} />}
        </DirectoryDialog>
    );
}

function ReportForm({ trial, reportTypes, onClose }: { trial: Reportable; reportTypes: string[]; onClose: () => void }) {
    const t = useT();
    const [sent, setSent] = useState(false);
    const form = useForm({ type: '', anonymous: false as boolean, description: '' });
    const errors = form.errors as Record<string, string | undefined>;
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('virtual_trials.report', trial.id), { preserveScroll: true, onSuccess: () => setSent(true) });
    };

    if (sent) {
        return (
            <>
                <p className="mt-4" role="status">
                    {t('virtual_trials.report.thanks')}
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
                {trial.title} · {trial.club}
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
                    message={errors.report === 'not_available' ? 'virtual_trials.report.not_available' : `opportunities.report.${errors.report}`}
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

function BlockNote({ reason, trial }: { reason: string; trial: Trial }) {
    const t = useT();
    const toPassport = reason === 'date_of_birth_required' || reason === 'guardian_required';
    // Outside the trial's age range (Q16): "This trial is for players aged 18–23".
    const variant = reason === 'age_out_of_range' ? ageRangeVariant(trial.age_min, trial.age_max) : null;
    return (
        <p role="note" className="bg-sun/40 mt-3 rounded-[10px] p-3 text-sm">
            {variant
                ? t(`virtual_trials.errors.age_${variant}`, { min: trial.age_min ?? '', max: trial.age_max ?? '' })
                : t(`virtual_trials.errors.${reason}`)}{' '}
            {toPassport && (
                <Link href={`${pagePath('passport')}${reason === 'date_of_birth_required' ? '?edit=1' : '?guardian=1'}`} className={linkBtn}>
                    {t('nav.passport')}
                </Link>
            )}
        </p>
    );
}

function DrillRow({
    trialId,
    index,
    drill,
    video,
    editable,
    sent,
    myVideos,
    upload,
    onError,
}: {
    trialId: number;
    index: number;
    drill: string;
    video: DrillVideo | null;
    editable: boolean;
    sent: boolean;
    myVideos: Props['myVideos'];
    upload: Props['upload'];
    onError: (e: string | undefined) => void;
}) {
    const t = useT();
    const [choosing, setChoosing] = useState(false);
    const [watching, setWatching] = useState(false);

    const remove = () => {
        onError(undefined);
        router.delete(route('virtual_trials.detach', [trialId, drill]), {
            preserveScroll: true,
            onError: (e) => onError(e.trial ?? Object.values(e)[0]),
        });
    };

    return (
        <li className="border-line rounded-[12px] border px-3 py-2.5">
            <div className="grid grid-cols-[40px_minmax(0,1fr)] items-center gap-3 sm:grid-cols-[40px_minmax(0,1fr)_auto]">
                <span className={cn('grid size-9 place-items-center rounded-full font-bold text-white', video ? 'bg-pitch-2' : 'bg-pitch')}>
                    {video ? <Check className="size-4" aria-label={t('virtual_trials.video_added')} /> : index}
                </span>
                <div>
                    <b>{t(`drills.${drill}.name`)}</b>
                    <div className="text-mute text-sm">{t(`drills.${drill}.hint`)}</div>
                    {sent && !video && <div className="text-mute mt-1 text-sm italic">{t('virtual_trials.club.deleted')}</div>}
                    {video && (
                        <div className="mt-1 flex flex-wrap items-center gap-x-3 text-sm">
                            <span dir="auto" className="font-semibold">
                                {video.title || t('virtual_trials.untitled')}
                            </span>
                            {video.url && (
                                <button type="button" onClick={() => setWatching((v) => !v)} className={linkBtn} aria-expanded={watching}>
                                    <Play className="me-1 inline size-3.5" aria-hidden />
                                    {t('virtual_trials.watch')}
                                </button>
                            )}
                        </div>
                    )}
                </div>
                <div className="col-span-2 flex flex-wrap gap-2 sm:col-span-1 sm:justify-end">
                    {editable && !choosing && (
                        <>
                            <button type="button" onClick={() => setChoosing(true)} className={btnGhost}>
                                {video ? t('virtual_trials.change') : t('virtual_trials.upload_video')}
                            </button>
                            {video && (
                                <button type="button" onClick={remove} className={btnGhost}>
                                    {t('virtual_trials.remove')}
                                </button>
                            )}
                        </>
                    )}
                    {sent && video && <span className={tag}>{t('virtual_trials.video_sent')}</span>}
                </div>
            </div>
            {watching && video?.url && (
                <SaverVideo video={video} label={video.title ?? undefined} className="mt-2 aspect-video w-full max-w-xl rounded-[10px]" />
            )}
            {editable && choosing && (
                <ChooseVideo trialId={trialId} drill={drill} myVideos={myVideos} upload={upload} onDone={() => setChoosing(false)} />
            )}
        </li>
    );
}

/** One of the player's Video studio videos, or a new upload (added to Video studio too, visible to verified clubs only). */
function ChooseVideo({
    trialId,
    drill,
    myVideos,
    upload,
    onDone,
}: {
    trialId: number;
    drill: string;
    myVideos: Props['myVideos'];
    upload: Props['upload'];
    onDone: () => void;
}) {
    const t = useT();
    const date = useDate();
    const { number, percent } = useLocale();
    const input = useRef<HTMLInputElement>(null);
    const [clientError, setClientError] = useState<string | undefined>();
    const pick = useForm<{ media_id: string }>({ media_id: myVideos[0] ? String(myVideos[0].id) : '' });
    const send = useForm<{ video: File | null; title: string; category: string; visibility: string; seconds: number | null }>({
        video: null,
        title: '',
        category: 'skills',
        visibility: 'verified_clubs',
        seconds: null,
    });
    const errors = { ...pick.errors, ...send.errors } as Record<string, string | undefined>;
    const url = route('virtual_trials.attach', [trialId, drill]);
    const canUpload = !!upload?.available && !upload.full;

    const choose = (e: FormEvent) => {
        e.preventDefault();
        pick.post(url, { preserveScroll: true, onSuccess: onDone });
    };

    const file = (f: File | undefined) => {
        setClientError(undefined);
        if (!f || !upload) return;
        if (f.type && !upload.accept.split(',').includes(f.type)) return setClientError('video_studio.errors.format');
        if (f.size > upload.maxBytes) return setClientError('video_studio.errors.too_big');
        send.transform((d) => ({ ...d, video: f, title: t(`drills.${drill}.name`) }));
        send.post(url, {
            forceFormData: true,
            preserveScroll: true,
            onSuccess: onDone,
            onError: (errs) => {
                if (Object.keys(errs).length === 0) setClientError('video_studio.errors.failed');
            },
        });
    };

    return (
        <div className="bg-mint/40 mt-2 grid gap-3 rounded-[10px] p-3 sm:grid-cols-2">
            <form onSubmit={choose} noValidate className="flex flex-col gap-2">
                <label className={fieldLabel}>
                    {t('virtual_trials.choose.mine')}
                    <select
                        value={pick.data.media_id}
                        onChange={(e) => pick.setData('media_id', e.target.value)}
                        className={inputClass}
                        disabled={myVideos.length === 0}
                    >
                        {myVideos.length === 0 && <option value="">{t('virtual_trials.choose.none')}</option>}
                        {myVideos.map((v) => (
                            <option key={v.id} value={v.id}>
                                {(v.title || t('virtual_trials.untitled')) +
                                    (v.seconds ? ` · ${duration(v.seconds)}` : '') +
                                    (v.date ? ` · ${date(v.date)}` : '')}
                            </option>
                        ))}
                    </select>
                </label>
                <button type="submit" disabled={!pick.data.media_id || pick.processing} className={btnPitch}>
                    {t('virtual_trials.choose.use')}
                </button>
            </form>
            <div className="flex flex-col gap-2">
                <span className="text-sm font-semibold">{t('virtual_trials.choose.new')}</span>
                <input
                    ref={input}
                    id={`drill-${trialId}-${drill}`}
                    type="file"
                    accept={`${upload?.accept ?? ''},.mp4,.mov,.webm`}
                    disabled={!canUpload || send.processing}
                    onChange={(e) => file(e.target.files?.[0])}
                    className="sr-only"
                />
                <label
                    htmlFor={`drill-${trialId}-${drill}`}
                    aria-disabled={!canUpload}
                    className={cn(btnGhost, 'cursor-pointer gap-2', (!canUpload || send.processing) && 'pointer-events-none opacity-60')}
                >
                    <Upload className="size-4" aria-hidden />
                    {t('video_studio.upload.choose')}
                </label>
                <span className="text-mute text-[13px]">
                    {upload && !upload.available
                        ? t('video_studio.upload.unavailable')
                        : upload?.full
                          ? t('virtual_trials.choose.full')
                          : t('virtual_trials.choose.new_hint', { mb: number(upload?.maxMb ?? 0) })}
                </span>
                {send.progress && (
                    <p className="text-mute text-sm" role="status">
                        {t('video_studio.upload.progress', { percent: percent(send.progress.percentage ?? 0) })}
                    </p>
                )}
            </div>
            <div className="sm:col-span-2">
                <FieldError message={clientError ?? errors.trial ?? errors.media_id ?? errors.video ?? errors.visibility} />
                <button type="button" onClick={onDone} className={cn(linkBtn, 'mt-1')}>
                    {t('virtual_trials.cancel')}
                </button>
            </div>
        </div>
    );
}

// ---- Clubs ---------------------------------------------------------------

function ClubTools({ trial: tr, review }: { trial: Trial; review: Props['review'] }) {
    const t = useT();
    const [error, setError] = useState<string | undefined>();
    const close = () => {
        if (!window.confirm(t('virtual_trials.club.close_confirm'))) return;
        setError(undefined);
        // Hidden or removed by Contactfoot meanwhile: refused (virtual_trials.errors.not_published).
        router.post(route('virtual_trials.close', tr.id), {}, { preserveScroll: true, onError: (e) => setError(e.trial ?? Object.values(e)[0]) });
    };

    return (
        <div className="mt-4">
            {!tr.club_verified && <p className="bg-sun/40 rounded-[10px] p-3 text-sm">{t('virtual_trials.errors.club_not_verified')}</p>}
            {tr.messaging_blocked && <p className="bg-sun/40 mt-2 rounded-[10px] p-3 text-sm">{t('messages.errors.under_review')}</p>}
            {tr.status === 'published' && (
                <button type="button" onClick={close} className={btnGhost}>
                    {t('virtual_trials.club.close')}
                </button>
            )}
            <FieldError message={error} />
            <h3 className="border-line mt-4 border-b pb-2 text-[22px]">
                {t('virtual_trials.club.submissions', { count: review?.submissions.length ?? 0 })}
            </h3>
            {review && review.allowed && review.submissions.length === 0 && (
                <p className="text-mute mt-2 text-sm">{t('virtual_trials.club.no_submissions')}</p>
            )}
            <ul className="mt-2 flex flex-col gap-3">
                {review?.submissions.map((s) => <ReviewItem key={s.id} row={s} messaging={!tr.messaging_blocked} />)}
            </ul>
            <p className="text-mute mt-3 text-[13px]">{t('virtual_trials.club.privacy')}</p>
        </div>
    );
}

function ReviewItem({ row, messaging }: { row: ReviewRow; messaging: boolean }) {
    const t = useT();
    const date = useDate();
    const labels = useLabels();
    const [watching, setWatching] = useState<string | null>(null);
    const playing = row.videos.find((v) => v.drill === watching);
    const setStatus = (status: string) => router.patch(route('virtual_trials.review', row.id), { status }, { preserveScroll: true });
    const p = row.player;

    return (
        <li className="border-line rounded-[12px] border p-3">
            <div className="flex flex-wrap items-start justify-between gap-2">
                <div>
                    <b dir="auto">{p.name}</b>
                    <p className="text-mute text-sm">
                        {[
                            p.age !== null ? t('virtual_trials.club.age_count', { count: p.age }) : null,
                            labels.position(p.position),
                            labels.country(p.country),
                            t('virtual_trials.club.sent', { date: date(row.sent_at) }),
                        ]
                            .filter(Boolean)
                            .join(' · ')}
                    </p>
                </div>
                <label className="flex items-center gap-2 text-sm font-semibold">
                    {t('virtual_trials.club.decision')}
                    <select
                        value={row.status === 'sent' ? '' : row.status}
                        onChange={(e) => setStatus(e.target.value)}
                        className={cn(inputClass, 'w-auto')}
                    >
                        {row.status === 'sent' && <option value="">{t('virtual_trials.status.sent')}</option>}
                        {['seen', 'shortlisted', 'declined'].map((s) => (
                            <option key={s} value={s}>
                                {t(`virtual_trials.status.${s}`)}
                            </option>
                        ))}
                    </select>
                </label>
            </div>
            {messaging && <MessageButton url={route('messages.trial', row.id)} label={t('messages.start.player', { name: p.name ?? '' })} />}
            <div className="mt-2 flex flex-wrap gap-2">
                {row.videos.map((v) => (
                    <button
                        key={v.drill}
                        type="button"
                        disabled={!v.url}
                        onClick={() => setWatching(watching === v.drill ? null : v.drill)}
                        aria-pressed={watching === v.drill}
                        className={cn(btnGhost, 'min-h-11 gap-1.5 rounded-full px-3 text-sm', watching === v.drill && 'border-pitch bg-mint')}
                    >
                        <Play className="size-3.5" aria-hidden />
                        {t(`drills.${v.drill}.name`)}
                        {v.missing ? ` (${t('virtual_trials.club.deleted')})` : !v.url ? ` (${t('virtual_trials.club.not_here')})` : ''}
                    </button>
                ))}
            </div>
            {playing?.url && (
                <SaverVideo
                    key={playing.drill}
                    video={playing}
                    label={t(`drills.${playing.drill}.name`)}
                    className="mt-2 aspect-video w-full max-w-xl rounded-[10px]"
                />
            )}
        </li>
    );
}

function CreateTrial({ clubs, options, onDone }: { clubs: Props['clubs']; options: Props['options']; onDone: () => void }) {
    const t = useT();
    const labels = useLabels();
    const verified = clubs.filter((c) => c.verified);
    const first = verified[0] ?? clubs[0];
    const form = useForm({
        club_id: first ? String(first.id) : '',
        title: '',
        position: '',
        country: first?.country ?? '',
        age_min: '',
        age_max: '',
        deadline: '',
        drills: [] as string[],
        free_trial_declared: false as boolean,
    });
    const errors = form.errors as Record<string, string | undefined>;
    const drillError = Object.entries(errors).find(([k]) => k.startsWith('drills'))?.[1];
    const countries = useMemo(
        () => [...new Set([...clubs.map((c) => c.country)])].map((c) => ({ code: c, name: labels.country(c) })),
        [clubs, labels],
    );

    const toggle = (d: string) =>
        form.setData(
            'drills',
            form.data.drills.includes(d)
                ? form.data.drills.filter((x) => x !== d)
                : form.data.drills.length < options.maxDrills
                  ? [...form.data.drills, d]
                  : form.data.drills,
        );

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({
            ...d,
            position: d.position || null,
            age_min: d.age_min === '' ? null : Number(d.age_min),
            age_max: d.age_max === '' ? null : Number(d.age_max),
        }));
        form.post(route('virtual_trials.store'), { preserveScroll: true, onSuccess: onDone });
    };

    if (clubs.length === 0) return <p className={cn(panel, 'text-mute mb-4')}>{t('virtual_trials.club.no_club')}</p>;
    if (verified.length === 0) return <p className={cn(panel, 'mb-4')}>{t('virtual_trials.errors.club_not_verified')}</p>;

    return (
        <form onSubmit={submit} noValidate className={cn(panel, 'mb-4 grid gap-3 sm:grid-cols-2')}>
            <h3 className="text-[22px] sm:col-span-2">{t('virtual_trials.club.new')}</h3>
            {verified.length > 1 && (
                <label className={fieldLabel}>
                    {t('virtual_trials.form.club')}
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
                {t('virtual_trials.form.title')}
                <input
                    value={form.data.title}
                    onChange={(e) => form.setData('title', e.target.value)}
                    maxLength={120}
                    className={inputClass}
                    placeholder={t('virtual_trials.form.title_example')}
                />
                <FieldError message={errors.title} />
            </label>
            <label className={fieldLabel}>
                {t('virtual_trials.form.position')}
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
            <label className={fieldLabel}>
                {t('virtual_trials.form.country')}
                <select value={form.data.country} onChange={(e) => form.setData('country', e.target.value)} className={inputClass}>
                    {countries.map((c) => (
                        <option key={c.code} value={c.code}>
                            {c.name}
                        </option>
                    ))}
                </select>
                <FieldError message={errors.country} />
            </label>
            <div className="grid grid-cols-2 gap-3">
                <label className={fieldLabel}>
                    {t('virtual_trials.form.age_min')}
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
                    {t('virtual_trials.form.age_max')}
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
            <label className={fieldLabel}>
                {t('virtual_trials.form.deadline')}
                <input
                    type="date"
                    min={options.today}
                    max={options.maxDeadline}
                    value={form.data.deadline}
                    onChange={(e) => form.setData('deadline', e.target.value)}
                    className={inputClass}
                />
                <FieldError message={errors.deadline} />
            </label>
            <fieldset className="sm:col-span-2">
                <legend className="text-sm font-semibold">
                    {t('virtual_trials.form.drills', { min: options.minDrills, max: options.maxDrills })}
                </legend>
                <div className="mt-1 grid gap-2 sm:grid-cols-2">
                    {options.drills.map((d) => {
                        const n = form.data.drills.indexOf(d);
                        return (
                            <label
                                key={d}
                                className={cn(
                                    'border-line flex cursor-pointer items-start gap-2 rounded-[10px] border p-2.5',
                                    n >= 0 && 'border-pitch bg-mint/50',
                                )}
                            >
                                <input type="checkbox" checked={n >= 0} onChange={() => toggle(d)} className="mt-1 size-4" />
                                <span>
                                    <b>
                                        {n >= 0 ? `${n + 1}. ` : ''}
                                        {t(`drills.${d}.name`)}
                                    </b>
                                    <span className="text-mute block text-sm">{t(`drills.${d}.hint`)}</span>
                                </span>
                            </label>
                        );
                    })}
                </div>
                <FieldError message={drillError} />
            </fieldset>
            {/* B317: the declaration's error right after its box, so the box gets aria-invalid / aria-describedby. */}
            <div className="sm:col-span-2">
                <label className="flex items-start gap-2 text-sm">
                    <input
                        type="checkbox"
                        checked={form.data.free_trial_declared}
                        onChange={(e) => form.setData('free_trial_declared', e.target.checked)}
                        className="mt-1 size-4"
                    />
                    <span>{t('virtual_trials.form.free')}</span>
                </label>
                <FieldError message={errors.free_trial_declared} />
            </div>
            <div className="sm:col-span-2">
                {/* A refused rule of the whole trial (club not verified…): no single field. */}
                <FieldError message={errors.trial} />
                <button type="submit" disabled={form.processing} className={cn(btnPitch, 'mt-1')}>
                    {t('virtual_trials.form.publish')}
                </button>
            </div>
        </form>
    );
}
