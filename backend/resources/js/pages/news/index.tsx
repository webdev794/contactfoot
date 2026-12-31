import { panel } from '@/components/network/directory';
import { ShowMore, useMorePages, withParams, type PageOrder } from '@/components/network/show-more';
import { ArticleCard, ArticleMeta, chip } from '@/components/news/article-meta';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { useLocale, useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { Head, Link } from '@inertiajs/react';
import { shortDate } from '@shared/i18n';
import { useMemo, useState } from 'react';

/** One match of the Scores panel (App\Services\Scores\ScoresProvider shape). */
interface Match {
    id: string;
    competition: string | null;
    home: string;
    away: string;
    home_score: number | null;
    away_score: number | null;
    /** codes/match_statuses.json */
    status: string;
    minute: number | null;
    kickoff_at: string | null;
    example: boolean;
}

interface Props {
    stats: { open_offers: number; countries_covered: number; new_today: number };
    /** The 60 newest articles. */
    articles: ArticleCard[];
    /** Where "Show older articles" goes on ("<published unix time>.<id>"), null when every article is on the page. */
    more: string | null;
    /** provider: "database" (scores entered by the Contactfoot team) or an outside data provider later. */
    scores: { provider: string; matches: Match[] };
    options: { categories: string[] };
}

/** Next to the lead article. */
const SIDE_COUNT = 5;

/** Newest first: publication time, then id ("<unix time>.<id>", NewsController::page). */
const newsOrder: PageOrder<ArticleCard> = {
    position: (a) => `${Math.floor(Date.parse(a.published_at ?? '') / 1000) || 0}.${a.id}`,
    before: (a, b) => {
        const [timeA, idA] = a.split('.').map(Number);
        const [timeB, idB] = b.split('.').map(Number);
        return timeA > timeB || (timeA === timeB && idA > idB);
    },
};

/** The official bodies' sites (as in the design). */
const SOURCES = [
    { name: 'FIFA', url: 'https://www.fifa.com/' },
    { name: 'CAF', url: 'https://www.cafonline.com/' },
    { name: 'UEFA', url: 'https://www.uefa.com/' },
];

export default function News({ stats, articles, more: older, scores, options }: Props) {
    const t = useT();
    const { number } = useLocale();
    const [category, setCategory] = useState('');
    // Each section loads its own older pages ('' = all sections), as Community's tabs.
    const pages = useMorePages(articles, older, newsOrder);
    const view = pages.view(category, (a) => !category || a.category === category);
    const shown = view.items;
    const [lead, ...rest] = shown;
    const side = rest.slice(0, SIDE_COUNT);
    const more = rest.slice(SIDE_COUNT);
    const hasExamples = pages.merged.some((a) => a.example) || scores.matches.some((m) => m.example);
    const loadMore = () => pages.load(category, (before) => withParams(route('news.older'), { before, category }));

    return (
        <SiteLayout
            hero={
                <SiteHero
                    title={t('pages.news.title')}
                    subtitle={t('news.subtitle')}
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
            <Head title={t('nav.news')} />

            <div
                role="group"
                aria-label={t('news.sections')}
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
                        {c ? t(`news_categories.${c}`) : t('news.tabs.all')}
                    </button>
                ))}
            </div>

            <div aria-live="polite" className="mt-6">
                {!lead ? (
                    <p className={cn(panel, 'text-mute text-center')}>
                        {articles.length === 0 ? t('news.empty.none') : view.end !== null ? t('news.more_pages.none_yet') : t('news.empty.filtered')}
                    </p>
                ) : (
                    <div className="grid gap-[18px] lg:grid-cols-[minmax(0,1.4fr)_minmax(0,1fr)]">
                        <LeadArticle article={lead} />
                        <div>
                            {side.length === 0 ? (
                                <p className="text-mute py-3">{t('news.no_other')}</p>
                            ) : (
                                <ul>
                                    {side.map((a) => (
                                        <li key={a.id}>
                                            <ArticleItem article={a} />
                                        </li>
                                    ))}
                                </ul>
                            )}
                        </div>
                    </div>
                )}
                {more.length > 0 && (
                    <section className="mt-6" aria-labelledby="news-more">
                        <h2 id="news-more" className="text-[24px]">
                            {t('news.more')}
                        </h2>
                        <ul className="mt-1 grid gap-x-[18px] md:grid-cols-2 lg:grid-cols-3">
                            {more.map((a) => (
                                <li key={a.id}>
                                    <ArticleItem article={a} />
                                </li>
                            ))}
                        </ul>
                    </section>
                )}
                <ShowMore
                    end={view.end}
                    shown={shown.length}
                    pages={pages}
                    onLoad={loadMore}
                    label={t('news.more_pages.show')}
                    none={t('news.more_pages.none')}
                />
            </div>

            <p className="text-mute mt-3 text-[13px]">{t('news.note')}</p>
            {hasExamples && <p className="text-mute mt-1 text-[13px]">{t('news.example_note')}</p>}

            <div className="mt-6 grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,25rem)]">
                <ScoresPanel scores={scores} />
                <aside className={panel} aria-labelledby="news-sources">
                    <h2 id="news-sources" className="text-[24px]">
                        {t('news.sources.title')}
                    </h2>
                    <ul className="mt-1">
                        {SOURCES.map((s) => (
                            <li key={s.name} className="border-line border-t first:border-t-0">
                                <a href={s.url} target="_blank" rel="noopener noreferrer" className="group flex items-center gap-3 py-2.5">
                                    <span
                                        aria-hidden
                                        className="bg-sun font-display flex size-10 flex-none items-center justify-center rounded-full text-[17px] font-extrabold text-[#10201a]"
                                    >
                                        {s.name[0]}
                                    </span>
                                    <span>
                                        <b className="group-hover:text-pitch-2 dark:group-hover:text-sun block">{s.name}</b>
                                        <span className="text-mute text-sm" dir="ltr">
                                            {s.url.replace('https://', '').replace(/\/$/, '')}
                                        </span>
                                    </span>
                                </a>
                            </li>
                        ))}
                    </ul>
                </aside>
            </div>
        </SiteLayout>
    );
}

function LeadArticle({ article: a }: { article: ArticleCard }) {
    return (
        <Link
            href={route('news.show', a.id)}
            className="bg-pitch group flex min-h-[300px] flex-col justify-end rounded-[14px] bg-[radial-gradient(circle_at_80%_20%,rgba(255,197,49,.35),transparent_40%)] p-6 text-white"
        >
            <ArticleMeta article={a} onDark />
            <h2 className="mt-1 text-[clamp(28px,3vw,40px)] break-words group-hover:underline" dir="auto">
                {a.title}
            </h2>
            {a.summary && (
                <p className="text-chalk mt-2 break-words" dir="auto">
                    {a.summary}
                </p>
            )}
        </Link>
    );
}

function ArticleItem({ article: a }: { article: ArticleCard }) {
    return (
        <Link href={route('news.show', a.id)} className="border-line group block border-b py-3">
            <ArticleMeta article={a} />
            <h3 className="group-hover:text-pitch-2 dark:group-hover:text-sun mt-0.5 font-sans text-[17px] font-semibold break-words" dir="auto">
                {a.title}
            </h3>
        </Link>
    );
}

function ScoresPanel({ scores }: { scores: Props['scores'] }) {
    const t = useT();
    const { intl } = useLocale();
    const time = useMemo(() => new Intl.DateTimeFormat(intl, { hour: '2-digit', minute: '2-digit' }), [intl]);

    const status = (m: Match) =>
        m.status === 'live'
            ? m.minute
                ? t('news.scores.live_minute', { minute: m.minute })
                : t('news.scores.status.live')
            : t(`news.scores.status.${m.status}`);

    return (
        <section className={panel} aria-labelledby="news-scores">
            <h2 id="news-scores" className="text-[24px]">
                {t('news.scores.title')}
            </h2>
            {scores.matches.length === 0 ? (
                <p className="text-mute border-line mt-1 border-t py-3">{t('news.scores.empty')}</p>
            ) : (
                <ul className="mt-1">
                    {scores.matches.map((m) => {
                        const kickoff = m.kickoff_at ? new Date(m.kickoff_at) : null;
                        const scored = m.home_score !== null && m.away_score !== null;
                        const meta = [m.competition, kickoff && m.status !== 'live' ? shortDate(kickoff, intl, { weekday: true }) : null]
                            .filter(Boolean)
                            .join(' · ');
                        return (
                            <li key={m.id} className="border-line border-t py-2.5">
                                <div className="grid grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)] items-center gap-3 sm:grid-cols-[minmax(0,1fr)_auto_minmax(0,1fr)_auto]">
                                    <span className="text-end break-words" dir="auto">
                                        {m.home}
                                    </span>
                                    <b
                                        className={cn(
                                            'font-display flex gap-0.5 text-[24px] leading-none whitespace-nowrap',
                                            m.status === 'live' && 'text-alert',
                                        )}
                                    >
                                        {scored ? (
                                            <>
                                                <span>{m.home_score}</span>
                                                <span aria-hidden>-</span>
                                                <span className="sr-only">:</span>
                                                <span>{m.away_score}</span>
                                            </>
                                        ) : (
                                            <span>{kickoff ? time.format(kickoff) : '–'}</span>
                                        )}
                                    </b>
                                    <span className="break-words" dir="auto">
                                        {m.away}
                                    </span>
                                    <span
                                        className={cn(
                                            'col-span-full justify-self-center rounded-full px-2.5 py-0.5 text-[12px] font-bold sm:col-span-1',
                                            m.status === 'live' ? 'bg-alert text-white' : 'bg-soft text-ink',
                                        )}
                                    >
                                        {status(m)}
                                    </span>
                                </div>
                                {(meta || m.example) && (
                                    <p className="text-mute mt-1 flex flex-wrap items-center justify-center gap-2 text-[12px]">
                                        {m.example && <span className={chip}>{t('news.example')}</span>}
                                        {meta && <span dir="auto">{meta}</span>}
                                    </p>
                                )}
                            </li>
                        );
                    })}
                </ul>
            )}
            <p className="text-mute mt-3 text-[13px]">{t(`news.scores.note.${scores.provider === 'database' ? 'database' : 'api'}`)}</p>
        </section>
    );
}
