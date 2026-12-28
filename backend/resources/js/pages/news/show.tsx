import { panel } from '@/components/network/directory';
import { ArticleCard, ArticleMeta } from '@/components/news/article-meta';
import { NewTabLink } from '@/components/site/new-tab-link';
import SiteLayout from '@/layouts/site-layout';
import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { Head, Link } from '@inertiajs/react';
import { ArrowLeft, ExternalLink, Info } from 'lucide-react';

interface Props {
    article: ArticleCard & {
        /** Plain text, shown as text (line breaks kept). */
        body: string | null;
        source_name: string | null;
        /** http(s) only (checked when the team saves the article). */
        source_url: string | null;
        /** False only for admins previewing a draft or hidden article. */
        published: boolean;
    };
    more: ArticleCard[];
}

/** Football › News and scores: one article written by the Contactfoot team. */
export default function NewsArticle({ article: a, more }: Props) {
    const t = useT();
    // Only http(s) links (also checked when saved): never a javascript: or data: link.
    const url = a.source_url && /^https?:\/\//i.test(a.source_url) ? a.source_url : null;
    const source = a.source_name ?? (url ? hostOf(url) : null);

    return (
        <SiteLayout>
            <Head title={a.title} />

            <Link href={route('news')} className="text-pitch-2 dark:text-sun inline-flex items-center gap-1.5 font-semibold hover:underline">
                <ArrowLeft className="size-4 rtl:rotate-180" aria-hidden />
                {t('news.all_news')}
            </Link>

            <div className="mt-4 grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,25rem)]">
                <article className={cn(panel, 'p-6')}>
                    {(!a.published || a.example) && (
                        <p className="bg-sun/30 mb-3 flex items-center gap-2 rounded-[10px] p-2.5 text-sm" role="note">
                            <Info className="size-4 flex-none" aria-hidden />
                            {!a.published ? t('news.not_published') : t('news.example_article')}
                        </p>
                    )}
                    <ArticleMeta article={a} />
                    <h1 className="mt-1 text-[clamp(28px,3.4vw,42px)] break-words" dir="auto">
                        {a.title}
                    </h1>
                    {a.summary && (
                        <p className="mt-2 text-lg font-semibold break-words" dir="auto">
                            {a.summary}
                        </p>
                    )}
                    {a.body && (
                        <p className="mt-4 break-words whitespace-pre-wrap" dir="auto">
                            {a.body}
                        </p>
                    )}
                    {source && (
                        <p className="text-mute border-line mt-5 border-t pt-3 text-sm">
                            {url ? (
                                <NewTabLink
                                    href={url}
                                    rel="noopener noreferrer nofollow"
                                    className="text-pitch-2 dark:text-sun inline-flex items-center gap-1 font-semibold underline underline-offset-2"
                                >
                                    {t('news.source', { source })}
                                    <ExternalLink className="size-3.5" aria-hidden />
                                </NewTabLink>
                            ) : (
                                t('news.source', { source })
                            )}
                        </p>
                    )}
                </article>

                <aside className={panel} aria-labelledby="news-more">
                    <h2 id="news-more" className="text-[24px]">
                        {t('news.more')}
                    </h2>
                    {more.length === 0 ? (
                        <p className="text-mute py-3">{t('news.no_other')}</p>
                    ) : (
                        <ul>
                            {more.map((m) => (
                                <li key={m.id}>
                                    <Link href={route('news.show', m.id)} className="border-line group block border-b py-3 last:border-b-0">
                                        <ArticleMeta article={m} />
                                        <h3
                                            className="group-hover:text-pitch-2 dark:group-hover:text-sun mt-0.5 font-sans text-base font-semibold break-words"
                                            dir="auto"
                                        >
                                            {m.title}
                                        </h3>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    )}
                </aside>
            </div>
        </SiteLayout>
    );
}

function hostOf(url: string): string {
    try {
        return new URL(url).hostname.replace(/^www\./, '');
    } catch {
        return url;
    }
}
