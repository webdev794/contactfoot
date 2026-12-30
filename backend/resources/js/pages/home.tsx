import { openAuthDialog } from '@/components/site/account-menu';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { useDataSaver } from '@/lib/data-saver';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { appUrl, firstName, initials, pagePath, type PageId } from '@/lib/site';
import { useUnread } from '@/lib/unread';
import { cn } from '@/lib/utils';
import { Head, Link } from '@inertiajs/react';
import { shortDate } from '@shared/i18n';
import { SERVICES } from '@shared/nav';

interface Counter {
    key: string;
    value: number;
    page: PageId;
    query?: Record<string, string | number>;
    percent?: boolean;
    /** Admins: the Ziggy name of the console tab where the work waits (Administration part 2b). */
    route?: string;
}

interface RecommendedOffer {
    id: number;
    /** Null on the "Latest offers" list (no match score for agents, scouts, admins...). */
    match: number | null;
    position: string | null;
    club: string;
    country: string;
    type: string;
    closes_at: string | null;
}

interface ClubOffer {
    id: number;
    position: string | null;
    type: string;
    country: string;
    closes_at: string | null;
    applications: number;
}

/** Which Home (HomeController): player/coach/guest, club/academy, admin, or other members (agents, scouts...). */
type HomeMode = 'candidate' | 'club' | 'admin' | 'member';

interface NextStep {
    key: string;
    params?: Record<string, number>;
    percent?: number;
    page: PageId;
    query?: Record<string, string | number>;
    /** Admins: the Ziggy name of the console tab where the work waits (Administration part 2b). */
    route?: string;
}

interface Props {
    stats: { open_offers: number; countries_covered: number; new_today: number };
    profile: { name: string; role: string; position: string | null; country: string | null } | null;
    mode: HomeMode;
    counters: Counter[];
    recommended: RecommendedOffer[];
    /** Why "Recommended" is empty (B45): passport missing/incomplete, or no open offer fits the age/profile. */
    recommendedEmpty: 'passport' | 'no_match' | null;
    clubOffers: ClubOffer[];
    /** The club has published before: "You have no open offers on the board." (no "yet"). */
    clubHasPosted: boolean;
    nextSteps: NextStep[];
}

const panel = 'rounded-[14px] border border-line bg-surface p-[18px]';
const stepClass = 'flex w-full items-center gap-3 py-2.5 text-start hover:text-pitch-2';

function StepText({ text }: { text: string }) {
    return (
        <>
            <span aria-hidden className="bg-sun size-2.5 flex-none rounded-full" />
            <span>{text}</span>
        </>
    );
}

/** Base-aware link to a menu page, with optional query (?saved=1). */
function pageHref(page: PageId, query?: Record<string, string | number>): string {
    const qs = query ? new URLSearchParams(Object.entries(query).map(([k, v]) => [k, String(v)])).toString() : '';
    return pagePath(page) + (qs ? `?${qs}` : '');
}

const btn = 'inline-flex min-h-11 items-center justify-center rounded-[10px] px-4 py-2.5 font-semibold';

/** Base-aware link that opens one offer on Opportunities, even outside the first page of results. */
const offerHref = (id: number) => route('opportunities', { offer: id });

export default function Home({ stats, profile, mode, counters, recommended, recommendedEmpty, clubOffers, clubHasPosted, nextSteps }: Props) {
    const isRecruiter = mode === 'club';
    const t = useT();
    const saver = useDataSaver();
    const { intl, number, percent } = useLocale();
    const label = useLabels();
    // The unread messages counter follows the bell's poll (lib/unread.ts).
    const unread = useUnread();

    const hero = (
        <SiteHero
            title={t('pages.home.title')}
            subtitle={t('pages.home.subtitle')}
            aside={
                <div className="flex flex-nowrap gap-4 sm:flex-wrap sm:gap-[22px]">
                    <HeroStat value={number(stats.open_offers)} label={t('home.stats.open_offers')} />
                    <HeroStat value={number(stats.countries_covered)} label={t('home.stats.countries_covered')} />
                    <HeroStat value={number(stats.new_today)} label={t('home.stats.new_today')} />
                </div>
            }
        />
    );

    const closes = (date: string | null) => (date ? `${t('home.closes')} ${shortDate(date, intl)}` : null);

    return (
        <SiteLayout hero={hero}>
            <Head title={t('nav.home')} />

            <div className="grid grid-cols-[minmax(0,1fr)] items-start gap-4 min-[900px]:grid-cols-[minmax(0,1.35fr)_minmax(0,1fr)]">
                {/* Data saver (decisions.md 2026-12-30): the smaller copy of the poster (720 px, ~50 KB instead of ~165 KB). */}
                <img
                    src={appUrl(saver ? '/images/home-poster-small.webp' : '/images/home-poster.webp')}
                    alt={t('home.poster_alt')}
                    width={1536}
                    height={1024}
                    className="block aspect-[3/2] w-full rounded-2xl bg-[#06311f] object-cover"
                />

                <div>
                    {/* Greeting card */}
                    <div className="border-line bg-surface flex flex-wrap items-center justify-between gap-4 rounded-[14px] border p-3.5">
                        <div className="grid grid-cols-[56px_minmax(0,1fr)] items-center gap-3">
                            <div
                                aria-hidden
                                className="bg-sun font-display grid size-14 place-items-center rounded-full text-2xl font-extrabold text-[#2b2000]"
                            >
                                {profile ? initials(profile.name) : 'CF'}
                            </div>
                            <div>
                                <h2 className="text-[30px]">{profile ? `${t('home.hello')} ${firstName(profile.name)}` : t('home.hello')}</h2>
                                <div className="text-mute flex flex-wrap gap-x-3 gap-y-1 text-sm">
                                    {profile ? (
                                        <>
                                            <span>{t(`roles.${profile.role}`)}</span>
                                            {profile.position && <span>{label.position(profile.position)}</span>}
                                            {profile.country && <span>{label.country(profile.country)}</span>}
                                        </>
                                    ) : (
                                        <span>{t('home.poster_alt')}</span>
                                    )}
                                </div>
                            </div>
                        </div>
                        <div className="flex flex-wrap gap-2.5">
                            <Link
                                href={isRecruiter ? pagePath('clubs') : pagePath('opportunities')}
                                className={cn(btn, 'bg-sun text-[#2b2000] hover:brightness-95')}
                            >
                                {isRecruiter ? t('home.search_talent') : t('home.see_offers')}
                            </Link>
                            {!profile && (
                                <button
                                    type="button"
                                    onClick={() => openAuthDialog('create')}
                                    className={cn(btn, 'border-line text-ink hover:border-pitch-2 border')}
                                >
                                    {t('home.create_account')}
                                </button>
                            )}
                        </div>
                    </div>

                    {/* Counters */}
                    <div className="mt-[22px] grid grid-cols-[repeat(auto-fit,minmax(150px,1fr))] gap-3 min-[900px]:grid-cols-2">
                        {counters.map((c) => (
                            <Link
                                key={c.key}
                                href={c.route ? route(c.route) : pageHref(c.page, c.query)}
                                className="border-line bg-surface hover:border-pitch-2 flex flex-col gap-0.5 rounded-[14px] border px-4 py-3.5"
                            >
                                <b className="font-display text-pitch-2 dark:text-sun text-4xl leading-none">
                                    {c.percent ? percent(c.value) : number(c.key === 'home.counters.unread_messages' ? unread.messages : c.value)}
                                </b>
                                <span className="text-mute text-sm">{t(c.key)}</span>
                            </Link>
                        ))}
                    </div>
                </div>
            </div>

            <div className="mt-[22px] grid grid-cols-[minmax(0,1fr)] items-start gap-[22px] min-[860px]:grid-cols-[minmax(0,2fr)_minmax(0,1fr)]">
                {/* Recommended offers (players, coaches, guests) · latest offers (admins, agents, scouts...) · a club's own offers */}
                <section className={panel}>
                    <div className="flex flex-wrap items-center justify-between gap-x-3">
                        <h2 className="text-2xl">
                            {mode === 'club' ? t('home.your_offers') : mode === 'candidate' ? t('home.recommended') : t('home.latest_offers')}
                        </h2>
                        {mode === 'club' && (
                            <Link
                                href={pagePath('club_offers')}
                                className="text-pitch-2 dark:text-sun inline-flex min-h-11 items-center text-sm font-semibold underline underline-offset-2"
                            >
                                {t('club_offers.manage')}
                            </Link>
                        )}
                    </div>
                    {mode === 'club' ? (
                        clubOffers.length === 0 ? (
                            <div className="border-line text-mute mt-3 rounded-xl border border-dashed p-[30px] text-center">
                                <p>{t(clubHasPosted ? 'home.your_offers_empty_again' : 'home.your_offers_empty')}</p>
                                <Link href={`${pagePath('club_offers')}?new=1`} className={cn(btn, 'bg-pitch hover:bg-pitch-2 mt-3 text-white')}>
                                    {t('club_offers.new')}
                                </Link>
                            </div>
                        ) : (
                            <ul>
                                {clubOffers.map((o) => (
                                    <li key={o.id} className="border-line border-t first:border-t-0">
                                        <Link
                                            href={route('club_offers', { offer: o.id })}
                                            className="group flex items-center justify-between gap-3 py-2.5"
                                        >
                                            <span className="min-w-0 break-words">
                                                <b className="group-hover:text-pitch-2">
                                                    {o.position ? label.position(o.position) : label.offerType(o.type)}
                                                </b>
                                                <br />
                                                <span className="text-mute text-sm">
                                                    {[label.country(o.country), label.offerType(o.type), closes(o.closes_at)]
                                                        .filter(Boolean)
                                                        .join(' · ')}
                                                </span>
                                            </span>
                                            <span className="text-pitch-2 dark:text-sun text-end text-sm font-semibold">
                                                {t('home.offer_applications', { count: o.applications })}
                                            </span>
                                        </Link>
                                    </li>
                                ))}
                            </ul>
                        )
                    ) : mode !== 'candidate' && recommended.length === 0 ? (
                        <div className="border-line text-mute mt-3 rounded-xl border border-dashed p-[30px] text-center">
                            {t('home.latest_empty')}
                        </div>
                    ) : recommended.length === 0 ? (
                        <div className="border-line text-mute mt-3 rounded-xl border border-dashed p-[30px] text-center">
                            {profile && recommendedEmpty === 'no_match' ? (
                                <>
                                    <p>{t('home.recommended_no_match')}</p>
                                    <p className="mt-2 flex flex-wrap justify-center gap-x-4 gap-y-1">
                                        {profile.role === 'player' && (
                                            <Link
                                                href={pagePath('virtual_trials')}
                                                className="text-pitch-2 dark:text-sun inline-flex min-h-11 items-center font-semibold underline underline-offset-2"
                                            >
                                                {t('nav.virtual_trials')}
                                            </Link>
                                        )}
                                        <Link
                                            href={pagePath('opportunities')}
                                            className="text-pitch-2 dark:text-sun inline-flex min-h-11 items-center font-semibold underline underline-offset-2"
                                        >
                                            {t('nav.opportunities')}
                                        </Link>
                                    </p>
                                </>
                            ) : profile ? (
                                <Link href={pagePath('passport')} className="hover:text-pitch-2">
                                    {t('home.recommended_empty')}
                                </Link>
                            ) : (
                                <button type="button" onClick={() => openAuthDialog('signin')} className="hover:text-pitch-2 min-h-11">
                                    {t('home.recommended_guest')}
                                </button>
                            )}
                        </div>
                    ) : (
                        <ul>
                            {recommended.map((o) => (
                                <li key={o.id} className="border-line border-t first:border-t-0">
                                    <Link href={offerHref(o.id)} className="group flex items-center gap-3 py-2.5">
                                        {o.match !== null && (
                                            <span className="font-display text-pitch-2 dark:text-sun text-2xl font-extrabold whitespace-nowrap">
                                                {percent(o.match)}
                                            </span>
                                        )}
                                        <span>
                                            <b className="group-hover:text-pitch-2">
                                                {o.position ? label.position(o.position) : label.offerType(o.type)} · {o.club}
                                            </b>
                                            <br />
                                            <span className="text-mute text-sm">
                                                {[label.country(o.country), label.offerType(o.type), closes(o.closes_at)].filter(Boolean).join(' · ')}
                                            </span>
                                        </span>
                                    </Link>
                                </li>
                            ))}
                        </ul>
                    )}
                </section>

                {/* Next steps */}
                <aside className={panel}>
                    <h2 className="text-2xl">{t('home.next_steps')}</h2>
                    {nextSteps.length === 0 ? (
                        <p className="text-mute mt-2 text-sm">{t('home.steps.all_done')}</p>
                    ) : (
                        <ul>
                            {nextSteps.map((s) => (
                                <li key={s.key} className="border-line border-t first:border-t-0">
                                    {s.key === 'home.steps.create_account' ? (
                                        <button type="button" onClick={() => openAuthDialog('create')} className={stepClass}>
                                            <StepText text={t(s.key, s.params)} />
                                        </button>
                                    ) : (
                                        <Link href={s.route ? route(s.route) : pageHref(s.page, s.query)} className={stepClass}>
                                            <StepText text={t(s.key, s.params) + (s.percent !== undefined ? ` (${percent(s.percent)})` : '')} />
                                        </Link>
                                    )}
                                </li>
                            ))}
                        </ul>
                    )}
                </aside>
            </div>

            {/* All services */}
            <h2 className="mt-[22px] text-[26px]">
                {t('home.all_services')} <span className="text-mute font-sans text-base font-normal">({number(SERVICES.length)})</span>
            </h2>
            <ul className="mt-3 grid grid-cols-[repeat(auto-fill,minmax(230px,1fr))] gap-2.5">
                {SERVICES.map((id, i) => {
                    const title = t(`nav.${id}`);
                    return (
                        <li key={id}>
                            <Link
                                href={pagePath(id)}
                                className="border-line bg-surface hover:border-pitch-2 flex h-full min-h-16 items-center gap-3 rounded-xl border p-3"
                            >
                                <span
                                    aria-hidden
                                    className={cn(
                                        'font-display dark:text-ink grid size-10 flex-none place-items-center rounded-full text-[17px] font-extrabold text-[#10201a]',
                                        i % 3 === 0 && 'bg-sun dark:text-[#10201a]',
                                        i % 3 === 2 && 'bg-soft',
                                    )}
                                >
                                    {initials(title)}
                                </span>
                                <span>
                                    <b className="font-semibold">{title}</b>
                                    <br />
                                    <span className="text-mute text-sm">{t(`services.${id}`)}</span>
                                </span>
                            </Link>
                        </li>
                    );
                })}
            </ul>
        </SiteLayout>
    );
}
