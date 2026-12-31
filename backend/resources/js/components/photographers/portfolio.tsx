import { DirectoryDialog, fieldLabel, linkBtn } from '@/components/network/directory';
import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { FieldError, inputClass } from '@/components/passport/fields';
import { useLocale, useT } from '@/lib/i18n';
import { pagePath } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Link, router } from '@inertiajs/react';
import { ChevronLeft, ChevronRight } from 'lucide-react';
import { FormEvent, useRef, useState } from 'react';

/**
 * Network › Photographers › Portfolio (decisions.md 2026-12-31): the photographer's own photos (never a player under 18),
 * re-saved by the server and served through links checked on every request (PhotographerPortfolioController).
 */
export interface PortfolioPhoto {
    id: number;
    caption: string | null;
    url: string;
    /** The small copy for the cards. */
    thumb: string;
    /** Team only (cards) / the photographer (own list): hidden by the Contactfoot team, and why. */
    hidden?: boolean;
    hidden_reason?: string | null;
    /** Own list only: shown to visitors now. */
    public?: boolean;
}

export interface MyPortfolio {
    items: PortfolioPhoto[];
    max: number;
    maxCaption: number;
    maxMb: number;
    minSide: number;
    accept: string;
}

/** Thumbnails shown on a card */
const SHOWN = 4;

/** The card's row of small photos; each one opens the portfolio at that photo. */
export function PortfolioStrip({ photos, onOpen }: { photos: PortfolioPhoto[]; onOpen: (index: number) => void }) {
    const t = useT();
    const { number } = useLocale();
    if (photos.length === 0) return null;
    const more = photos.length - SHOWN;
    return (
        <div className="mt-3">
            <p className="text-mute text-[13px] font-semibold">{t('photographers.portfolio.title')}</p>
            <ul className="mt-1.5 grid grid-cols-4 gap-1.5">
                {photos.slice(0, SHOWN).map((photo, i) => (
                    <li key={photo.id}>
                        <button
                            type="button"
                            onClick={() => onOpen(i)}
                            aria-label={t('photographers.portfolio.photo_n', { n: number(i + 1), total: number(photos.length) })}
                            className="bg-soft relative block aspect-square w-full overflow-hidden rounded-[8px]"
                        >
                            <img src={photo.thumb} alt="" loading="lazy" decoding="async" className="size-full object-cover" />
                            {photo.hidden && <span className="absolute inset-0 bg-[rgba(5,20,12,.55)]" aria-hidden />}
                            {i === SHOWN - 1 && more > 0 && (
                                <span
                                    aria-hidden
                                    className="font-display absolute inset-0 grid place-items-center bg-[rgba(5,20,12,.55)] text-[20px] font-extrabold text-white"
                                >
                                    {`+${number(more)}`}
                                </span>
                            )}
                        </button>
                    </li>
                ))}
            </ul>
        </div>
    );
}

/**
 * The portfolio popup: one photo large, its caption, previous / next, Report; the team hides or shows it (onTeamChange:
 * the photo was hidden, with the reason, or shown again; for cards that the page's reload does not bring again).
 */
export function PortfolioDialog({
    name,
    photos,
    index,
    onIndex,
    onClose,
    canReport,
    isTeam,
    maxReason,
    onTeamChange,
}: {
    name: string;
    photos: PortfolioPhoto[];
    index: number | null;
    onIndex: (index: number) => void;
    onClose: () => void;
    canReport: boolean;
    isTeam: boolean;
    maxReason: number;
    onTeamChange?: (photoId: number, hidden: boolean, reason: string | null) => void;
}) {
    const t = useT();
    const { number } = useLocale();
    const open = index !== null && photos.length > 0;
    const i = open ? Math.min(index, photos.length - 1) : 0;
    const photo = photos[i];
    const label = photo ? t('photographers.portfolio.photo_n', { n: number(i + 1), total: number(photos.length) }) : '';
    const report = photo
        ? `${pagePath('protect')}?report=${encodeURIComponent(t('photographers.portfolio.report_subject', { name, id: photo.id }))}&type=inappropriate_content`
        : '';

    return (
        <DirectoryDialog open={open} onClose={onClose} title={t('photographers.portfolio.dialog_title', { name })}>
            {photo && (
                <div className="mt-3">
                    <figure>
                        <img
                            src={photo.url}
                            alt={photo.caption ?? label}
                            className={cn('bg-soft max-h-[60vh] w-full rounded-[10px] object-contain', photo.hidden && 'opacity-60')}
                        />
                        <figcaption className="mt-2 text-sm">
                            <span className="text-mute">{label}</span>
                            {photo.caption && (
                                <>
                                    {' · '}
                                    <span dir="auto">{photo.caption}</span>
                                </>
                            )}
                        </figcaption>
                    </figure>
                    {photos.length > 1 && (
                        <div className="mt-2 flex justify-between gap-2">
                            <button type="button" className={cn(btnGhost, 'gap-1')} onClick={() => onIndex((i - 1 + photos.length) % photos.length)}>
                                <ChevronLeft className="size-4 rtl:rotate-180" aria-hidden />
                                {t('photographers.portfolio.previous')}
                            </button>
                            <button type="button" className={cn(btnGhost, 'gap-1')} onClick={() => onIndex((i + 1) % photos.length)}>
                                {t('photographers.portfolio.next')}
                                <ChevronRight className="size-4 rtl:rotate-180" aria-hidden />
                            </button>
                        </div>
                    )}
                    {canReport && (
                        <Link href={report} className={cn(linkBtn, 'mt-2 inline-flex min-h-11 items-center')}>
                            {t('photographers.portfolio.report')}
                        </Link>
                    )}
                    {isTeam && (
                        <TeamControls
                            key={photo.id}
                            photo={photo}
                            maxReason={maxReason}
                            onDone={(hidden, reason) => onTeamChange?.(photo.id, hidden, reason)}
                        />
                    )}
                </div>
            )}
        </DirectoryDialog>
    );
}

/** The Contactfoot team: hide the photo with a reason (shown to the photographer), or show it again. */
function TeamControls({
    photo,
    maxReason,
    onDone,
}: {
    photo: PortfolioPhoto;
    maxReason: number;
    onDone: (hidden: boolean, reason: string | null) => void;
}) {
    const t = useT();
    const [reason, setReason] = useState('');
    const [error, setError] = useState<string | undefined>();
    const [busy, setBusy] = useState(false);
    const send = (name: 'photographers.portfolio.hide' | 'photographers.portfolio.show', data: Record<string, string>) => {
        setBusy(true);
        setError(undefined);
        router.post(route(name, photo.id), data, {
            preserveScroll: true,
            preserveState: true,
            // The reason as the server keeps it (spaces collapsed).
            onSuccess: () =>
                onDone(name === 'photographers.portfolio.hide', name === 'photographers.portfolio.hide' ? reason.replace(/\s+/g, ' ').trim() : null),
            onError: (errors) => setError(errors.reason ?? Object.values(errors)[0]),
            onFinish: () => setBusy(false),
        });
    };
    const hide = (e: FormEvent) => {
        e.preventDefault();
        send('photographers.portfolio.hide', { reason });
    };

    return (
        <section className="border-line mt-3 border-t pt-3">
            <p className="text-mute text-[13px] font-semibold">{t('photographers.portfolio.team.title', { id: photo.id })}</p>
            {photo.hidden ? (
                <div className="mt-1.5">
                    <p className="text-sm">{t('photographers.portfolio.hidden_reason', { reason: photo.hidden_reason ?? '' })}</p>
                    <button
                        type="button"
                        disabled={busy}
                        onClick={() => send('photographers.portfolio.show', {})}
                        className={cn(btnGhost, 'mt-2 disabled:opacity-60')}
                    >
                        {t('photographers.portfolio.team.show')}
                    </button>
                </div>
            ) : (
                <form onSubmit={hide} className="mt-1.5 flex flex-col gap-2">
                    <label className={fieldLabel}>
                        {t('photographers.portfolio.team.reason')}
                        <input className={inputClass} value={reason} maxLength={maxReason} onChange={(e) => setReason(e.target.value)} dir="auto" />
                    </label>
                    <FieldError message={error} />
                    <button type="submit" disabled={busy} className={cn(btnPitch, 'self-start disabled:opacity-60')}>
                        {t('photographers.portfolio.team.hide')}
                    </button>
                </form>
            )}
        </section>
    );
}

/** The photographer's own portfolio: add a photo (with the "no player under 18" confirmation), see each one's state, remove. */
export function MyPortfolioPanel({ data, hasProfile }: { data: MyPortfolio; hasProfile: boolean }) {
    const t = useT();
    const { number } = useLocale();
    const input = useRef<HTMLInputElement>(null);
    const [file, setFile] = useState<File | null>(null);
    const [caption, setCaption] = useState('');
    const [noMinors, setNoMinors] = useState(false);
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const full = data.items.length >= data.max;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        setErrors({});
        // The server checks again; these only save sending a request that is sure to be refused.
        if (!file) return setErrors({ photo: 'passport.photo.errors.required' });
        if (file.size > data.maxMb * 1048576) return setErrors({ photo: 'passport.photo.errors.too_big' });
        if (!noMinors) return setErrors({ no_minors: 'photographers.portfolio.errors.no_minors' });
        setBusy(true);
        router.post(
            route('photographers.portfolio.store'),
            { photo: file, caption, no_minors: noMinors ? '1' : '0' },
            {
                forceFormData: true,
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => {
                    setFile(null);
                    setCaption('');
                    setNoMinors(false);
                    if (input.current) input.current.value = '';
                },
                onError: (e) => setErrors(e),
                onFinish: () => setBusy(false),
            },
        );
    };

    const remove = (id: number) => {
        if (!window.confirm(t('photographers.portfolio.mine.remove_confirm'))) return;
        router.delete(route('photographers.portfolio.destroy', id), { preserveScroll: true, preserveState: true });
    };

    return (
        <section id="portfolio" className="border-line bg-surface mt-4 scroll-mt-24 rounded-[14px] border p-[18px]">
            <h2 className="text-[22px] leading-tight">{t('photographers.portfolio.mine.title')}</h2>
            <p className="text-mute mt-1 text-sm">{t('photographers.portfolio.mine.intro', { max: number(data.max) })}</p>
            <p className="mt-1 text-sm font-semibold">
                {t('photographers.portfolio.mine.count', { count: number(data.items.length), max: number(data.max) })}
            </p>

            {data.items.length > 0 && (
                <ul className="mt-3 grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-6">
                    {data.items.map((photo) => (
                        <li key={photo.id} className="flex min-w-0 flex-col gap-1">
                            <img
                                src={photo.thumb}
                                alt={photo.caption ?? ''}
                                loading="lazy"
                                className="bg-soft aspect-square w-full rounded-[8px] object-cover"
                            />
                            {photo.caption && (
                                <p className="text-sm break-words" dir="auto">
                                    {photo.caption}
                                </p>
                            )}
                            <p className={cn('text-[13px]', photo.hidden ? 'text-alert' : 'text-mute')}>
                                {photo.hidden
                                    ? t('photographers.portfolio.hidden_reason', { reason: photo.hidden_reason ?? '' })
                                    : photo.public
                                      ? t('photographers.portfolio.mine.public')
                                      : t('photographers.portfolio.mine.not_public')}
                            </p>
                            <button type="button" onClick={() => remove(photo.id)} className={cn(linkBtn, 'self-start')}>
                                {t('photographers.portfolio.mine.remove')}
                            </button>
                        </li>
                    ))}
                </ul>
            )}

            {!hasProfile ? (
                <p className="text-mute mt-3 text-sm">{t('photographers.portfolio.errors.no_profile')}</p>
            ) : full ? (
                <p className="text-mute mt-3 text-sm">{t('photographers.portfolio.errors.full')}</p>
            ) : (
                <form onSubmit={submit} className="mt-3 grid gap-3 sm:max-w-[32rem]">
                    <label className={fieldLabel}>
                        {t('photographers.portfolio.mine.photo')}
                        <input
                            ref={input}
                            type="file"
                            accept={data.accept}
                            disabled={busy}
                            onChange={(e) => setFile(e.target.files?.[0] ?? null)}
                            className={cn(inputClass, 'py-2')}
                        />
                        <FieldError message={errors.photo} />
                    </label>
                    <p className="text-mute -mt-1 text-[13px]">{t('passport.photo.rules', { mb: data.maxMb, min: data.minSide })}</p>
                    <label className={fieldLabel}>
                        {t('photographers.portfolio.mine.caption')}
                        <input
                            className={inputClass}
                            value={caption}
                            maxLength={data.maxCaption}
                            onChange={(e) => setCaption(e.target.value)}
                            dir="auto"
                        />
                        <FieldError message={errors.caption} />
                    </label>
                    <div>
                        <label className="flex items-start gap-2 text-sm font-semibold">
                            <input
                                type="checkbox"
                                checked={noMinors}
                                onChange={(e) => setNoMinors(e.target.checked)}
                                className="mt-0.5 size-5 shrink-0"
                            />
                            {t('photographers.portfolio.mine.no_minors')}
                        </label>
                        <FieldError message={errors.no_minors} />
                        <p className="text-mute mt-1 text-[13px]">{t('photographers.portfolio.mine.no_minors_help')}</p>
                    </div>
                    <button type="submit" disabled={busy} className={cn(btnPitch, 'self-start disabled:opacity-60')}>
                        {busy ? t('passport.photo.sending') : t('photographers.portfolio.mine.add')}
                    </button>
                </form>
            )}
        </section>
    );
}
