import { DirectoryDialog as Shell, fieldLabel, linkBtn, panel } from '@/components/network/directory';
import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { FieldError, inputClass } from '@/components/passport/fields';
import { openAuthDialog } from '@/components/site/account-menu';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { initials } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Head, router, useForm } from '@inertiajs/react';
import * as Dialog from '@radix-ui/react-dialog';
import { relativeTime } from '@shared/i18n';
import { checkMessage } from '@shared/offerChecker';
import { EyeOff, Heart, TriangleAlert } from 'lucide-react';
import { FormEvent, useState } from 'react';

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
    posts: Post[];
    viewer: {
        id: number | null;
        /** Why this account can't post (community.errors.*): suspended | minor | no_birth_date | club_unverified. */
        postBlock: string | null;
        postAs: Author | null;
    };
    options: { categories: string[]; maxLength: number; reportTypes: string[] };
}

const chip = 'inline-flex items-center rounded-full bg-soft px-2.5 py-0.5 text-[13px] font-semibold';
const reload = { preserveScroll: true, only: ['posts'] };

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

export default function Community({ stats, posts, viewer, options }: Props) {
    const t = useT();
    const { number } = useLocale();
    const [category, setCategory] = useState('');
    const [reporting, setReporting] = useState<Post | null>(null);
    const shown = posts.filter((p) => !category || p.category === category);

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
                        {shown.length === 0 ? (
                            <p className={cn(panel, 'text-mute text-center')}>
                                {posts.length === 0 ? t('community.empty.none') : t('community.empty.filtered')}
                            </p>
                        ) : (
                            <ul className="flex flex-col gap-3">
                                {shown.map((p) => (
                                    <li key={p.id}>
                                        <PostCard post={p} signedIn={viewer.id !== null} onReport={() => setReporting(p)} />
                                    </li>
                                ))}
                            </ul>
                        )}
                    </div>
                </div>
            </div>

            <ReportDialog post={reporting} types={options.reportTypes} onClose={() => setReporting(null)} />
        </SiteLayout>
    );
}

/** "Coach · Senegal" */
function useAuthorLine() {
    const t = useT();
    const label = useLabels();
    return (a: Author) => [a.kind ? t(`roles.${a.kind}`) : null, a.country ? label.country(a.country) : null].filter(Boolean).join(' · ');
}

function PostCard({ post: p, signedIn, onReport }: { post: Post; signedIn: boolean; onReport: () => void }) {
    const t = useT();
    const { locale, number } = useLocale();
    const authorLine = useAuthorLine();
    const warnings = warningsOf(p.body);
    const name = p.author.name ?? t('messages.deleted_user');

    const toggleLike = () => {
        if (!signedIn) return openAuthDialog('signin');
        if (p.liked) router.delete(route('community.unlike', p.id), reload);
        else router.post(route('community.like', p.id), {}, reload);
    };
    const remove = () => {
        if (window.confirm(t('community.card.delete_confirm'))) router.delete(route('community.destroy', p.id), reload);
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
function ReportDialog({ post, types, onClose }: { post: Post | null; types: string[]; onClose: () => void }) {
    const t = useT();
    return (
        <Shell open={post !== null} onClose={onClose} title={t('community.report.title')}>
            {post && <ReportForm key={post.id} post={post} types={types} onClose={onClose} />}
        </Shell>
    );
}

function ReportForm({ post, types, onClose }: { post: Post; types: string[]; onClose: () => void }) {
    const t = useT();
    const [sent, setSent] = useState(false);
    const form = useForm({ type: '', anonymous: false as boolean, description: '' });
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('community.report', post.id), { preserveScroll: true, only: ['posts'], onSuccess: () => setSent(true) });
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
