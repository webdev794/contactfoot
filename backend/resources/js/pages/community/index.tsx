import { DirectoryDialog as Shell, fieldLabel, linkBtn, panel } from '@/components/network/directory';
import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { FieldError, inputClass } from '@/components/passport/fields';
import { openAuthDialog } from '@/components/site/account-menu';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { getJson } from '@/lib/http';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { initials } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Head, router, useForm } from '@inertiajs/react';
import * as Dialog from '@radix-ui/react-dialog';
import { relativeTime } from '@shared/i18n';
import { checkMessage } from '@shared/offerChecker';
import { EyeOff, Heart, TriangleAlert } from 'lucide-react';
import { FormEvent, useEffect, useMemo, useRef, useState } from 'react';

/** How a post is signed: the person (role code) or, for club staff, their verified club (club | academy). */
interface Author {
    name: string | null;
    kind: string | null;
    country: string | null;
}

interface Post {
    id: number;
    /** codes/community_categories.json */
    category: string;
    /** Plain text, shown as text. */
    body: string;
    author: Author;
    created_at: string | null;
    likes: number;
    liked: boolean;
    mine: boolean;
    /** The author's own post, hidden pending review (nobody else sees it). */
    hidden: boolean;
}

interface Props {
    stats: { open_offers: number; countries_covered: number; new_today: number };
    /** The first page (newest 100). */
    posts: Post[];
    /** Where "Show older posts" goes on ("unix.id" of the last row the server read), null when nothing is older. */
    more: string | null;
    viewer: {
        id: number | null;
        /** Why this account can't post (community.errors.*): suspended | minor | no_birth_date | club_unverified. */
        postBlock: string | null;
        postAs: Author | null;
    };
    options: { categories: string[]; maxLength: number; reportTypes: string[]; hidesAtOnce: string[] };
}

/** Keyset position of a post or a cursor: [unix seconds, id]; a larger pair is newer. */
type Position = [number, number];
const positionOf = (p: Post): Position => [Math.floor(Date.parse(p.created_at ?? '') / 1000) || 0, p.id];
const parseCursor = (c: string): Position => c.split('.').map(Number) as Position;
const newer = (a: Position, b: Position) => a[0] > b[0] || (a[0] === b[0] && a[1] > b[1]);
/** The older of two "complete down to" cursors; null (nothing older left) wins. */
const olderCursor = (a: string | null, b: string | null) => (a === null || b === null ? null : newer(parseCursor(a), parseCursor(b)) ? b : a);

/** Posts by id (the later list wins), newest first. */
function mergePosts(...lists: Post[][]): Post[] {
    const byId = new Map<number, Post>();
    for (const list of lists) for (const p of list) byId.set(p.id, p);
    return [...byId.values()].sort((a, b) => (newer(positionOf(a), positionOf(b)) ? -1 : 1));
}

const chip = 'inline-flex items-center rounded-full bg-soft px-2.5 py-0.5 text-[13px] font-semibold';
const reload = { preserveScroll: true, only: ['posts', 'more'] };

// Warnings of each post text already checked (B92: the list re-renders on every keystroke in the form).
const warningCache = new Map<string, string[]>();

/**
 * Warning signs of a post (shared rule-based checker, as in Messages; not AI). Shown when the server would flag it
 * for the moderators too (CommunityPost::needsReview: medium/high risk or contact details).
 */
function warningsOf(body: string): string[] {
    const cached = warningCache.get(body);
    if (cached) return cached;
    const r = checkMessage(body);
    const out = r.score < 20 && !r.outsideContact ? [] : r.flags.map((f) => `opportunities.checker.flags.${f}`);
    if (r.outsideContact) out.push('messages.warn.outside_contact');
    if (warningCache.size >= 500) warningCache.clear();
    warningCache.set(body, out);
    return out;
}

export default function Community({ stats, posts, more, viewer, options }: Props) {
    const t = useT();
    const { number } = useLocale();
    const [category, setCategory] = useState('');
    const [reporting, setReporting] = useState<Post | null>(null);
    const older = useOlderPosts(posts, more, options.hidesAtOnce);
    const view = older.view(category);
    // The last page came in: the button is gone, so its focus goes to "No more posts" (keyboard users keep their place).
    const endNote = useRef<HTMLParagraphElement>(null);
    const wasLoading = useRef(false);
    useEffect(() => {
        if (wasLoading.current && !older.loading && document.activeElement === document.body) endNote.current?.focus();
        wasLoading.current = older.loading;
    });

    return (
        <SiteLayout
            hero={
                <SiteHero
                    title={t('pages.community.title')}
                    subtitle={t('pages.community.subtitle')}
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
            <Head title={t('nav.community')} />

            <div className="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,25rem)]">
                <div className="lg:col-start-2 lg:row-start-1">
                    <PostForm viewer={viewer} options={options} />
                </div>

                <div className="min-w-0 lg:col-start-1 lg:row-start-1">
                    <div
                        role="group"
                        aria-label={t('community.form.category')}
                        className="border-line bg-surface focus-inset inline-flex max-w-full flex-wrap overflow-hidden rounded-[12px] border"
                    >
                        {['', ...options.categories].map((c) => (
                            <button
                                key={c || 'all'}
                                type="button"
                                aria-pressed={category === c}
                                onClick={() => setCategory(c)}
                                className={cn('min-h-11 px-4 py-2 font-semibold', category === c ? 'bg-pitch text-white' : 'hover:bg-soft')}
                            >
                                {c ? t(`community_categories.${c}`) : t('community.tabs.all')}
                            </button>
                        ))}
                    </div>

                    <div aria-live="polite" className="mt-3">
                        {view.posts.length === 0 ? (
                            <p className={cn(panel, 'text-mute text-center')}>
                                {posts.length === 0 && view.end === null ? t('community.empty.none') : t('community.empty.filtered')}
                            </p>
                        ) : (
                            <ul className="flex flex-col gap-3">
                                {view.posts.map((p) => (
                                    <li key={p.id}>
                                        <PostCard post={p} signedIn={viewer.id !== null} onReport={() => setReporting(p)} onChange={older.update} />
                                    </li>
                                ))}
                            </ul>
                        )}
                        {view.end !== null ? (
                            <div className="mt-3 flex flex-col items-center gap-2">
                                {older.failed && (
                                    <p role="alert" className="text-alert text-center text-sm">
                                        {t('community.more.error')}
                                    </p>
                                )}
                                {/* aria-disabled, not disabled: a disabled button drops the keyboard focus while loading. */}
                                <button type="button" onClick={() => older.load(category)} aria-disabled={older.loading} className={btnGhost}>
                                    {older.loading ? t('community.more.loading') : t('community.more.show')}
                                </button>
                            </div>
                        ) : (
                            older.fetched &&
                            view.posts.length > 0 && (
                                <p ref={endNote} tabIndex={-1} className="text-mute mt-4 text-center text-sm">
                                    {t('community.more.none')}
                                </p>
                            )
                        )}
                    </div>
                </div>
            </div>

            <ReportDialog post={reporting} types={options.reportTypes} onClose={() => setReporting(null)} onSent={older.reported} />
        </SiteLayout>
    );
}

/** What changed on a post shown from an older page (the page's reload refreshes only the first page). */
type Change = { id: number; liked?: boolean; removed?: boolean };

/**
 * "Show older posts" (decisions.md 2026-12-31): pages of 50 from community.older, keyset on (created_at, id) so posts
 * written meanwhile never shift a page. Each view (all, or one category) is complete down to a cursor: the first page
 * covers every category down to `more`; a category's own pages go on from the older of its cursor and the "all" one.
 * Posts that fall off the end of the first page after a reload (someone posted) stay here, so nothing goes missing.
 */
function useOlderPosts(posts: Post[], more: string | null, hidesAtOnce: string[]) {
    const [extra, setExtra] = useState<Post[]>([]);
    const [ends, setEnds] = useState<Record<string, string | null>>(() => ({ '': more }));
    const [loading, setLoading] = useState(false);
    const [failed, setFailed] = useState(false);
    const [fetched, setFetched] = useState(false);
    const previous = useRef({ posts, more });

    useEffect(() => {
        const before = previous.current;
        previous.current = { posts, more };
        if (before.posts === posts || more === null || posts.length === 0) return;
        const last = positionOf(posts[posts.length - 1]);
        const kept = new Set(posts.map((p) => p.id));
        const fell = before.posts.filter((p) => !kept.has(p.id) && newer(last, positionOf(p)));
        if (fell.length > 0) setExtra((e) => mergePosts(fell, e));
    }, [posts, more]);

    const merged = useMemo(() => mergePosts(extra, posts), [extra, posts]);
    const endOf = (category: string) => (category && category in ends ? olderCursor(ends[''], ends[category]) : ends['']);

    const view = (category: string) => {
        const end = endOf(category);
        const until = end === null ? null : parseCursor(end);
        return {
            end,
            posts: merged.filter((p) => (!category || p.category === category) && (until === null || !newer(until, positionOf(p)))),
        };
    };

    const load = (category: string) => {
        const before = endOf(category);
        if (before === null || loading) return;
        setLoading(true);
        setFailed(false);
        getJson<{ posts: Post[]; more: string | null }>(route('community.older', { before, ...(category ? { category } : {}) }))
            .then((page) => {
                setExtra((e) => mergePosts(e, page.posts));
                setEnds((all) => ({ ...all, [category]: page.more }));
                setFetched(true);
            })
            .catch(() => setFailed(true))
            .finally(() => setLoading(false));
    };

    // Likes, deletions and reports of a post loaded here: the first page reloads from the server, these change in place.
    const update = ({ id, liked, removed }: Change) =>
        setExtra((e) =>
            removed
                ? e.filter((p) => p.id !== id)
                : e.map((p) =>
                      p.id === id && liked !== undefined && p.liked !== liked ? { ...p, liked, likes: Math.max(0, p.likes + (liked ? 1 : -1)) } : p,
                  ),
        );
    const reported = (post: Post, type: string) => {
        if (hidesAtOnce.includes(type)) update({ id: post.id, removed: true });
    };

    return { view, load, update, reported, loading, failed, fetched };
}

/** "Coach · Senegal" */
function useAuthorLine() {
    const t = useT();
    const label = useLabels();
    return (a: Author) => [a.kind ? t(`roles.${a.kind}`) : null, a.country ? label.country(a.country) : null].filter(Boolean).join(' · ');
}

function PostCard({
    post: p,
    signedIn,
    onReport,
    onChange,
}: {
    post: Post;
    signedIn: boolean;
    onReport: () => void;
    onChange: (change: Change) => void;
}) {
    const t = useT();
    const { locale, number } = useLocale();
    const authorLine = useAuthorLine();
    const warnings = warningsOf(p.body);
    const name = p.author.name ?? t('messages.deleted_user');

    const toggleLike = () => {
        if (!signedIn) return openAuthDialog('signin');
        const onSuccess = () => onChange({ id: p.id, liked: !p.liked });
        if (p.liked) router.delete(route('community.unlike', p.id), { ...reload, onSuccess });
        else router.post(route('community.like', p.id), {}, { ...reload, onSuccess });
    };
    const remove = () => {
        if (window.confirm(t('community.card.delete_confirm')))
            router.delete(route('community.destroy', p.id), { ...reload, onSuccess: () => onChange({ id: p.id, removed: true }) });
    };

    return (
        <article className={cn(panel, p.hidden && 'border-dashed opacity-90')}>
            <div className="flex items-center gap-3">
                <span
                    aria-hidden
                    className="bg-sun font-display flex size-12 shrink-0 items-center justify-center rounded-full text-[18px] font-extrabold text-[#2b2000]"
                >
                    {initials(name)}
                </span>
                <div className="min-w-0">
                    <h3 className="font-sans text-base leading-tight font-bold break-words" dir="auto">
                        {name}
                    </h3>
                    <p className="text-mute text-sm">
                        {authorLine(p.author)}
                        {p.created_at && <span className="ms-2.5">{relativeTime(p.created_at, locale)}</span>}
                    </p>
                </div>
            </div>
            <span className={cn(chip, 'mt-2')}>{t(`community_categories.${p.category}`)}</span>
            {p.hidden && (
                <p className="bg-sun/30 mt-2 flex items-center gap-2 rounded-[10px] p-2.5 text-sm" role="note">
                    <EyeOff className="size-4 flex-none" aria-hidden />
                    {t('community.card.hidden')}
                </p>
            )}
            <p className="mt-3 break-words whitespace-pre-wrap" dir="auto">
                {p.body}
            </p>
            {warnings.length > 0 && (
                <div role="note" className="border-alert/40 mt-2 rounded-lg border p-2 text-[13px]">
                    <p className="text-alert flex items-center gap-1.5 font-semibold">
                        <TriangleAlert className="size-4 flex-none" aria-hidden />
                        {t('messages.warn.title')}
                    </p>
                    <ul className="ms-5 list-disc">
                        {warnings.map((w) => (
                            <li key={w}>{t(w)}</li>
                        ))}
                    </ul>
                    <p className="text-mute mt-1">{t('messages.warn.advice')}</p>
                </div>
            )}
            <div className="mt-3 flex flex-wrap items-center gap-3">
                {!p.hidden && (
                    <button
                        type="button"
                        onClick={toggleLike}
                        aria-pressed={p.liked}
                        className={cn(
                            'border-line inline-flex min-h-11 items-center gap-1.5 rounded-full border px-4 font-semibold',
                            p.liked ? 'border-pitch-2 bg-mint text-pitch dark:text-sun dark:bg-transparent' : 'hover:border-pitch-2',
                        )}
                    >
                        <Heart className={cn('size-4', p.liked && 'fill-current')} aria-hidden />
                        {/* Name "Like 3": the visible number is part of it (WCAG 2.5.3, accessibility pass). */}
                        <span className="sr-only">{t('community.card.like')} </span>
                        <span>{number(p.likes)}</span>
                    </button>
                )}
                {p.mine ? (
                    <button type="button" onClick={remove} className={cn(linkBtn, 'min-h-11 px-1')}>
                        {t('community.card.delete')}
                    </button>
                ) : (
                    <button type="button" onClick={() => (signedIn ? onReport() : openAuthDialog('signin'))} className={cn(linkBtn, 'min-h-11 px-1')}>
                        {t('community.card.report')}
                    </button>
                )}
            </div>
        </article>
    );
}

/** "Post" panel: category + message. Guests sign in; under-18s, players without a date of birth and unverified clubs see why they can't post. */
function PostForm({ viewer, options }: { viewer: Props['viewer']; options: Props['options'] }) {
    const t = useT();
    const authorLine = useAuthorLine();
    const form = useForm({ category: options.categories[0] ?? 'question', body: '' });
    const errors = form.errors as Record<string, string | undefined>;
    const warnings = form.data.body.trim() ? warningsOf(form.data.body) : [];

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('community.store'), { preserveScroll: true, onSuccess: () => form.reset('body') });
    };

    return (
        <section className={panel} aria-labelledby="community-post-title">
            <h2 id="community-post-title" className="text-[26px] leading-tight">
                {t('community.form.title')}
            </h2>
            {viewer.id === null ? (
                <>
                    <p className="text-mute mt-2 text-sm">{t('community.form.guest')}</p>
                    <button type="button" onClick={() => openAuthDialog('signin')} className={cn(btnPitch, 'mt-3 w-full')}>
                        {t('opportunities.card.sign_in')}
                    </button>
                </>
            ) : viewer.postBlock ? (
                <p role="note" className="bg-sun/30 mt-3 rounded-[10px] p-3 text-sm">
                    {t(`community.errors.${viewer.postBlock}`)}
                </p>
            ) : (
                <form onSubmit={submit} noValidate className="mt-3 flex flex-col gap-3">
                    <label className={fieldLabel}>
                        {t('community.form.category')}
                        <select className={inputClass} value={form.data.category} onChange={(e) => form.setData('category', e.target.value)}>
                            {options.categories.map((c) => (
                                <option key={c} value={c}>
                                    {t(`community_categories.${c}`)}
                                </option>
                            ))}
                        </select>
                        <FieldError message={errors.category} />
                    </label>
                    <label className={fieldLabel}>
                        {t('community.form.message')}
                        <textarea
                            className={cn(inputClass, 'min-h-28 resize-y')}
                            rows={4}
                            maxLength={options.maxLength}
                            dir="auto"
                            value={form.data.body}
                            aria-invalid={!!errors.body}
                            onChange={(e) => form.setData('body', e.target.value)}
                        />
                        <FieldError message={errors.body} />
                    </label>
                    {warnings.length > 0 && (
                        <div role="note" className="border-alert/40 rounded-lg border p-2 text-[13px]">
                            <p className="text-alert flex items-center gap-1.5 font-semibold">
                                <TriangleAlert className="size-4 flex-none" aria-hidden />
                                {t('community.form.warning')}
                            </p>
                            <ul className="ms-5 list-disc">
                                {warnings.map((w) => (
                                    <li key={w}>{t(w)}</li>
                                ))}
                            </ul>
                        </div>
                    )}
                    <FieldError message={errors.post} />
                    <button type="submit" disabled={form.processing || !form.data.body.trim()} className={btnPitch}>
                        {t('community.form.submit')}
                    </button>
                    {viewer.postAs && (
                        <p className="text-mute text-sm" dir="auto">
                            {t('community.form.as', {
                                who: [viewer.postAs.name, authorLine(viewer.postAs)].filter(Boolean).join(' · '),
                            })}
                        </p>
                    )}
                </form>
            )}
            <p className="text-mute mt-3 text-[13px]">{t('community.form.rules')}</p>
        </section>
    );
}

/** Report a post to the moderators (Report model). Money / minor at risk hide it at once, pending review. */
function ReportDialog({
    post,
    types,
    onClose,
    onSent,
}: {
    post: Post | null;
    types: string[];
    onClose: () => void;
    onSent: (post: Post, type: string) => void;
}) {
    const t = useT();
    return (
        <Shell open={post !== null} onClose={onClose} title={t('community.report.title')}>
            {post && <ReportForm key={post.id} post={post} types={types} onClose={onClose} onSent={onSent} />}
        </Shell>
    );
}

function ReportForm({
    post,
    types,
    onClose,
    onSent,
}: {
    post: Post;
    types: string[];
    onClose: () => void;
    onSent: (post: Post, type: string) => void;
}) {
    const t = useT();
    const [sent, setSent] = useState(false);
    const form = useForm({ type: '', anonymous: false as boolean, description: '' });
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('community.report', post.id), {
            preserveScroll: true,
            only: ['posts', 'more'],
            onSuccess: () => {
                setSent(true);
                onSent(post, form.data.type);
            },
        });
    };

    if (sent) {
        return (
            <>
                <p className="mt-4" role="status">
                    {t('community.report.thanks')}
                </p>
                <div className="mt-5 flex justify-end">
                    <button type="button" onClick={onClose} className={btnPitch}>
                        {t('agents.contact.close')}
                    </button>
                </div>
            </>
        );
    }

    return (
        <form onSubmit={submit} noValidate>
            <p className="text-mute mt-1.5 line-clamp-3 text-sm break-words" dir="auto">
                {post.author.name ? `${post.author.name}: ` : ''}
                {post.body}
            </p>
            <label className={cn(fieldLabel, 'mt-4')}>
                {t('opportunities.report.reason')}
                <select value={form.data.type} onChange={(e) => form.setData('type', e.target.value)} className={inputClass} required>
                    <option value="" disabled>
                        {t('reports.choose_reason')}
                    </option>
                    {types.map((type) => (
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
            <div className="mt-5 flex flex-wrap justify-end gap-2.5">
                <Dialog.Close type="button" className={btnGhost}>
                    {t('passport.edit.cancel')}
                </Dialog.Close>
                <button type="submit" disabled={form.processing || !form.data.type} className={btnPitch}>
                    {t('opportunities.report.send')}
                </button>
            </div>
        </form>
    );
}
