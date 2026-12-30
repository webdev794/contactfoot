import { OfferCardItem, btnGhost } from '@/components/opportunities/offer-card';
import { ApplyDialog, ReportDialog } from '@/components/opportunities/offer-dialogs';
import { ActivityPanel, ApplicationsPanel, CheckerPanel, PlayerCard } from '@/components/opportunities/side-panels';
import type { Activity, FilterOptions, Filters, MyApplication, OfferCard, Passport, Video, Viewer } from '@/components/opportunities/types';
import { openAuthDialog } from '@/components/site/account-menu';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { cn } from '@/lib/utils';
import type { SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import { FormEvent, useEffect, useMemo, useState } from 'react';

interface Props {
    stats: { open_offers: number; countries_covered: number; new_today: number };
    filters: Filters;
    options: FilterOptions;
    offers: OfferCard[];
    total: number;
    shown: number;
    perPage: number;
    savedCount: number;
    viewer: Viewer | null;
    applications: MyApplication[];
    passport: Passport | null;
    videos: Video[];
    activity: Activity[];
    /** ?offer=<id> from Home / My applications / the bell (B27): the offer to scroll to. */
    focusId: number | null;
    /** Its card when it is not in `offers` (filtered out, past "show more", closed or hidden). */
    focus: { offer: OfferCard; available: boolean } | null;
    /** ?offer= named an offer that does not exist or the viewer may not see. */
    focusMissing: boolean;
}

const control = 'min-h-11 rounded-[10px] border border-line bg-surface px-3 py-2 text-ink';
const visitOptions = { preserveState: true, preserveScroll: true, replace: true } as const;

export default function Opportunities(props: Props) {
    const { stats, filters, options, offers, total, shown, perPage, savedCount, viewer, applications, passport, videos, activity } = props;
    const { focusId, focus, focusMissing } = props;
    const t = useT();
    const { number } = useLocale();
    const label = useLabels();
    const { auth } = usePage<SharedData>().props;
    const user = auth.user;

    const [q, setQ] = useState(filters.q ?? '');
    const [applyTo, setApplyTo] = useState<OfferCard | null>(null);
    const [reportOf, setReportOf] = useState<OfferCard | null>(null);
    const [highlight, setHighlight] = useState<number | null>(null);

    // Links from Home, "My applications" and the bell use ?offer=<id> (older links #offer-<id>): scroll to
    // that card and ring it. Runs again when a link on this page opens another offer.
    // B268: Inertia moves the window after the page is shown (first load: back to the saved position, i.e. the
    // top; a link: to the top) and then fires "navigate", so a scroll done on mount was undone. Scroll after the
    // next painted frames and again after that "navigate" (once, within a few seconds of opening).
    useEffect(() => {
        const id = focusId ?? Number(window.location.hash.match(/^#offer-(\d+)$/)?.[1] ?? 0);
        if (!id) return;
        setHighlight(id);
        const scroll = () => document.getElementById(`offer-${id}`)?.scrollIntoView({ block: 'center' });
        let frame = requestAnimationFrame(() => (frame = requestAnimationFrame(scroll)));
        const stop = router.on('navigate', () => {
            stop();
            frame = requestAnimationFrame(scroll);
        });
        const expire = window.setTimeout(stop, 3000);
        return () => {
            stop();
            cancelAnimationFrame(frame);
            window.clearTimeout(expire);
        };
    }, [focusId]);

    /** New filter set -> GET /opportunities?… (base-aware via route()). Changing a filter resets "show more". */
    const visit = (next: Filters, extra: Record<string, string | number> = {}) => {
        const query: Record<string, string | number> = {};
        Object.entries(next).forEach(([k, v]) => {
            if (v === undefined || v === '' || v === false || v === null) return;
            query[k] = v === true ? 1 : (v as string);
        });
        router.get(route('opportunities'), { ...query, ...extra }, visitOptions);
    };
    const setFilter = (key: keyof Filters, value: string | boolean | undefined) => {
        const next: Filters = { ...filters, [key]: value || undefined };
        // Keep dependent filters consistent.
        if (key === 'role' && next.position && !options.positions.some((p) => p.code === next.position && p.role === value)) delete next.position;
        if (key === 'continent' && next.country && value && options.countries.find((c) => c.code === next.country)?.continent !== value)
            delete next.country;
        visit(next);
    };

    const positions = useMemo(
        () => options.positions.filter((p) => !filters.role || p.role === filters.role).map((p) => ({ code: p.code, name: label.position(p.code) })),
        [options.positions, filters.role, label],
    );
    const countries = useMemo(
        () =>
            options.countries
                .filter((c) => !filters.continent || c.continent === filters.continent)
                .map((c) => ({ code: c.code, name: label.country(c.code) }))
                .sort((a, b) => a.name.localeCompare(b.name)),
        [options.countries, filters.continent, label],
    );
    const hasFilters = Object.keys(filters).length > 0;

    const submitSearch = (e: FormEvent) => {
        e.preventDefault();
        visit({ ...filters, q: q.trim() || undefined });
    };

    const onSave = (o: OfferCard) => {
        if (!user) return openAuthDialog('signin');
        const url = route(o.saved ? 'offers.unsave' : 'offers.save', o.id);
        if (o.saved) router.delete(url, { preserveScroll: true, preserveState: true });
        else router.post(url, {}, { preserveScroll: true, preserveState: true });
    };
    const onApply = (o: OfferCard) => (user ? setApplyTo(o) : openAuthDialog('signin'));
    const onReport = (o: OfferCard) => (user ? setReportOf(o) : openAuthDialog('signin'));

    const hero = (
        <SiteHero
            title={t('pages.opportunities.title')}
            subtitle={t('pages.opportunities.subtitle')}
            aside={
                <div className="flex flex-nowrap gap-4 sm:flex-wrap sm:gap-[22px]">
                    <HeroStat value={number(stats.open_offers)} label={t('home.stats.open_offers')} />
                    <HeroStat value={number(stats.countries_covered)} label={t('home.stats.countries_covered')} />
                    <HeroStat value={number(stats.new_today)} label={t('home.stats.new_today')} />
                </div>
            }
        />
    );

    const roleTabs: { value: Filters['role']; key: string }[] = [
        { value: undefined, key: 'opportunities.filter.all' },
        { value: 'player', key: 'opportunities.filter.players' },
        { value: 'coach', key: 'opportunities.filter.coaches' },
    ];

    return (
        <SiteLayout hero={hero}>
            <Head title={t('nav.opportunities')} />

            {/* B258: one shrinkable column below 980 px, so the filters never make the page wider than a 320 px screen. */}
            <div className="grid grid-cols-[minmax(0,1fr)] items-start gap-[22px] min-[980px]:grid-cols-[minmax(0,1.9fr)_minmax(300px,1fr)]">
                <div className="min-w-0">
                    {/* Filters */}
                    <div className="flex flex-wrap gap-2.5">
                        <div
                            role="group"
                            aria-label={t('opportunities.filter.all')}
                            className="border-line bg-surface focus-inset flex flex-wrap overflow-hidden rounded-[10px] border"
                        >
                            {roleTabs.map((tab) => {
                                const active = filters.role === tab.value;
                                return (
                                    <button
                                        key={tab.key}
                                        type="button"
                                        aria-pressed={active}
                                        onClick={() => setFilter('role', tab.value)}
                                        className={cn('min-h-11 px-4 font-semibold', active ? 'bg-pitch text-white' : 'hover:text-pitch-2')}
                                    >
                                        {t(tab.key)}
                                    </button>
                                );
                            })}
                        </div>
                        <select
                            aria-label={t('opportunities.filter.all_positions')}
                            value={filters.position ?? ''}
                            onChange={(e) => setFilter('position', e.target.value)}
                            className={cn(control, 'min-w-[170px] flex-1 max-sm:basis-full')}
                        >
                            <option value="">{t('opportunities.filter.all_positions')}</option>
                            {positions.map((p) => (
                                <option key={p.code} value={p.code}>
                                    {p.name}
                                </option>
                            ))}
                        </select>
                        <select
                            aria-label={t('opportunities.filter.all_types')}
                            value={filters.type ?? ''}
                            onChange={(e) => setFilter('type', e.target.value)}
                            className={cn(control, 'min-w-[120px] flex-1 max-sm:basis-full')}
                        >
                            <option value="">{t('opportunities.filter.all_types')}</option>
                            {options.types.map((type) => (
                                <option key={type} value={type}>
                                    {label.offerType(type)}
                                </option>
                            ))}
                        </select>
                        <select
                            aria-label={t('opportunities.filter.all_continents')}
                            value={filters.continent ?? ''}
                            onChange={(e) => setFilter('continent', e.target.value)}
                            className={cn(control, 'min-w-[140px] flex-1 max-sm:basis-full')}
                        >
                            <option value="">{t('opportunities.filter.all_continents')}</option>
                            {options.continents.map((c) => (
                                <option key={c} value={c}>
                                    {label.continent(c)}
                                </option>
                            ))}
                        </select>
                    </div>
                    <div className="mt-2.5 flex flex-wrap gap-2.5">
                        <select
                            aria-label={t('opportunities.filter.all_countries')}
                            value={filters.country ?? ''}
                            onChange={(e) => setFilter('country', e.target.value)}
                            className={cn(control, 'min-w-[150px] max-sm:basis-full')}
                        >
                            <option value="">{t('opportunities.filter.all_countries')}</option>
                            {countries.map((c) => (
                                <option key={c.code} value={c.code}>
                                    {c.name}
                                </option>
                            ))}
                        </select>
                        {/* B290: on a phone the search box has its own full-width row, with Search, Saved and Women's football under it. */}
                        <form onSubmit={submitSearch} role="search" className="flex min-w-[220px] flex-1 flex-wrap gap-2.5">
                            <input
                                type="search"
                                value={q}
                                onChange={(e) => setQ(e.target.value)}
                                maxLength={80}
                                placeholder={t('opportunities.filter.search')}
                                aria-label={t('opportunities.filter.search')}
                                className={cn(control, 'min-w-[180px] flex-1 max-sm:basis-full')}
                            />
                            <button type="submit" className={btnGhost}>
                                {t('opportunities.filter.search_button')}
                            </button>
                            <button
                                type="button"
                                aria-pressed={!!filters.saved}
                                onClick={() => (user ? setFilter('saved', !filters.saved) : openAuthDialog('signin'))}
                                className={cn(btnGhost, filters.saved && 'bg-sun border-sun text-[#2b2000]')}
                            >
                                ★ {t('opportunities.filter.saved')} ({number(savedCount)})
                            </button>
                            {(options.womens > 0 || filters.womens) && (
                                <button
                                    type="button"
                                    aria-pressed={!!filters.womens}
                                    onClick={() => setFilter('womens', !filters.womens)}
                                    className={cn(btnGhost, filters.womens && 'border-pitch bg-pitch text-white')}
                                >
                                    {t('opportunities.tag.womens')} ({number(options.womens)})
                                </button>
                            )}
                        </form>
                    </div>

                    {/* Offer opened by a link (?offer=) that is not in the list below */}
                    {focusMissing && (
                        <p role="status" className="border-line bg-surface mt-4 rounded-xl border border-dashed p-4 text-center font-semibold">
                            {t('opportunities.focus.missing')}
                        </p>
                    )}
                    {focus && (
                        <section className="mt-4" aria-label={t('opportunities.focus.opened')}>
                            <h2 className="text-mute mb-2 text-sm font-semibold">{t('opportunities.focus.opened')}</h2>
                            {!focus.available && <p className="text-alert mb-2 text-sm font-semibold">{t('opportunities.focus.closed')}</p>}
                            <OfferCardItem
                                offer={focus.offer}
                                highlighted={highlight === focus.offer.id}
                                readOnly={!focus.available}
                                onSave={onSave}
                                onApply={onApply}
                                onReport={onReport}
                            />
                        </section>
                    )}

                    {/* Offers */}
                    <p className="text-mute mt-4 mb-2 flex flex-wrap items-center justify-between gap-2 text-sm" aria-live="polite">
                        <span>{t('opportunities.count_total', { shown: number(offers.length), count: total })}</span>
                        {hasFilters && (
                            <button
                                type="button"
                                onClick={() => {
                                    setQ('');
                                    visit({});
                                }}
                                className="hover:text-pitch-2 min-h-11 font-semibold underline"
                            >
                                {t('opportunities.filter.clear')}
                            </button>
                        )}
                    </p>
                    {offers.length === 0 ? (
                        <div className="border-line text-mute rounded-xl border border-dashed p-[30px] text-center">{t('opportunities.empty')}</div>
                    ) : (
                        <div className="flex flex-col gap-3">
                            {offers.map((o) => (
                                <OfferCardItem
                                    key={o.id}
                                    offer={o}
                                    highlighted={highlight === o.id}
                                    onSave={onSave}
                                    onApply={onApply}
                                    onReport={onReport}
                                />
                            ))}
                        </div>
                    )}
                    {total > offers.length && (
                        <div className="mt-4 text-center">
                            <button type="button" onClick={() => visit(filters, { shown: shown + perPage })} className={btnGhost}>
                                {t('opportunities.show_more')}
                            </button>
                        </div>
                    )}
                </div>

                {/* Side panels */}
                <aside className="flex flex-col gap-[22px]">
                    <ActivityPanel activity={activity} />
                    {user && viewer?.candidate && <ApplicationsPanel applications={applications} />}
                    <CheckerPanel />
                    {(!user || viewer?.candidate) && <PlayerCard passport={passport} signedIn={!!user} />}
                </aside>
            </div>

            <ApplyDialog offer={applyTo} name={passport?.name ?? user?.name ?? ''} videos={videos} onClose={() => setApplyTo(null)} />
            <ReportDialog offer={reportOf} onClose={() => setReportOf(null)} />
        </SiteLayout>
    );
}
