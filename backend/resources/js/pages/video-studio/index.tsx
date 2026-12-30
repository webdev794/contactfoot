import { DeleteMediaButton, duration, linkBtn, PublicBlockNote, VisibilitySelect, type PublicBlock } from '@/components/media/media-controls';
import { SaverVideo } from '@/components/media/saver-video';
import { btnGhost, btnPitch, btnSun } from '@/components/opportunities/offer-card';
import { FieldError, inputClass } from '@/components/passport/fields';
import { openAuthDialog } from '@/components/site/account-menu';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { useLocale, useT } from '@/lib/i18n';
import { pagePath } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Head, Link, useForm } from '@inertiajs/react';
import { Upload, Video as VideoIcon } from 'lucide-react';
import { FormEvent, useEffect, useMemo, useRef, useState } from 'react';

type Mode = 'guest' | 'owner' | 'other';

interface StudioVideo {
    id: number;
    title: string | null;
    category: string | null;
    visibility: string;
    /** Really public (marked public AND the owner is a known adult). */
    public: boolean;
    seconds: number | null;
    date: string | null;
    /** Short-lived watch link (null when the video is not on this server). */
    url: string | null;
    /** Data saver: the lowest quality (null while videos have one quality) and the file size (VideoStorage::playback). */
    low_url: string | null;
    size: number | null;
}

interface UploadInfo {
    available: boolean;
    maxBytes: number;
    maxMb: number;
    driverMb: number;
    /** PHP's own upload limit is lower than the site's. */
    phpLower: boolean;
    accept: string;
    maxVideos: number;
}

interface Props {
    stats: { open_offers: number; countries_covered: number; new_today: number };
    mode: Mode;
    role: string | null;
    videos: StudioVideo[];
    publicBlock: PublicBlock;
    upload: UploadInfo;
    options: { categories: string[]; visibilities: string[] };
}

const panel = 'rounded-[14px] border border-line bg-surface p-[18px]';
const tag = 'inline-flex items-center rounded-full bg-mint px-2.5 py-0.5 text-[13px] font-semibold text-pitch';
const soon = 'rounded-full bg-sun px-2 py-0.5 text-[12px] font-semibold text-[#3a2a00]';
const fieldLabel = 'flex flex-col gap-1 text-sm font-semibold';
const TAGS = ['goal', 'assist', 'dribble', 'tackle', 'save', 'shot', 'sprint'];

export default function VideoStudio(props: Props) {
    const { stats, mode } = props;
    const t = useT();
    const { number } = useLocale();

    return (
        <SiteLayout
            hero={
                <SiteHero
                    title={t('pages.video_studio.title')}
                    subtitle={t('pages.video_studio.subtitle')}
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
            <Head title={t('nav.video_studio')} />
            {mode === 'owner' ? <Studio {...props} /> : <NoStudio mode={mode} role={props.role} />}
        </SiteLayout>
    );
}

/** Guests: sign in. Other roles: a message. */
function NoStudio({ mode, role }: { mode: Mode; role: string | null }) {
    const t = useT();
    return (
        <section className={cn(panel, 'mx-auto max-w-2xl px-6 py-10 text-center')}>
            <h2 className="text-[clamp(26px,3vw,34px)]">{t('nav.video_studio')}</h2>
            {mode === 'guest' ? (
                <>
                    <p className="text-mute mx-auto mt-2 max-w-[52ch]">{t('video_studio.guest')}</p>
                    <button type="button" onClick={() => openAuthDialog('signin')} className={cn(btnPitch, 'mt-4')}>
                        {t('opportunities.card.sign_in')}
                    </button>
                </>
            ) : (
                <>
                    <p className="text-mute mx-auto mt-2 max-w-[52ch]">{t('video_studio.other_role', { role: role ? t(`roles.${role}`) : '' })}</p>
                    <Link href={pagePath('home')} className={cn(btnPitch, 'mt-4')}>
                        {t('coming_soon.back')}
                    </Link>
                </>
            )}
        </section>
    );
}

function Studio({ videos, publicBlock, upload, options }: Props) {
    const t = useT();
    const [playingId, setPlayingId] = useState<number | null>(videos[0]?.id ?? null);
    const playing = videos.find((v) => v.id === playingId) ?? videos[0] ?? null;
    const known = useRef(new Set(videos.map((v) => v.id)));

    // A new upload is played at once.
    useEffect(() => {
        const added = videos.find((v) => !known.current.has(v.id));
        known.current = new Set(videos.map((v) => v.id));
        if (added) setPlayingId(added.id);
    }, [videos]);

    return (
        <div className="grid gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,390px)]">
            <section className={panel}>
                <UploadForm upload={upload} options={options} publicBlock={publicBlock} full={videos.length >= upload.maxVideos} />
                <Player video={playing} />
                <p className="text-mute mt-4 text-sm">{t('video_studio.tag.label')}</p>
                <div className="mt-2 flex flex-wrap gap-2">
                    {TAGS.map((k) => (
                        <button key={k} type="button" disabled aria-disabled className={cn(btnGhost, 'min-h-11 rounded-full px-4 opacity-60')}>
                            {t(`video_studio.tags.${k}`)}
                        </button>
                    ))}
                </div>
                <p className="mt-2 text-sm">
                    <span className={soon}>{t('coming_soon.badge')}</span> <span className="text-mute">{t('video_studio.tag.soon')}</span>
                </p>
            </section>

            <aside className="flex flex-col gap-4 self-start">
                <section className={panel}>
                    <div className="border-line flex items-baseline justify-between gap-2 border-b pb-2">
                        <h2 className="text-[24px]">{t('video_studio.videos.title')}</h2>
                        <span className="text-mute text-sm">{t('video_studio.videos.count', { count: videos.length, max: upload.maxVideos })}</span>
                    </div>
                    {videos.length === 0 ? (
                        <p className="text-mute mt-3 text-sm">{t('video_studio.videos.empty')}</p>
                    ) : (
                        <ul>
                            {videos.map((v) => (
                                <VideoRow
                                    key={v.id}
                                    video={v}
                                    playing={playing?.id === v.id}
                                    onPlay={() => setPlayingId(v.id)}
                                    publicBlock={publicBlock}
                                    categories={options.categories}
                                />
                            ))}
                        </ul>
                    )}
                    <PublicBlockNote block={publicBlock} className="mt-3" />
                </section>

                <section className={panel}>
                    <h2 className="border-line border-b pb-2 text-[24px]">{t('video_studio.clips.title')} (0)</h2>
                    <p className="text-mute mt-3 text-sm">{t('video_studio.clips.empty')}</p>
                    <button type="button" disabled aria-disabled className={cn(btnSun, 'mt-3 w-full')}>
                        {t('video_studio.ai_edit')}
                    </button>
                    <p className="mt-3 text-[13px]">
                        <span className={soon}>{t('coming_soon.badge')}</span> <span className="text-mute">{t('video_studio.clips.soon')}</span>
                    </p>
                </section>
            </aside>
        </div>
    );
}

function Player({ video }: { video: StudioVideo | null }) {
    const t = useT();
    const [failed, setFailed] = useState(false);
    useEffect(() => setFailed(false), [video?.id]);

    if (!video?.url) {
        return (
            <div className="mt-4 grid aspect-video place-items-center rounded-[14px] bg-[#2f2f2f] p-6 text-center text-white/80">
                <div>
                    <VideoIcon className="mx-auto size-10" aria-hidden />
                    <p className="mt-2 text-sm">{t(video ? 'video_studio.player.unavailable' : 'video_studio.player.empty')}</p>
                </div>
            </div>
        );
    }

    return (
        <div className="mt-4">
            <SaverVideo
                key={video.id}
                video={video}
                onError={() => setFailed(true)}
                className="aspect-video w-full rounded-[14px]"
                label={video.title ?? t('video_studio.watch')}
            />
            {failed && (
                <p role="alert" className="text-alert mt-2 text-sm">
                    {t('video_studio.player.error')}
                </p>
            )}
        </div>
    );
}

function VideoRow({
    video: v,
    playing,
    onPlay,
    publicBlock,
    categories,
}: {
    video: StudioVideo;
    playing: boolean;
    onPlay: () => void;
    publicBlock: PublicBlock;
    categories: string[];
}) {
    const t = useT();
    const { intl } = useLocale();
    const [editing, setEditing] = useState(false);
    const date = useMemo(
        () => (v.date ? new Intl.DateTimeFormat(intl, { dateStyle: 'medium' }).format(new Date(`${v.date}T12:00:00`)) : ''),
        [v.date, intl],
    );
    const title = v.title || t('video_studio.videos.untitled', { date });

    return (
        <li className={cn('border-line border-b py-3 last:border-b-0', playing && 'bg-mint/40 -mx-2 rounded-lg px-2')}>
            <div className="flex items-start justify-between gap-2">
                <button
                    type="button"
                    onClick={onPlay}
                    className="text-pitch-2 dark:text-sun min-h-11 text-start font-semibold underline underline-offset-2"
                    aria-current={playing}
                >
                    {title}
                </button>
                {v.seconds ? (
                    <span dir="ltr" className="text-mute pt-2 text-sm">
                        {duration(v.seconds)}
                    </span>
                ) : null}
            </div>
            <p className="mt-1 flex flex-wrap gap-1.5">
                {playing && <span className={cn(tag, 'bg-pitch text-white')}>{t('video_studio.videos.playing')}</span>}
                {v.category && <span className={tag}>{t(`media_categories.${v.category}`)}</span>}
                {v.visibility === 'public' && !v.public && (
                    <span className={cn(tag, 'bg-sun text-[#3a2a00]')}>{t('video_studio.videos.not_public')}</span>
                )}
            </p>
            {editing ? (
                <EditVideo video={v} categories={categories} onDone={() => setEditing(false)} />
            ) : (
                <>
                    <VisibilitySelect id={v.id} value={v.visibility} block={publicBlock} className="mt-2" />
                    <p className="mt-1 flex gap-3">
                        <button type="button" onClick={() => setEditing(true)} className={linkBtn}>
                            {t('video_studio.videos.edit')}
                        </button>
                        <DeleteMediaButton id={v.id} kind="video" />
                    </p>
                </>
            )}
        </li>
    );
}

function EditVideo({ video, categories, onDone }: { video: StudioVideo; categories: string[]; onDone: () => void }) {
    const t = useT();
    const form = useForm({ title: video.title ?? '', category: video.category ?? '' });
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({ title: d.title, category: d.category || null }));
        form.patch(route('media.update', video.id), { preserveScroll: true, preserveState: true, onSuccess: onDone });
    };

    return (
        <form onSubmit={submit} noValidate className="mt-2 flex flex-col gap-2">
            <label className={fieldLabel}>
                {t('video_studio.form.title')}
                <input value={form.data.title} onChange={(e) => form.setData('title', e.target.value)} maxLength={100} className={inputClass} />
                <FieldError message={form.errors.title} />
            </label>
            <CategorySelect
                value={form.data.category}
                onChange={(v) => form.setData('category', v)}
                categories={categories}
                error={form.errors.category}
            />
            <div className="flex gap-2">
                <button type="button" onClick={onDone} className={cn(btnGhost, 'flex-1')}>
                    {t('video_studio.cancel')}
                </button>
                <button type="submit" disabled={form.processing} className={cn(btnPitch, 'flex-1')}>
                    {t('video_studio.save')}
                </button>
            </div>
        </form>
    );
}

function CategorySelect({
    value,
    onChange,
    categories,
    error,
}: {
    value: string;
    onChange: (v: string) => void;
    categories: string[];
    error?: string;
}) {
    const t = useT();
    return (
        <label className={fieldLabel}>
            {t('video_studio.form.category')}
            <select value={value} onChange={(e) => onChange(e.target.value)} className={inputClass}>
                <option value="">{t('video_studio.form.no_category')}</option>
                {categories.map((c) => (
                    <option key={c} value={c}>
                        {t(`media_categories.${c}`)}
                    </option>
                ))}
            </select>
            <FieldError message={error} />
        </label>
    );
}

type UploadData = { video: File | null; title: string; category: string; visibility: string; seconds: number | null };

/** Reads the length of a chosen video in the browser (the server has no video tools on shared hosting). */
function readSeconds(file: File): Promise<number | null> {
    return new Promise((resolve) => {
        const url = URL.createObjectURL(file);
        const el = document.createElement('video');
        const done = (value: number | null) => {
            URL.revokeObjectURL(url);
            resolve(value);
        };
        el.preload = 'metadata';
        el.onloadedmetadata = () => done(Number.isFinite(el.duration) ? Math.round(el.duration) : null);
        el.onerror = () => done(null);
        el.src = url;
    });
}

function UploadForm({
    upload,
    options,
    publicBlock,
    full,
}: {
    upload: UploadInfo;
    options: Props['options'];
    publicBlock: PublicBlock;
    full: boolean;
}) {
    const t = useT();
    const { number, percent } = useLocale();
    const input = useRef<HTMLInputElement>(null);
    const [clientError, setClientError] = useState<string | undefined>();
    const [done, setDone] = useState(false);
    const form = useForm<UploadData>({ video: null, title: '', category: options.categories[0] ?? '', visibility: 'verified_clubs', seconds: null });
    const errors = form.errors as Record<string, string | undefined>;
    const disabled = !upload.available || full;
    const accepted = upload.accept.split(',');

    const pick = async (file: File | undefined) => {
        setClientError(undefined);
        setDone(false);
        form.clearErrors();
        if (!file) {
            form.setData((d) => ({ ...d, video: null, seconds: null }));
            return;
        }
        // Same checks as the server, before a long upload (the server checks the real type again).
        if (file.type && !accepted.includes(file.type)) setClientError('video_studio.errors.format');
        else if (file.size > upload.maxBytes) setClientError('video_studio.errors.too_big');
        const seconds = await readSeconds(file);
        form.setData((d) => ({ ...d, video: file, seconds }));
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        if (!form.data.video) {
            setClientError('video_studio.errors.no_file');
            return;
        }
        if (clientError) return;
        form.post(route('video_studio.store'), {
            forceFormData: true,
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => {
                form.reset();
                if (input.current) input.current.value = '';
                setDone(true);
            },
            onError: (errs) => {
                if (Object.keys(errs).length === 0) setClientError('video_studio.errors.failed');
            },
        });
    };

    const file = form.data.video;

    return (
        <form onSubmit={submit} noValidate>
            <div className="border-pitch-2 bg-mint/60 rounded-[14px] border-2 border-dashed p-5 text-center">
                <h2 className="text-[26px]">{t('video_studio.upload.title')}</h2>
                <p className="text-mute mt-1 text-sm">{t('video_studio.upload.formats', { mb: number(upload.maxMb) })}</p>
                {upload.phpLower && (
                    <p className="mt-1 text-sm font-semibold" role="note">
                        {t('video_studio.upload.php_lower', { mb: number(upload.maxMb), site: number(upload.driverMb) })}
                    </p>
                )}
                {!upload.available && (
                    <p className="mt-2 text-sm" role="note">
                        <span className={soon}>{t('coming_soon.badge')}</span> {t('video_studio.upload.unavailable')}
                    </p>
                )}
                {upload.available && full && <p className="mt-2 text-sm font-semibold">{t('video_studio.upload.full', { max: upload.maxVideos })}</p>}
                <input
                    ref={input}
                    id="studio-video"
                    type="file"
                    accept={`${upload.accept},.mp4,.mov,.webm`}
                    disabled={disabled || form.processing}
                    onChange={(e) => void pick(e.target.files?.[0])}
                    className="sr-only"
                />
                <label
                    htmlFor="studio-video"
                    aria-disabled={disabled}
                    className={cn(btnPitch, 'mt-3 cursor-pointer gap-2', (disabled || form.processing) && 'pointer-events-none opacity-60')}
                >
                    <Upload className="size-4" aria-hidden />
                    {t('video_studio.upload.choose')}
                </label>
                {file && (
                    <p className="mt-2 text-sm break-all" dir="auto">
                        {t('video_studio.upload.selected', { name: file.name, mb: number(Math.round((file.size / 1048576) * 10) / 10) })}
                        {form.data.seconds ? <span dir="ltr"> · {duration(form.data.seconds)}</span> : null}
                    </p>
                )}
                <FieldError message={clientError ?? errors.video} />
                {done && !file && (
                    <p role="status" className="text-pitch mt-2 text-sm font-semibold">
                        {t('video_studio.upload.done')}
                    </p>
                )}
                <p className="text-mute mt-2 text-[13px]">{t('video_studio.upload.private')}</p>
            </div>

            {file && (
                <div className="mt-3 grid gap-3 sm:grid-cols-3">
                    <label className={fieldLabel}>
                        {t('video_studio.form.title')}
                        <input
                            value={form.data.title}
                            onChange={(e) => form.setData('title', e.target.value)}
                            maxLength={100}
                            className={inputClass}
                        />
                        <FieldError message={errors.title} />
                    </label>
                    <CategorySelect
                        value={form.data.category}
                        onChange={(v) => form.setData('category', v)}
                        categories={options.categories}
                        error={errors.category}
                    />
                    <label className={fieldLabel}>
                        {t('video_studio.form.visibility')}
                        <select value={form.data.visibility} onChange={(e) => form.setData('visibility', e.target.value)} className={inputClass}>
                            {options.visibilities.map((v) => (
                                <option key={v} value={v} disabled={v === 'public' && publicBlock !== null}>
                                    {t(`media_visibility.${v}`)}
                                </option>
                            ))}
                        </select>
                        <FieldError message={errors.visibility} />
                    </label>
                    <div className="sm:col-span-3">
                        {form.progress && (
                            <div className="mb-2">
                                <div
                                    className="bg-line h-2 overflow-hidden rounded-full"
                                    role="progressbar"
                                    aria-valuenow={form.progress.percentage ?? 0}
                                    aria-valuemin={0}
                                    aria-valuemax={100}
                                >
                                    <div className="bg-pitch h-full transition-[width]" style={{ width: `${form.progress.percentage ?? 0}%` }} />
                                </div>
                                <p className="text-mute mt-1 text-sm" role="status">
                                    {t('video_studio.upload.progress', { percent: percent(form.progress.percentage ?? 0) })}
                                </p>
                            </div>
                        )}
                        <button type="submit" disabled={form.processing || !!clientError || disabled} className={cn(btnPitch, 'w-full')}>
                            {t('video_studio.upload.submit')}
                        </button>
                    </div>
                </div>
            )}
        </form>
    );
}
