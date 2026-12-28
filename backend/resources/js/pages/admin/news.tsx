import { AdminShell, DecisionDialog, isolate, sub, tag, type AdminFrame, type DecisionDone } from '@/components/admin/admin-shell';
import { fieldLabel, linkBtn, panel } from '@/components/network/directory';
import { btnGhost, btnPitch, btnSun } from '@/components/opportunities/offer-card';
import { FieldError, inputClass } from '@/components/passport/fields';
import { NewTabLink } from '@/components/site/new-tab-link';
import { getJson } from '@/lib/http';
import { useLocale, useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { router } from '@inertiajs/react';
import * as Dialog from '@radix-ui/react-dialog';
import { isLocale, LOCALE_NAMES, relativeTime, shortDate } from '@shared/i18n';
import { FormEvent, ReactNode, useState } from 'react';

/**
 * Administration › News (part 2b, decisions.md 2026-12-24): the editor of Football › News and scores. The articles,
 * newest first, filtered by section and status; write one (saved as a draft or published at once), edit it, publish or
 * hide it (Admin\NewsController, NewsArticle model methods with audit_log). Fields as /news shows them: section, the
 * article's language, title, summary, plain-text body, an optional source (name and http(s) link) and versions in the
 * other site languages. A draft is previewed on its /news page (admins only).
 */
type Status = 'draft' | 'published' | 'hidden';

interface ArticleItem {
    id: number;
    version: string;
    status: Status;
    category: string;
    language: string;
    title: string;
    /** Languages of the versions the team wrote. */
    translations: string[];
    source_name: string | null;
    is_example: boolean;
    published_at: string | null;
    updated_at: string | null;
    author: string | null;
}

/** A type (not an interface), so the form data can be sent as it is. */
type Version = {
    title: string;
    summary: string;
    body: string;
};

/** The whole article, for the form (GET admin.news.article). */
interface Editing extends Version {
    id: number;
    version: string;
    status: Status;
    category: string;
    language: string;
    source_name: string;
    source_url: string;
    translations: Record<string, Version>;
    is_example: boolean;
}

interface Options {
    categories: string[];
    statuses: Status[];
    languages: string[];
    maxTitle: number;
    maxSummary: number;
    maxBody: number;
    maxSourceName: number;
    maxSourceUrl: number;
    maxList: number;
}

interface Props extends AdminFrame {
    articles: ArticleItem[];
    total: number;
    filters: { category: string | null; status: Status | null };
    options: Options;
}

type FormData = Version & { category: string; language: string; source_name: string; source_url: string; translations: Record<string, Version> };

const statusTag: Record<Status, string> = {
    draft: 'bg-soft',
    published: 'bg-mint text-[#0b5d3b]',
    hidden: 'bg-alert/15 text-alert',
};

const languageName = (code: string) => (isLocale(code) ? LOCALE_NAMES[code] : code);

export default function AdminNews(props: Props) {
    const t = useT();
    const { number, intl, locale } = useLocale();
    const { articles, total, filters, options } = props;
    // The form: a new article (id null) or the one loaded for editing.
    const [form, setForm] = useState<{ article: Editing | null } | null>(null);
    const [loading, setLoading] = useState<number | null>(null);
    const [pending, setPending] = useState<{ article: ArticleItem; action: 'publish' | 'hide' } | null>(null);
    const [errors, setErrors] = useState<Record<string, string>>({});

    const filter = (next: Partial<Props['filters']>) => {
        const query = { ...filters, ...next };
        router.get(
            route('admin.news', Object.fromEntries(Object.entries(query).filter(([, v]) => v))),
            {},
            { preserveScroll: true, preserveState: true },
        );
    };

    const edit = async (a: ArticleItem) => {
        setLoading(a.id);
        setErrors((e) => ({ ...e, [`article-${a.id}`]: '' }));
        try {
            setForm({ article: await getJson<Editing>(route('admin.news.article', { article: a.id })) });
        } catch {
            setErrors((e) => ({ ...e, [`article-${a.id}`]: 'admin.errors.changed' }));
        } finally {
            setLoading(null);
        }
    };

    /** Publish or hide (a confirmation): anything refused (changed meanwhile) shows on the article. */
    const send = (p: NonNullable<typeof pending>, done: DecisionDone) => {
        const key = `article-${p.article.id}`;
        setErrors((e) => ({ ...e, [key]: '' }));
        router.post(
            route(p.action === 'publish' ? 'admin.news.publish' : 'admin.news.hide', { article: p.article.id }),
            { version: p.article.version },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => done.onSuccess(),
                onError: (e) => {
                    done.onSuccess();
                    setErrors((all) => ({ ...all, [key]: e.article ?? Object.values(e)[0] ?? 'admin.errors.changed' }));
                },
                onFinish: () => done.onFinish(),
            },
        );
    };

    return (
        <AdminShell tab="news" frame={props}>
            <section className={cn(panel, 'flex flex-wrap items-start justify-between gap-3')} aria-labelledby="admin-news-title">
                <div className="min-w-0 flex-1 basis-80">
                    <h2 id="admin-news-title" className={sub}>
                        {t('admin.news.title')} ({number(total)})
                    </h2>
                    <p className="text-mute mt-1 max-w-[80ch] text-sm">{t('admin.news.intro')}</p>
                </div>
                <button type="button" className={btnSun} onClick={() => setForm({ article: null })}>
                    {t('admin.news.write')}
                </button>
            </section>

            <div className="mt-4 flex flex-wrap gap-3">
                <label className={cn(fieldLabel, 'min-w-0 flex-1 basis-48 sm:flex-none')}>
                    {t('news.sections')}
                    <select className={inputClass} value={filters.category ?? ''} onChange={(e) => filter({ category: e.target.value || null })}>
                        <option value="">{t('news.tabs.all')}</option>
                        {options.categories.map((c) => (
                            <option key={c} value={c}>
                                {t(`news_categories.${c}`)}
                            </option>
                        ))}
                    </select>
                </label>
                <label className={cn(fieldLabel, 'min-w-0 flex-1 basis-48 sm:flex-none')}>
                    {t('admin.news.status_label')}
                    <select
                        className={inputClass}
                        value={filters.status ?? ''}
                        onChange={(e) => filter({ status: (e.target.value || null) as Status | null })}
                    >
                        <option value="">{t('news.tabs.all')}</option>
                        {options.statuses.map((s) => (
                            <option key={s} value={s}>
                                {t(`admin.news.status.${s}`)}
                            </option>
                        ))}
                    </select>
                </label>
            </div>

            <div className="mt-4" aria-live="polite">
                {articles.length === 0 ? (
                    <p className={cn(panel, 'text-mute')}>
                        {filters.category || filters.status ? t('admin.news.none_filtered') : t('admin.news.none')}
                    </p>
                ) : (
                    <ul className="flex flex-col gap-3">
                        {articles.map((a) => {
                            const titleId = `admin-article-${a.id}`;
                            return (
                                <li key={a.id}>
                                    <article className={cn(panel, 'flex flex-col gap-2')} aria-labelledby={titleId}>
                                        <p className="flex flex-wrap items-center gap-2">
                                            <span className={cn(tag, statusTag[a.status])}>{t(`admin.news.status.${a.status}`)}</span>
                                            {a.is_example && <span className={tag}>{t('news.example')}</span>}
                                            <span className="text-mute text-sm">
                                                {t(`news_categories.${a.category}`)} · {languageName(a.language)}
                                            </span>
                                        </p>
                                        <h3 id={titleId} className="text-[19px] leading-tight break-words" dir="auto">
                                            {a.title}
                                        </h3>
                                        <p className="text-mute text-sm break-words">
                                            {[
                                                a.published_at
                                                    ? t('admin.news.published_on', { date: shortDate(a.published_at, intl) })
                                                    : t('admin.news.never_published'),
                                                a.updated_at ? t('admin.news.updated', { when: relativeTime(a.updated_at, locale) }) : '',
                                                a.author ? t('admin.news.by', { name: isolate(a.author) }) : '',
                                                a.translations.length > 0
                                                    ? t('admin.news.versions', { languages: a.translations.map(languageName).join(', ') })
                                                    : '',
                                                a.source_name ? t('news.source', { source: isolate(a.source_name) }) : '',
                                            ]
                                                .filter(Boolean)
                                                .join(' · ')}
                                        </p>
                                        <FieldError message={errors[`article-${a.id}`] || undefined} />
                                        <div className="flex flex-wrap items-center gap-2">
                                            <button
                                                type="button"
                                                className={btnGhost}
                                                aria-describedby={titleId}
                                                disabled={loading === a.id}
                                                onClick={() => edit(a)}
                                            >
                                                {t('admin.news.edit')}
                                            </button>
                                            {a.status === 'published' ? (
                                                <button
                                                    type="button"
                                                    className={btnGhost}
                                                    aria-describedby={titleId}
                                                    onClick={() => setPending({ article: a, action: 'hide' })}
                                                >
                                                    {t('admin.news.hide')}
                                                </button>
                                            ) : (
                                                <button
                                                    type="button"
                                                    className={btnPitch}
                                                    aria-describedby={titleId}
                                                    onClick={() => setPending({ article: a, action: 'publish' })}
                                                >
                                                    {t('admin.news.publish')}
                                                </button>
                                            )}
                                            <NewTabLink
                                                href={route('news.show', a.id)}
                                                rel="noopener"
                                                className={cn(linkBtn, 'inline-flex min-h-11 items-center px-2')}
                                                aria-describedby={titleId}
                                            >
                                                {a.status === 'published' ? t('admin.news.open') : t('admin.news.preview')}
                                            </NewTabLink>
                                        </div>
                                    </article>
                                </li>
                            );
                        })}
                    </ul>
                )}
                {total > articles.length && <p className="text-mute mt-2 text-sm">{t('admin.news.first', { shown: number(options.maxList) })}</p>}
            </div>

            <ArticleDialog
                key={form ? (form.article?.id ?? 'new') : 'closed'}
                open={form !== null}
                article={form?.article ?? null}
                options={options}
                onClose={() => setForm(null)}
            />

            <DecisionDialog
                open={pending !== null}
                title={pending ? t(`admin.news.${pending.action}_title`, { title: isolate(pending.article.title) }) : ''}
                text={pending ? t(`admin.news.${pending.action}_text`) : ''}
                confirmLabel={pending ? t(`admin.news.${pending.action}`) : ''}
                danger={pending?.action === 'hide'}
                limits={{ minReason: 0, maxReason: 0 }}
                onSubmit={(_reason, done) => pending && send(pending, done)}
                onClose={() => setPending(null)}
            />
        </AdminShell>
    );
}

function emptyForm(language: string): FormData {
    return { category: '', language, title: '', summary: '', body: '', source_name: '', source_url: '', translations: {} };
}

/** Write or edit an article. Versions in other languages are optional (a version needs at least its title). */
function ArticleDialog({ open, article, options, onClose }: { open: boolean; article: Editing | null; options: Options; onClose: () => void }) {
    const t = useT();
    const { number, locale } = useLocale();
    const [data, setData] = useState<FormData>(() =>
        article
            ? {
                  category: article.category,
                  language: article.language,
                  title: article.title,
                  summary: article.summary,
                  body: article.body,
                  source_name: article.source_name,
                  source_url: article.source_url,
                  translations: article.translations,
              }
            : emptyForm(locale),
    );
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    const set = <K extends keyof FormData>(key: K, value: FormData[K]) => setData((d) => ({ ...d, [key]: value }));
    const setVersion = (lang: string, key: keyof Version, value: string) =>
        setData((d) => ({
            ...d,
            translations: { ...d.translations, [lang]: { ...(d.translations[lang] ?? { title: '', summary: '', body: '' }), [key]: value } },
        }));
    const others = options.languages.filter((l) => l !== data.language);
    const filled = (v: Version | undefined) => !!v && (v.title.trim() !== '' || v.summary.trim() !== '' || v.body.trim() !== '');

    const submit = (publish: boolean) => (e?: FormEvent) => {
        e?.preventDefault();
        setBusy(true);
        setErrors({});
        // The version in the article's own language is the article itself; empty versions are not sent.
        const translations = Object.fromEntries(Object.entries(data.translations).filter(([lang, v]) => lang !== data.language && filled(v)));
        const payload = { ...data, translations, ...(article ? { version: article.version } : { publish }) };
        router.post(article ? route('admin.news.update', { article: article.id }) : route('admin.news.store'), payload, {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => onClose(),
            onError: (errs) => setErrors(errs),
            onFinish: () => setBusy(false),
        });
    };

    const count = (value: string, max: number) => (
        <span className="text-mute text-[13px] font-normal">{t('admin.reason.count', { count: number(value.length), max: number(max) })}</span>
    );
    // Errors the fields don't show (a version in a language not offered, changed meanwhile).
    const general = errors.article ?? errors.translations;

    return (
        <Dialog.Root open={open} onOpenChange={(o) => !o && onClose()}>
            <Dialog.Portal>
                <Dialog.Overlay className="fixed inset-0 z-50 bg-[rgba(5,20,12,.6)]" />
                <Dialog.Content
                    aria-describedby={undefined}
                    className="bg-surface text-ink fixed top-1/2 left-1/2 z-50 max-h-[92vh] w-[min(760px,94vw)] -translate-x-1/2 -translate-y-1/2 overflow-y-auto rounded-2xl p-[22px] shadow-xl"
                >
                    <Dialog.Title className="font-display text-[28px] leading-tight font-extrabold break-words">
                        {article ? t('admin.news.edit_title') : t('admin.news.write_title')}
                    </Dialog.Title>
                    <p className="text-mute mt-1.5 text-sm">{t('admin.news.form_intro')}</p>
                    <form onSubmit={submit(false)} className="mt-4 flex flex-col gap-3" noValidate>
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <label className={fieldLabel}>
                                {t('news.sections')}
                                <select
                                    className={inputClass}
                                    value={data.category}
                                    onChange={(e) => set('category', e.target.value)}
                                    required
                                    aria-invalid={!!errors.category}
                                >
                                    <option value="">{t('agents.edit.choose')}</option>
                                    {options.categories.map((c) => (
                                        <option key={c} value={c}>
                                            {t(`news_categories.${c}`)}
                                        </option>
                                    ))}
                                </select>
                                <FieldError message={errors.category} />
                            </label>
                            <label className={fieldLabel}>
                                {t('admin.news.language')}
                                <select
                                    className={inputClass}
                                    value={data.language}
                                    onChange={(e) => set('language', e.target.value)}
                                    required
                                    aria-invalid={!!errors.language}
                                >
                                    {options.languages.map((l) => (
                                        <option key={l} value={l}>
                                            {languageName(l)}
                                        </option>
                                    ))}
                                </select>
                                <FieldError message={errors.language} />
                            </label>
                        </div>
                        <VersionFields
                            value={data}
                            errors={errors}
                            prefix=""
                            options={options}
                            onChange={(key, value) => set(key, value)}
                            count={count}
                            required
                        />
                        <div className="grid grid-cols-1 gap-3 sm:grid-cols-2">
                            <label className={fieldLabel}>
                                <span className="flex flex-wrap justify-between gap-2">
                                    {t('admin.news.source_name')} {count(data.source_name, options.maxSourceName)}
                                </span>
                                <input
                                    className={inputClass}
                                    value={data.source_name}
                                    maxLength={options.maxSourceName}
                                    dir="auto"
                                    onChange={(e) => set('source_name', e.target.value)}
                                    aria-invalid={!!errors.source_name}
                                />
                                <FieldError message={errors.source_name} />
                            </label>
                            <label className={fieldLabel}>
                                {t('admin.news.source_url')}
                                <input
                                    className={inputClass}
                                    type="url"
                                    inputMode="url"
                                    dir="ltr"
                                    placeholder="https://"
                                    value={data.source_url}
                                    maxLength={options.maxSourceUrl}
                                    onChange={(e) => set('source_url', e.target.value)}
                                    aria-invalid={!!errors.source_url}
                                />
                                <FieldError message={errors.source_url} />
                            </label>
                        </div>

                        <fieldset className="border-line mt-1 rounded-[10px] border p-3">
                            <legend className="px-1 text-sm font-semibold">{t('admin.news.versions_title')}</legend>
                            <p className="text-mute text-[13px]">{t('admin.news.versions_hint')}</p>
                            {others.map((lang) => {
                                const v = data.translations[lang] ?? { title: '', summary: '', body: '' };
                                const hasError = Object.keys(errors).some((k) => k.startsWith(`translations.${lang}.`));
                                return (
                                    <details key={lang} className="border-line mt-2 border-t pt-2" open={filled(v) || hasError}>
                                        <summary className="flex min-h-11 cursor-pointer items-center gap-2 font-semibold">
                                            {languageName(lang)}
                                            {filled(v) && <span className={tag}>{t('admin.news.version_written')}</span>}
                                        </summary>
                                        <div className="mt-2 flex flex-col gap-3">
                                            <VersionFields
                                                value={v}
                                                errors={errors}
                                                prefix={`translations.${lang}.`}
                                                options={options}
                                                onChange={(key, value) => setVersion(lang, key, value)}
                                                count={count}
                                            />
                                        </div>
                                    </details>
                                );
                            })}
                        </fieldset>

                        <FieldError message={general} />
                        <div className="mt-2 flex flex-wrap justify-end gap-2.5">
                            <Dialog.Close type="button" className={btnGhost}>
                                {t('admin.cancel')}
                            </Dialog.Close>
                            {article ? (
                                <button type="submit" disabled={busy} className={btnSun}>
                                    {t('admin.news.save')}
                                </button>
                            ) : (
                                <>
                                    <button type="submit" disabled={busy} className={btnGhost}>
                                        {t('admin.news.save_draft')}
                                    </button>
                                    <button type="button" disabled={busy} className={btnSun} onClick={() => submit(true)()}>
                                        {t('admin.news.save_publish')}
                                    </button>
                                </>
                            )}
                        </div>
                    </form>
                </Dialog.Content>
            </Dialog.Portal>
        </Dialog.Root>
    );
}

/** Title, summary and text of the article or of one of its versions (prefix: "translations.<lang>." for a version). */
function VersionFields({
    value,
    errors,
    prefix,
    options,
    onChange,
    count,
    required = false,
}: {
    value: Version;
    errors: Record<string, string>;
    prefix: string;
    options: Options;
    onChange: (key: keyof Version, value: string) => void;
    count: (value: string, max: number) => ReactNode;
    required?: boolean;
}) {
    const t = useT();
    return (
        <>
            <label className={fieldLabel}>
                <span className="flex flex-wrap justify-between gap-2">
                    {t('admin.news.field_title')} {count(value.title, options.maxTitle)}
                </span>
                <input
                    className={inputClass}
                    value={value.title}
                    maxLength={options.maxTitle}
                    dir="auto"
                    required={required}
                    onChange={(e) => onChange('title', e.target.value)}
                    aria-invalid={!!errors[`${prefix}title`]}
                />
                <FieldError message={errors[`${prefix}title`]} />
            </label>
            <label className={fieldLabel}>
                <span className="flex flex-wrap justify-between gap-2">
                    {t('admin.news.field_summary')} {count(value.summary, options.maxSummary)}
                </span>
                <textarea
                    className={cn(inputClass, 'min-h-20')}
                    value={value.summary}
                    maxLength={options.maxSummary}
                    rows={2}
                    dir="auto"
                    onChange={(e) => onChange('summary', e.target.value)}
                    aria-invalid={!!errors[`${prefix}summary`]}
                />
                <FieldError message={errors[`${prefix}summary`]} />
            </label>
            <label className={fieldLabel}>
                <span className="flex flex-wrap justify-between gap-2">
                    {t('admin.news.field_body')} {count(value.body, options.maxBody)}
                </span>
                <textarea
                    className={cn(inputClass, 'min-h-40')}
                    value={value.body}
                    maxLength={options.maxBody}
                    rows={8}
                    dir="auto"
                    onChange={(e) => onChange('body', e.target.value)}
                    aria-invalid={!!errors[`${prefix}body`]}
                />
                <FieldError message={errors[`${prefix}body`]} />
            </label>
        </>
    );
}
