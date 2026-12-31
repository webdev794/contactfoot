import { LicenceBadge, linkBtn, panel } from '@/components/network/directory';
import { ArticleCard, ArticleMeta, chip } from '@/components/news/article-meta';
import { btnSun } from '@/components/opportunities/offer-card';
import { openAuthDialog } from '@/components/site/account-menu';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { initials, pagePath } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Head, Link } from '@inertiajs/react';
import { otherYear, shortDate } from '@shared/i18n';
import { ReactNode, useMemo } from 'react';

/** An open offer marked "women's football" by its club (Offer::publiclyVisible). */
interface WomensOffer {
    id: number;
    club: string | null;
    role: string;
    position: string | null;
    type: string;
    country: string;
    city: string | null;
    level: string | null;
    league: string | null;
    /** Y-m-d */
    deadline: string | null;
}

/** A women's football passport in the talent search: only sent to members of a verified club. */
interface WomensPlayer {
    name: string;
    position: string | null;
    age: number | null;
    minor: boolean;
    country: string | null;
}

/** A coach listed on Network › Coaches who coaches in women's football (declared). */
interface WomensCoach {
    name: string;
    country: string | null;
    licence: string | null;
    licence_checked: boolean;
    /** The Contactfoot team could not confirm the licence (Administration page). */
    licence_not_confirmed: boolean;
    speciality: string | null;
    availability_status: string | null;
}

interface WomensTrialDay {
    id: number;
    title: string;
    city: string;
    country: string;
    date: string | null;
    time: string | null;
    club: string | null;
    example: boolean;
}

/** A listed scholarship marked women's football by its club or the Contactfoot team (Scholarship::publiclyVisible). */
interface WomensScholarship {
    id: number;
    institution: string;
    /** The club or academy that posted it, null when Contactfoot lists it. */
    club: string | null;
    country: string;
    level: string;
    funding: string;
    /** Y-m-d */
    deadline: string;
    example: boolean;
}

/**
 * A sponsor programme its sponsor marked "Women's football programme", as players read it on Network › Sponsors (listed,
 * texts approved by the Contactfoot team). Everything is declared by the sponsor; players apply on Sponsors.
 */
interface WomensSponsor {
    name: string;
    /** codes/sponsor_kinds.json */
    kind: string;
    country: string;
    /** What players get. */
    offer: string;
    /** The Contactfoot team checked the profile (Administration page). */
    checked: boolean;
    /** The Contactfoot team could not confirm the profile. */
    not_confirmed: boolean;
}

type Viewer = { mode: 'guest' | 'recruiter' | 'other' } | { mode: 'player'; womens: boolean; counted: boolean };

interface Props {
    stats: { open_offers: number; countries_covered: number; new_today: number };
    counts: { offers: number; players: number; coaches: number };
    offers: WomensOffer[];
    /** null: not shown to this viewer (names are for verified clubs only). */
    players: WomensPlayer[] | null;
    coaches: WomensCoach[];
    trialDays: WomensTrialDay[];
    scholarships: WomensScholarship[];
    sponsors: WomensSponsor[];
    news: ArticleCard[];
    viewer: Viewer;
}

const avatar = 'bg-sun font-display flex size-10 flex-none items-center justify-center rounded-full text-[15px] font-extrabold text-[#2b2000]';
const rowLink = 'group flex items-center gap-3 py-2.5';
const rowTitle = 'group-hover:text-pitch-2 dark:group-hover:text-sun block font-semibold break-words';
const listItem = 'border-line border-t first:border-t-0';
const minorTag = 'inline-flex items-center rounded-full bg-alert px-2 py-0.5 text-[12px] font-semibold text-white';

export default function WomensFootball(props: Props) {
    const { stats, counts, viewer } = props;
    const t = useT();
    const { number } = useLocale();

    const kpis: [string, number, string][] = [
        ['womens.kpi.offers', counts.offers, 'wf-offers'],
        ['womens.kpi.players', counts.players, 'wf-players'],
        ['womens.kpi.coaches', counts.coaches, 'wf-coaches'],
    ];

    return (
        <SiteLayout
            hero={
                <SiteHero
                    title={t('pages.womens_football.title')}
                    subtitle={t('pages.womens_football.subtitle')}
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
            <Head title={t('nav.womens_football')} />

            <ul className="grid gap-3 sm:grid-cols-3">
                {kpis.map(([key, value, anchor]) => (
                    <li key={key}>
                        <a href={`#${anchor}`} className={cn(panel, 'hover:border-pitch-2 block h-full')}>
                            <b className="font-display text-pitch dark:text-sun block text-[34px] leading-none">{number(value)}</b>
                            <span className="text-mute text-sm">{t(key, { count: value })}</span>
                        </a>
                    </li>
                ))}
            </ul>

            {/* grid-cols-1: below lg the column may shrink, so a long word in a name wraps instead of widening the page (B140). */}
            <div className="mt-6 grid grid-cols-1 items-start gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,25rem)]">
                <OffersPanel offers={props.offers} total={counts.offers} />
                <PlayersPanel players={props.players} total={counts.players} viewer={viewer} />
            </div>

            <div className="mt-5 grid grid-cols-1 items-start gap-5 lg:grid-cols-2">
                <CoachesPanel coaches={props.coaches} total={counts.coaches} />
                <TrialDaysPanel days={props.trialDays} />
            </div>

            <div className="mt-5 grid grid-cols-1 items-start gap-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,25rem)]">
                <NewsPanel news={props.news} />
                <MorePanel scholarships={props.scholarships} sponsors={props.sponsors} />
            </div>

            <p className="text-mute mt-4 text-[13px]">{t('womens.note')}</p>
        </SiteLayout>
    );
}

function Panel({ id, title, children, footer }: { id: string; title: string; children: ReactNode; footer?: ReactNode }) {
    return (
        <section id={id} className={cn(panel, 'scroll-mt-24')} aria-labelledby={`${id}-title`}>
            <h2 id={`${id}-title`} className="text-[24px]">
                {title}
            </h2>
            <div className="mt-1">{children}</div>
            {footer && <div className="mt-2">{footer}</div>}
        </section>
    );
}

const Empty = ({ text }: { text: string }) => <p className="text-mute py-3">{text}</p>;

/** "Shown: first 20 of 34" when a list is cut. */
function More({ shown, total }: { shown: number; total: number }) {
    const t = useT();
    return shown < total ? <p className="text-mute mt-1 text-[13px]">{t('womens.shown', { shown, total })}</p> : null;
}

function OffersPanel({ offers, total }: { offers: WomensOffer[]; total: number }) {
    const t = useT();
    const label = useLabels();
    const { intl } = useLocale();

    return (
        <Panel
            id="wf-offers"
            title={t('womens.offers.title')}
            footer={
                <Link href={`${pagePath('opportunities')}?womens=1`} className={linkBtn}>
                    {t('womens.offers.all')}
                </Link>
            }
        >
            {offers.length === 0 ? (
                <Empty text={t('womens.offers.empty')} />
            ) : (
                <ul>
                    {offers.map((o) => {
                        const title = [label.position(o.position) || label.offerType(o.type), o.club].filter(Boolean).join(' · ');
                        const meta = [
                            o.city ? `${o.city}, ${label.country(o.country)}` : label.country(o.country),
                            o.league || label.level(o.level),
                            label.offerType(o.type),
                            o.deadline ? `${t('opportunities.closes')} ${shortDate(o.deadline, intl)}` : null,
                        ].filter((v, i, all): v is string => !!v && all.indexOf(v) === i); // "Academy · Academy" once
                        return (
                            <li key={o.id} className={listItem}>
                                <Link href={route('opportunities', { offer: o.id })} className={rowLink}>
                                    <span aria-hidden className={avatar}>
                                        {initials(o.club ?? '')}
                                    </span>
                                    <span className="min-w-0">
                                        <b className={rowTitle} dir="auto">
                                            {title}
                                        </b>
                                        <span className="text-mute block text-sm break-words">{meta.join(' · ')}</span>
                                    </span>
                                </Link>
                            </li>
                        );
                    })}
                </ul>
            )}
            <More shown={offers.length} total={total} />
        </Panel>
    );
}

function PlayersPanel({ players, total, viewer }: { players: WomensPlayer[] | null; total: number; viewer: Viewer }) {
    const t = useT();
    const label = useLabels();

    return (
        <aside id="wf-players" className={cn(panel, 'scroll-mt-24')} aria-labelledby="wf-players-title">
            <h2 id="wf-players-title" className="text-[24px]">
                {t('womens.players.title')}
            </h2>
            {players === null ? (
                <p className="text-mute mt-1 text-sm">{t('womens.players.clubs_only', { count: total })}</p>
            ) : players.length === 0 ? (
                <Empty text={t('womens.players.empty')} />
            ) : (
                <>
                    <ul className="mt-1">
                        {players.map((p, i) => (
                            <li key={i} className={cn(listItem, 'flex items-center gap-3 py-2.5')}>
                                <span aria-hidden className={avatar}>
                                    {initials(p.name)}
                                </span>
                                <span className="min-w-0">
                                    <b className="block font-semibold break-words" dir="auto">
                                        {p.name}
                                    </b>
                                    <span className="text-mute block text-sm">
                                        {[
                                            label.position(p.position),
                                            p.age !== null ? t('talent.card.age', { count: p.age }) : null,
                                            label.country(p.country),
                                        ]
                                            .filter(Boolean)
                                            .join(' · ')}
                                    </span>
                                    {p.minor && <span className={cn(minorTag, 'mt-1')}>{t('talent.card.minor')}</span>}
                                </span>
                            </li>
                        ))}
                    </ul>
                    <More shown={players.length} total={total} />
                </>
            )}

            {viewer.mode === 'recruiter' && (
                <Link href={route('clubs', { sex: 'female' })} className={cn(btnSun, 'mt-4 w-full')}>
                    {t('womens.players.search')}
                </Link>
            )}
            {viewer.mode === 'guest' && (
                <button type="button" onClick={() => openAuthDialog('create', 'player')} className={cn(btnSun, 'mt-4 w-full')}>
                    {t('womens.players.create')}
                </button>
            )}
            {viewer.mode === 'player' && (
                <>
                    <p className="bg-soft mt-3 rounded-[10px] p-2.5 text-sm">
                        {viewer.counted
                            ? t('womens.players.me_counted')
                            : viewer.womens
                              ? t('womens.players.me_hidden')
                              : t('womens.players.me_choose')}
                    </p>
                    <Link href={pagePath('passport')} className={cn(btnSun, 'mt-3 w-full')}>
                        {t('womens.players.passport')}
                    </Link>
                </>
            )}
        </aside>
    );
}

function CoachesPanel({ coaches, total }: { coaches: WomensCoach[]; total: number }) {
    const t = useT();
    const label = useLabels();

    return (
        <Panel
            id="wf-coaches"
            title={t('womens.coaches.title')}
            footer={
                <Link href={pagePath('coaches')} className={linkBtn}>
                    {t('womens.coaches.all')}
                </Link>
            }
        >
            {coaches.length === 0 ? (
                <Empty text={t('womens.coaches.empty')} />
            ) : (
                <ul>
                    {coaches.map((c, i) => (
                        <li key={i} className={cn(listItem, 'flex items-start gap-3 py-2.5')}>
                            <span aria-hidden className={avatar}>
                                {initials(c.name)}
                            </span>
                            <span className="min-w-0">
                                <b className="block font-semibold break-words" dir="auto">
                                    {c.name}
                                </b>
                                <span className="text-mute block text-sm break-words">
                                    {[
                                        label.position(c.speciality),
                                        label.country(c.country),
                                        c.licence ? t('coaches.card.licence', { licence: c.licence }) : null,
                                        c.availability_status ? t(`coach_availability.${c.availability_status}`) : null,
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </span>
                                {c.licence && (
                                    <span className="mt-1 block">
                                        <LicenceBadge checked={c.licence_checked} notConfirmed={c.licence_not_confirmed} />
                                    </span>
                                )}
                            </span>
                        </li>
                    ))}
                </ul>
            )}
            <More shown={coaches.length} total={total} />
        </Panel>
    );
}

function TrialDaysPanel({ days }: { days: WomensTrialDay[] }) {
    const t = useT();
    const label = useLabels();
    const { intl } = useLocale();
    const dates = useMemo(() => {
        const day = new Intl.DateTimeFormat(intl, { day: 'numeric' });
        const month = new Intl.DateTimeFormat(intl, { month: 'short' });
        const full = new Intl.DateTimeFormat(intl, { weekday: 'short', day: 'numeric', month: 'short', year: 'numeric' });
        const at = (d: string) => new Date(`${d}T12:00:00`);
        return { day: (d: string) => day.format(at(d)), month: (d: string) => month.format(at(d)), full: (d: string) => full.format(at(d)) };
    }, [intl]);

    return (
        <Panel
            id="wf-trial-days"
            title={t('womens.trial_days.title')}
            footer={
                <Link href={pagePath('trial_days')} className={linkBtn}>
                    {t('womens.trial_days.all')}
                </Link>
            }
        >
            {days.length === 0 ? (
                <Empty text={t('womens.trial_days.empty')} />
            ) : (
                <ul>
                    {days.map((d) => (
                        <li key={d.id} className={listItem}>
                            <Link href={route('trial_days', { event: d.id })} className={cn(rowLink, 'items-start')}>
                                <span className="text-pitch dark:text-sun min-w-12 flex-none text-center whitespace-nowrap" aria-hidden>
                                    <b className="font-display block text-[30px] leading-none">{d.date ? dates.day(d.date) : ''}</b>
                                    <span className="font-display text-ink text-[15px] font-bold">{d.date ? dates.month(d.date) : ''}</span>
                                    {d.date && otherYear(d.date, intl) && (
                                        <span className="text-mute block text-[12px] font-semibold">{otherYear(d.date, intl)}</span>
                                    )}
                                </span>
                                <span className="min-w-0">
                                    <b className={rowTitle} dir="auto">
                                        {d.city} · {d.title}
                                    </b>
                                    <span className="text-mute flex flex-wrap gap-x-3 text-sm">
                                        {d.date && <span className="sr-only">{dates.full(d.date)}</span>}
                                        {d.time && <span dir="ltr">{d.time}</span>}
                                        <span>{label.country(d.country)}</span>
                                        {d.club && <span dir="auto">{d.club}</span>}
                                        <span>{t('trial_days.free')}</span>
                                    </span>
                                    {d.example && <span className={cn(chip, 'mt-1')}>{t('news.example')}</span>}
                                </span>
                            </Link>
                        </li>
                    ))}
                </ul>
            )}
        </Panel>
    );
}

/**
 * "Sponsors and scholarships": the women's football scholarships, then the sponsor programmes marked women's football
 * (decisions.md 2026-12-31: rows that link nowhere, as the coaches; players apply on Network › Sponsors).
 */
function MorePanel({ scholarships, sponsors }: { scholarships: WomensScholarship[]; sponsors: WomensSponsor[] }) {
    const t = useT();
    const label = useLabels();
    const { intl } = useLocale();

    return (
        <aside className={panel} aria-labelledby="wf-more">
            <h2 id="wf-more" className="text-[24px]">
                {t('womens.more.title')}
            </h2>
            <h3 className="mt-2 font-sans text-base font-bold">{t('nav.scholarships')}</h3>
            {scholarships.length === 0 ? (
                <Empty text={t('womens.more.scholarships_empty')} />
            ) : (
                <ul>
                    {scholarships.map((s) => (
                        <li key={s.id} className={listItem}>
                            <Link href={`${pagePath('scholarships')}?womens=1`} className={rowLink}>
                                <span aria-hidden className={avatar}>
                                    {initials(s.institution)}
                                </span>
                                <span className="min-w-0">
                                    <b className={rowTitle} dir="auto">
                                        {s.institution}
                                    </b>
                                    <span className="text-mute flex flex-wrap gap-x-3 text-sm">
                                        <span>{label.country(s.country)}</span>
                                        <span>{t(`scholarships.levels.${s.level}`)}</span>
                                        <span>{t(`scholarships.funding.${s.funding}`)}</span>
                                        <span>{t('scholarships.by', { date: shortDate(s.deadline, intl) })}</span>
                                    </span>
                                    {s.club && (
                                        <span className="text-mute block text-sm [overflow-wrap:anywhere]">
                                            {t('scholarships.posted_by', { club: `\u2068${s.club}\u2069` })}
                                        </span>
                                    )}
                                    {s.example && <span className={cn(chip, 'mt-1')}>{t('news.example')}</span>}
                                </span>
                            </Link>
                        </li>
                    ))}
                </ul>
            )}
            <Link href={`${pagePath('scholarships')}?womens=1`} className={cn(linkBtn, 'inline-flex min-h-11 items-center')}>
                {t('womens.more.scholarships_all')}
            </Link>
            <h3 className="border-line mt-3 border-t pt-3 font-sans text-base font-bold">{t('nav.sponsors')}</h3>
            {sponsors.length === 0 ? (
                <Empty text={t('womens.more.sponsors_empty')} />
            ) : (
                <ul>
                    {sponsors.map((s, i) => (
                        <li key={i} className={cn(listItem, 'flex items-start gap-3 py-2.5')}>
                            <span aria-hidden className={avatar}>
                                {initials(s.name)}
                            </span>
                            <span className="min-w-0">
                                <b className="block font-semibold break-words" dir="auto">
                                    {s.name}
                                </b>
                                <span className="text-mute block text-sm break-words">
                                    {t(`sponsor_kinds.${s.kind}`)} · {label.country(s.country)}
                                </span>
                                <span className="mt-0.5 block text-sm break-words" dir="auto">
                                    {s.offer}
                                </span>
                                <span className="mt-1 block">
                                    <LicenceBadge
                                        checked={s.checked}
                                        notConfirmed={s.not_confirmed}
                                        checkedKey="photographers.card.checked"
                                        declaredKey="photographers.card.not_checked"
                                        notConfirmedKey="photographers.card.not_confirmed"
                                    />
                                </span>
                            </span>
                        </li>
                    ))}
                </ul>
            )}
            <Link href={pagePath('sponsors')} className={cn(linkBtn, 'inline-flex min-h-11 items-center')}>
                {t('womens.more.sponsors_all')}
            </Link>
        </aside>
    );
}

function NewsPanel({ news }: { news: ArticleCard[] }) {
    const t = useT();

    return (
        <Panel
            id="wf-news"
            title={t('womens.news.title')}
            footer={
                <Link href={pagePath('news')} className={linkBtn}>
                    {t('news.all_news')}
                </Link>
            }
        >
            {news.length === 0 ? (
                <Empty text={t('womens.news.empty')} />
            ) : (
                <ul>
                    {news.map((a) => (
                        <li key={a.id} className={listItem}>
                            <Link href={route('news.show', a.id)} className="group block py-2.5">
                                <ArticleMeta article={a} />
                                <span
                                    className="group-hover:text-pitch-2 dark:group-hover:text-sun mt-0.5 block font-semibold break-words"
                                    dir="auto"
                                >
                                    {a.title}
                                </span>
                            </Link>
                        </li>
                    ))}
                </ul>
            )}
        </Panel>
    );
}
