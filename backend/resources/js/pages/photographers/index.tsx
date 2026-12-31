import { fieldLabel, LicenceBadge, panel, DirectoryDialog as Shell } from '@/components/network/directory';
import { ProfileReportDialog, ReportProfileButton, TeamHiddenNote, type ProfileToReport } from '@/components/network/profile-report';
import { directoryOrder, ShowMore, useMorePages, withParams } from '@/components/network/show-more';
import { btnGhost, btnPitch, btnSun } from '@/components/opportunities/offer-card';
import { CountryOptions, FieldError, inputClass } from '@/components/passport/fields';
import { MyPortfolioPanel, PortfolioDialog, PortfolioStrip, type MyPortfolio, type PortfolioPhoto } from '@/components/photographers/portfolio';
import { openAuthDialog } from '@/components/site/account-menu';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { initials } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Head, router, useForm } from '@inertiajs/react';
import * as Dialog from '@radix-ui/react-dialog';
import { FormEvent, useMemo, useState } from 'react';

/** What the directory shows of a photographer's profile: everything is declared by the photographer. */
interface ProfileData {
    name: string;
    city: string;
    country: string;
    /** codes/photo_services.json */
    services: string[];
    /** Declared starting price per match (no payment goes through Contactfoot). */
    rate_from: number | null;
    /** codes/currencies.json (XOF/XAF = CFA francs) */
    rate_currency: string | null;
    delivery_hours: number | null;
    /** The Contactfoot team checked the profile (Administration page). */
    checked: boolean;
    /** The Contactfoot team could not confirm the profile (Administration page). */
    not_confirmed: boolean;
}

interface Photographer extends ProfileData {
    id: number;
    /** Portfolio photos shown on the card (public ones; the team also gets the ones it hid). */
    portfolio: PortfolioPhoto[];
    /** The photographer's place in the directory's order (App\Services\DirectoryPages). */
    pos: string;
}

/** [value, number of photographers] over the whole directory. */
type Counts = [string, number][];

interface Options {
    countries: { code: string; continent: string }[];
    continents: string[];
    services: string[];
    currencies: string[];
    deliveryHours: number[];
    maxName: number;
    maxCity: number;
    maxVenue: number;
    maxReason: number;
    maxRate: number;
    maxMessage: number;
    bookFrom: string;
    bookTo: string;
}

interface Props {
    stats: { open_offers: number; countries_covered: number; new_today: number };
    /** The first page (the first 300 photographers). */
    photographers: Photographer[];
    /** Where "Show more" goes on, null when every photographer is on the page. */
    more: string | null;
    /** Counts over the whole directory: in all, per country, per service, per "<country> <service>". */
    facets: { total: number; countries: Counts; services: Counts; pairs: Counts };
    viewer: {
        id: number | null;
        isPhotographer: boolean;
        /** Why this account can't book at all: suspended | minor | clubs_only (Messages safety rules, B50). */
        bookBlock: string | null;
        /** Club staff book for their club. */
        club: string | null;
        /** The Contactfoot team: hides or shows portfolio photos. */
        isTeam: boolean;
    };
    /** teamHidden: hidden by the Contactfoot team after a report, with its reason (decisions.md 2026-12-31). */
    myProfile: (ProfileData & { listed: boolean; teamHidden: { reason: string | null } | null; pro_requested_at: string | null }) | null;
    /** Photographer accounts: their own portfolio and the upload rules. */
    myPortfolio: MyPortfolio | null;
    options: Options;
    openEdit: boolean;
}

const tag = 'inline-flex items-center rounded-full bg-soft px-2.5 py-0.5 text-[13px] font-semibold';

/** "25 000 F CFA" / "F CFA 25,000" in the reader's language. */
function useMoney() {
    const { intl, number } = useLocale();
    return (amount: number, currency: string | null) => {
        if (!currency) return number(amount);
        try {
            return new Intl.NumberFormat(intl, { style: 'currency', currency, maximumFractionDigits: 0 }).format(amount);
        } catch {
            return `${number(amount)} ${currency}`;
        }
    };
}

export default function Photographers({ stats, photographers, more, facets, viewer, myProfile, myPortfolio, options, openEdit }: Props) {
    const t = useT();
    const { number, intl } = useLocale();
    const label = useLabels();
    const [country, setCountry] = useState('');
    const [service, setService] = useState('');
    const [booking, setBooking] = useState<Photographer | null>(null);
    const [reporting, setReporting] = useState<ProfileToReport | null>(null);
    const [editing, setEditing] = useState(openEdit && viewer.isPhotographer);
    const pages = useMorePages(photographers, more, directoryOrder);
    // The portfolio popup: whose, and which photo (the photographer is found again after a reload).
    const [viewing, setViewing] = useState<{ id: number; index: number } | null>(null);
    const viewed = viewing ? pages.merged.find((p) => p.id === viewing.id) : undefined;

    // Filter lists with real counts (photographers in the whole directory per country / service, from the server).
    const { countryList, serviceList, byCountry, byService, byPair } = useMemo(() => {
        const collator = new Intl.Collator(intl);
        const byService = new Map(facets.services);
        return {
            countryList: facets.countries
                .map(([code, n]) => ({ code, n, name: label.country(code) }))
                .sort((a, b) => collator.compare(a.name, b.name)),
            serviceList: options.services.filter((code) => byService.has(code)).map((code) => ({ code, n: byService.get(code)! })),
            byCountry: new Map(facets.countries),
            byService,
            byPair: new Map(facets.pairs),
        };
    }, [facets, options.services, label, intl]);

    // Each set of filters loads its own "Show more" pages ('' = no filter: the first page's own pages).
    const key = country || service ? JSON.stringify([country, service]) : '';
    const view = pages.view(key, (p) => (!country || p.country === country) && (!service || p.services.includes(service)));
    const shown = view.items;
    // The count line: every photographer in these filters, also those not loaded yet.
    const total =
        country && service
            ? (byPair.get(`${country} ${service}`) ?? 0)
            : country
              ? (byCountry.get(country) ?? 0)
              : service
                ? (byService.get(service) ?? 0)
                : facets.total;
    const loadMore = () => pages.load(key, (after) => withParams(route('photographers.more'), { after, country, service }));

    return (
        <SiteLayout
            hero={
                <SiteHero
                    title={t('photographers.hero.title')}
                    subtitle={t('photographers.hero.subtitle')}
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
            <Head title={t('nav.photographers')} />

            {viewer.isPhotographer ? (
                <>
                    <MyProfilePanel profile={myProfile} onEdit={() => setEditing(true)} />
                    {myPortfolio && <MyPortfolioPanel data={myPortfolio} hasProfile={myProfile !== null} />}
                </>
            ) : (
                <JoinPanel guest={viewer.id === null} />
            )}

            <div className="mt-4 grid gap-2.5 sm:grid-cols-[repeat(2,minmax(0,16rem))]">
                <select className={inputClass} value={country} onChange={(e) => setCountry(e.target.value)} aria-label={t('agents.filters.country')}>
                    <option value="">{t('agents.filters.all_countries')}</option>
                    {countryList.map((c) => (
                        <option key={c.code} value={c.code}>
                            {`${c.name} (${number(c.n)})`}
                        </option>
                    ))}
                </select>
                <select
                    className={inputClass}
                    value={service}
                    onChange={(e) => setService(e.target.value)}
                    aria-label={t('photographers.filters.service')}
                >
                    <option value="">{t('photographers.filters.all_services')}</option>
                    {serviceList.map((s) => (
                        <option key={s.code} value={s.code}>
                            {`${t(`photo_services.${s.code}`)} (${number(s.n)})`}
                        </option>
                    ))}
                </select>
            </div>

            <div aria-live="polite" className="mt-4">
                <p className="text-mute mb-3 text-sm">{t('photographers.count', { count: Math.max(total, shown.length) })}</p>
                {shown.length === 0 ? (
                    <p className={cn(panel, 'text-mute text-center')}>
                        {photographers.length === 0
                            ? t('photographers.empty.none')
                            : view.end !== null
                              ? t('directory.more.none_yet')
                              : t('photographers.empty.filtered')}
                    </p>
                ) : (
                    <ul className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                        {shown.map((p) => (
                            <li key={p.id}>
                                <PhotographerCard
                                    photographer={p}
                                    own={p.id === viewer.id}
                                    signedIn={viewer.id !== null}
                                    onBook={() => setBooking(p)}
                                    onReport={() =>
                                        setReporting({ url: route('profiles.report', { directory: 'photographer', user: p.id }), name: p.name })
                                    }
                                    onPortfolio={(index) => setViewing({ id: p.id, index })}
                                />
                            </li>
                        ))}
                    </ul>
                )}
                <ShowMore
                    end={view.end}
                    shown={shown.length}
                    pages={pages}
                    onLoad={loadMore}
                    label={t('photographers.more.show')}
                    none={t('photographers.more.none')}
                />
            </div>
            <p className="text-mute mt-4 text-[13px]">{t('photographers.note')}</p>

            <BookDialog photographer={booking} viewer={viewer} options={options} onClose={() => setBooking(null)} />
            <ProfileReportDialog profile={reporting} onClose={() => setReporting(null)} />
            <PortfolioDialog
                name={viewed?.name ?? ''}
                photos={viewed?.portfolio ?? []}
                index={viewed && viewing ? viewing.index : null}
                onIndex={(index) => viewing && setViewing({ ...viewing, index })}
                onClose={() => setViewing(null)}
                canReport={viewed !== undefined && viewed.id !== viewer.id && !viewer.isTeam}
                isTeam={viewer.isTeam}
                maxReason={options.maxReason}
                // A card from a "Show more" page: the page's reload only brings the first page again.
                onTeamChange={(photoId, hidden, reason) =>
                    viewed &&
                    pages.update(viewed.id, (p) => ({
                        ...p,
                        portfolio: p.portfolio.map((photo) => (photo.id === photoId ? { ...photo, hidden, hidden_reason: reason } : photo)),
                    }))
                }
            />
            {viewer.isPhotographer && <EditDialog open={editing} profile={myProfile} options={options} onClose={() => setEditing(false)} />}
        </SiteLayout>
    );
}

/** "from 25 000 F CFA per match", or "Rate on request". */
function Rate({ p }: { p: ProfileData }) {
    const t = useT();
    const money = useMoney();
    if (p.rate_from === null) return <p className="text-mute text-sm">{t('photographers.card.on_request')}</p>;
    return (
        <div className="min-w-0">
            <span className="text-mute text-[13px]">{t('photographers.card.from')}</span>
            <p className="font-display text-pitch-2 dark:text-sun text-[26px] leading-none font-extrabold break-words">
                {money(p.rate_from, p.rate_currency)}
            </p>
            <span className="text-mute text-[13px]">{t('photographers.card.per_match')}</span>
        </div>
    );
}

function PhotographerCard({
    photographer: p,
    own,
    signedIn,
    onBook,
    onReport,
    onPortfolio,
}: {
    photographer: Photographer;
    own: boolean;
    signedIn: boolean;
    onBook: () => void;
    onReport: () => void;
    onPortfolio: (index: number) => void;
}) {
    const t = useT();
    const label = useLabels();
    const { number } = useLocale();

    return (
        <article className={cn(panel, 'flex h-full flex-col')}>
            <div className="flex items-center gap-3">
                <span
                    aria-hidden
                    className="bg-sun font-display flex size-14 shrink-0 items-center justify-center rounded-full text-[22px] font-extrabold text-[#2b2000]"
                >
                    {initials(p.name)}
                </span>
                <div className="min-w-0">
                    <h3 className="text-[22px] leading-tight break-words" dir="auto">
                        {p.name}
                    </h3>
                    <p className="text-mute text-sm break-words">
                        <span dir="auto">{p.city}</span> · {label.country(p.country)}
                    </p>
                </div>
            </div>
            <div className="mt-2.5">
                <LicenceBadge
                    checked={p.checked}
                    notConfirmed={p.not_confirmed}
                    checkedKey="photographers.card.checked"
                    declaredKey="photographers.card.not_checked"
                    notConfirmedKey="photographers.card.not_confirmed"
                />
            </div>
            <ul className="mt-2.5 flex flex-1 flex-wrap content-start gap-1.5">
                {p.services.map((s) => (
                    <li key={s}>
                        <span className={tag}>{t(`photo_services.${s}`)}</span>
                    </li>
                ))}
                {p.delivery_hours !== null && (
                    <li>
                        <span className={tag}>{t('photographers.card.delivery', { hours: number(p.delivery_hours) })}</span>
                    </li>
                )}
            </ul>
            <PortfolioStrip photos={p.portfolio} onOpen={onPortfolio} />
            {own ? (
                <>
                    <div className="mt-3">
                        <Rate p={p} />
                    </div>
                    <p className="bg-soft mt-3 rounded-[10px] px-3 py-2 text-sm font-semibold">{t('agents.card.you')}</p>
                </>
            ) : (
                <>
                    <div className="mt-3 flex flex-wrap items-end justify-between gap-3">
                        <Rate p={p} />
                        <button type="button" onClick={onBook} className={btnPitch}>
                            {t('photographers.card.book')}
                        </button>
                    </div>
                    <ReportProfileButton name={p.name} signedIn={signedIn} onReport={onReport} className="mt-1 self-start" />
                </>
            )}
        </article>
    );
}

/** "Are you a sports photographer or videographer?" (prototype): guests create a photographer account. */
function JoinPanel({ guest }: { guest: boolean }) {
    const t = useT();
    return (
        <section className="border-line bg-mint/60 flex flex-wrap items-center justify-between gap-4 rounded-[14px] border p-[18px] dark:bg-transparent">
            <div className="min-w-0">
                <h2 className="text-[22px] leading-tight">{t('photographers.join.title')}</h2>
                <p className="text-mute mt-1.5 text-sm">{t('photographers.join.text')}</p>
                {!guest && <p className="text-mute mt-1 text-sm">{t('photographers.join.other_role')}</p>}
            </div>
            {guest && (
                <button type="button" onClick={() => openAuthDialog('create', 'photographer')} className={btnSun}>
                    {t('photographers.join.signup')}
                </button>
            )}
        </section>
    );
}

/** A photographer's own profile: shown / hidden, Photographer Pro request, and the form to fill it in. */
function MyProfilePanel({ profile, onEdit }: { profile: Props['myProfile']; onEdit: () => void }) {
    const t = useT();
    const { intl } = useLocale();
    const text = !profile ? t('photographers.mine.empty') : profile.listed ? t('photographers.mine.listed') : t('photographers.mine.hidden');
    return (
        <section className="border-line bg-mint/60 flex flex-wrap items-center justify-between gap-4 rounded-[14px] border p-[18px] dark:bg-transparent">
            <div className="min-w-0">
                <h2 className="text-[22px] leading-tight">{t('photographers.mine.title')}</h2>
                <p className="text-mute mt-1 text-sm">{text}</p>
                <TeamHiddenNote hidden={profile?.teamHidden} />
                {profile?.pro_requested_at && (
                    <p className="text-mute mt-1 text-sm">
                        {t('photographers.mine.pro', {
                            date: new Intl.DateTimeFormat(intl, { day: 'numeric', month: 'short', year: 'numeric' }).format(
                                new Date(profile.pro_requested_at),
                            ),
                        })}
                    </p>
                )}
            </div>
            <button type="button" onClick={onEdit} className={profile ? btnGhost : btnSun}>
                {profile ? t('photographers.mine.edit') : t('photographers.mine.fill')}
            </button>
        </section>
    );
}

type BookData = { service: string; match_date: string; venue: string; message: string };

/**
 * "Book" (photographer_popup1/2.png): the request is sent as a message in My space › Messages, then the conversation
 * opens. Guests sign in; under-18s ask a parent or guardian (Messages safety rules, B50); clubs book for the club.
 */
function BookDialog({
    photographer: p,
    viewer,
    options,
    onClose,
}: {
    photographer: Photographer | null;
    viewer: Props['viewer'];
    options: Options;
    onClose: () => void;
}) {
    const t = useT();
    const label = useLabels();
    const money = useMoney();
    const blank = (x: Photographer): BookData => ({
        service: x.services[0] ?? '',
        match_date: '',
        venue: x.city,
        message: t('photographers.book.default_message'),
    });
    const [data, setData] = useState<BookData>({ service: '', match_date: '', venue: '', message: '' });
    const [errors, setErrors] = useState<Record<string, string>>({});
    const [busy, setBusy] = useState(false);
    // A draft stays for the same photographer (popup closed by mistake), never for another one (as B67).
    const [draftFor, setDraftFor] = useState<number | null>(null);
    if (p && p.id !== draftFor) {
        setDraftFor(p.id);
        setData(blank(p));
        setErrors({});
    }
    const set = (field: keyof BookData, value: string) => {
        setData((d) => ({ ...d, [field]: value }));
        setErrors((e) => ({ ...e, [field]: '', book: '' }));
    };

    const close = () => {
        setErrors({});
        onClose();
    };

    const send = (e: FormEvent) => {
        e.preventDefault();
        if (!p) return;
        setBusy(true);
        setErrors({});
        router.post(route('photographers.book', p.id), data, {
            onSuccess: () => setDraftFor(null),
            onError: (errs) => setErrors(errs),
            onFinish: () => setBusy(false),
        });
    };

    const subtitle = p
        ? [
              p.city,
              label.country(p.country),
              p.rate_from !== null
                  ? `${t('photographers.card.from')} ${money(p.rate_from, p.rate_currency)} ${t('photographers.card.per_match')}`
                  : null,
          ]
              .filter(Boolean)
              .join(' · ')
        : '';

    return (
        <Shell open={p !== null} onClose={close} title={p ? t('photographers.book.title', { name: p.name }) : ''}>
            {p && (
                <>
                    <p className="text-mute mt-1.5 text-sm" dir="auto">
                        {subtitle}
                    </p>
                    {viewer.id === null ? (
                        <>
                            <p className="mt-4">{t('photographers.book.guest')}</p>
                            <div className="mt-5 flex flex-wrap justify-end gap-2.5">
                                <Dialog.Close type="button" className={btnGhost}>
                                    {t('passport.edit.cancel')}
                                </Dialog.Close>
                                <button
                                    type="button"
                                    onClick={() => {
                                        close();
                                        openAuthDialog('signin');
                                    }}
                                    className={btnPitch}
                                >
                                    {t('opportunities.card.sign_in')}
                                </button>
                            </div>
                        </>
                    ) : viewer.bookBlock ? (
                        <>
                            <p role="alert" className="bg-sun/30 mt-4 rounded-[10px] p-3 text-sm">
                                {viewer.bookBlock === 'minor' ? t('photographers.book.minor') : t(`messages.errors.${viewer.bookBlock}`)}
                            </p>
                            <div className="mt-5 flex justify-end">
                                <Dialog.Close type="button" className={btnGhost}>
                                    {t('agents.contact.close')}
                                </Dialog.Close>
                            </div>
                        </>
                    ) : (
                        <form onSubmit={send} className="mt-4 flex flex-col gap-3" noValidate>
                            <label className={fieldLabel}>
                                {t('photographers.book.service')}
                                <select
                                    className={inputClass}
                                    value={data.service}
                                    onChange={(e) => set('service', e.target.value)}
                                    aria-invalid={!!errors.service}
                                >
                                    {p.services.map((s) => (
                                        <option key={s} value={s}>
                                            {t(`photo_services.${s}`)}
                                        </option>
                                    ))}
                                </select>
                                <FieldError message={errors.service} />
                            </label>
                            <label className={fieldLabel}>
                                {t('photographers.book.date')}
                                <input
                                    type="date"
                                    className={inputClass}
                                    value={data.match_date}
                                    min={options.bookFrom}
                                    max={options.bookTo}
                                    onChange={(e) => set('match_date', e.target.value)}
                                    required
                                    aria-invalid={!!errors.match_date}
                                />
                                <FieldError message={errors.match_date} />
                            </label>
                            <label className={fieldLabel}>
                                {t('photographers.book.venue')}
                                <input
                                    className={inputClass}
                                    value={data.venue}
                                    onChange={(e) => set('venue', e.target.value)}
                                    maxLength={options.maxVenue}
                                    required
                                    dir="auto"
                                    aria-invalid={!!errors.venue}
                                />
                                <FieldError message={errors.venue} />
                            </label>
                            <label className={fieldLabel}>
                                {t('photographers.book.message')}
                                <textarea
                                    className={cn(inputClass, 'min-h-28')}
                                    value={data.message}
                                    onChange={(e) => set('message', e.target.value)}
                                    maxLength={options.maxMessage}
                                    rows={4}
                                    required
                                    dir="auto"
                                    aria-invalid={!!errors.message}
                                />
                                <FieldError message={errors.message} />
                            </label>
                            <FieldError message={errors.book} />
                            {viewer.club && <p className="text-mute text-[13px]">{t('photographers.book.as_club', { club: viewer.club })}</p>}
                            <p className="text-mute text-[13px]">{t('photographers.book.reminder')}</p>
                            <div className="mt-2 flex flex-wrap justify-end gap-2.5">
                                <Dialog.Close type="button" className={btnGhost}>
                                    {t('passport.edit.cancel')}
                                </Dialog.Close>
                                <button type="submit" disabled={busy} className={btnPitch}>
                                    {t('photographers.book.send')}
                                </button>
                            </div>
                        </form>
                    )}
                </>
            )}
        </Shell>
    );
}

type EditData = {
    name: string;
    city: string;
    country: string;
    services: string[];
    rate_from: string;
    rate_currency: string;
    delivery_hours: string;
    listed: boolean;
    pro_requested: boolean;
};

/**
 * "Sign up as a photographer" / Photographer Pro (becomeaphotographerpro_popup1/2.png): the photographer fills in
 * their own profile. No payment step: Photographer Pro is only a request until plans and payments exist.
 */
function EditDialog({ open, profile, options, onClose }: { open: boolean; profile: Props['myProfile']; options: Options; onClose: () => void }) {
    const t = useT();
    const { intl, number } = useLocale();
    const currencyName = useMemo(() => {
        const names = typeof Intl.DisplayNames === 'function' ? new Intl.DisplayNames([intl], { type: 'currency' }) : null;
        return (code: string) => {
            const name = names?.of(code);
            return name && name !== code ? `${name} (${code})` : code;
        };
    }, [intl]);
    const initial = (p: Props['myProfile'] = profile): EditData => ({
        name: p?.name ?? '',
        city: p?.city ?? '',
        country: p?.country ?? '',
        // New profile: the prototype's defaults (everything but drone footage).
        services: p?.services ?? options.services.filter((s) => s !== 'drone'),
        rate_from: p?.rate_from != null ? String(p.rate_from) : '',
        rate_currency: p?.rate_currency ?? 'XOF',
        delivery_hours: p?.delivery_hours != null ? String(p.delivery_hours) : '',
        listed: p?.listed ?? true,
        pro_requested: p ? p.pro_requested_at !== null : false,
    });
    const form = useForm<EditData>(initial());
    const errors = form.errors as Record<string, string | undefined>;
    const servicesError = Object.entries(errors).find(([k]) => k.startsWith('services'))?.[1];

    const close = () => {
        form.clearErrors();
        form.setData(initial());
        onClose();
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({
            ...d,
            rate_from: d.rate_from.trim() === '' ? null : d.rate_from.trim(),
            rate_currency: d.rate_from.trim() === '' ? null : d.rate_currency,
            delivery_hours: d.delivery_hours === '' ? null : Number(d.delivery_hours),
        }));
        form.put(route('photographers.profile'), {
            preserveScroll: true,
            // Next time, show what was saved (the server trims the texts and orders the services).
            onSuccess: (page) => {
                form.setData(initial((page.props as unknown as Props).myProfile));
                onClose();
            },
        });
    };

    const toggleService = (code: string, on: boolean) =>
        form.setData(
            'services',
            on ? options.services.filter((s) => s === code || form.data.services.includes(s)) : form.data.services.filter((s) => s !== code),
        );

    return (
        <Shell open={open} onClose={close} title={t('photographers.edit.title')}>
            <p className="text-mute mt-1.5 text-sm">{t('photographers.edit.intro')}</p>
            <form onSubmit={submit} className="mt-4 flex flex-col gap-3" noValidate>
                <label className={fieldLabel}>
                    {t('photographers.edit.name')}
                    <input
                        className={inputClass}
                        value={form.data.name}
                        onChange={(e) => form.setData('name', e.target.value)}
                        maxLength={options.maxName}
                        placeholder="Studio…"
                        required
                        dir="auto"
                        aria-invalid={!!errors.name}
                    />
                    <FieldError message={errors.name} />
                </label>
                <label className={fieldLabel}>
                    {t('photographers.edit.city')}
                    <input
                        className={inputClass}
                        value={form.data.city}
                        onChange={(e) => form.setData('city', e.target.value)}
                        maxLength={options.maxCity}
                        required
                        dir="auto"
                        aria-invalid={!!errors.city}
                    />
                    <FieldError message={errors.city} />
                </label>
                <label className={fieldLabel}>
                    {t('photographers.edit.country')}
                    <select
                        className={inputClass}
                        value={form.data.country}
                        onChange={(e) => form.setData('country', e.target.value)}
                        required
                        aria-invalid={!!errors.country}
                    >
                        <option value="">{t('agents.edit.choose')}</option>
                        <CountryOptions options={options} />
                    </select>
                    <FieldError message={errors.country} />
                </label>
                <fieldset>
                    <legend className="mb-1 text-sm font-semibold">{t('photographers.edit.services')}</legend>
                    {options.services.map((code) => (
                        <label key={code} className="flex min-h-11 items-center gap-3 text-[15px]">
                            <input
                                type="checkbox"
                                className="accent-pitch size-5"
                                checked={form.data.services.includes(code)}
                                onChange={(e) => toggleService(code, e.target.checked)}
                            />
                            {t(`photo_services.${code}`)}
                        </label>
                    ))}
                    <FieldError message={servicesError} />
                </fieldset>
                <div className="grid gap-3 sm:grid-cols-2">
                    <label className={fieldLabel}>
                        {t('photographers.edit.rate')}
                        <input
                            type="number"
                            inputMode="numeric"
                            min={1}
                            max={options.maxRate}
                            step={1}
                            className={inputClass}
                            value={form.data.rate_from}
                            onChange={(e) => form.setData('rate_from', e.target.value)}
                            dir="ltr"
                            aria-invalid={!!errors.rate_from}
                        />
                        <FieldError message={errors.rate_from} />
                    </label>
                    <label className={fieldLabel}>
                        {t('photographers.edit.currency')}
                        <select
                            className={inputClass}
                            value={form.data.rate_currency}
                            onChange={(e) => form.setData('rate_currency', e.target.value)}
                            aria-invalid={!!errors.rate_currency}
                        >
                            {options.currencies.map((c) => (
                                <option key={c} value={c}>
                                    {currencyName(c)}
                                </option>
                            ))}
                        </select>
                        <FieldError message={errors.rate_currency} />
                    </label>
                </div>
                <label className={fieldLabel}>
                    {t('photographers.edit.delivery')}
                    <select
                        className={inputClass}
                        value={form.data.delivery_hours}
                        onChange={(e) => form.setData('delivery_hours', e.target.value)}
                        aria-invalid={!!errors.delivery_hours}
                    >
                        <option value="">{t('photographers.edit.delivery_none')}</option>
                        {options.deliveryHours.map((h) => (
                            <option key={h} value={String(h)}>
                                {t('photographers.card.delivery', { hours: number(h) })}
                            </option>
                        ))}
                    </select>
                    <FieldError message={errors.delivery_hours} />
                </label>
                <label className="flex min-h-11 items-center gap-3 text-[15px]">
                    <input
                        type="checkbox"
                        className="accent-pitch size-5"
                        checked={form.data.listed}
                        onChange={(e) => form.setData('listed', e.target.checked)}
                    />
                    {t('photographers.edit.listed')}
                </label>
                <label className="flex min-h-11 items-center gap-3 text-[15px]">
                    <input
                        type="checkbox"
                        className="accent-pitch size-5"
                        checked={form.data.pro_requested}
                        onChange={(e) => form.setData('pro_requested', e.target.checked)}
                    />
                    {t('photographers.edit.pro')}
                </label>
                <FieldError message={errors.listed ?? errors.pro_requested} />
                <p className="text-mute text-[13px]">{t('photographers.edit.private')}</p>
                <div className="mt-2 flex flex-wrap justify-end gap-2.5">
                    <Dialog.Close type="button" className={btnGhost}>
                        {t('passport.edit.cancel')}
                    </Dialog.Close>
                    <button type="submit" disabled={form.processing} className={btnSun}>
                        {t('passport.edit.save')}
                    </button>
                </div>
            </form>
        </Shell>
    );
}
