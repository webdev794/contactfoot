import { CoachCareerSection, CoachEntry } from '@/components/career/coach-entry';
import { DirectoryDialog, fieldLabel, fold, LicenceBadge, licenceStateKey, panel } from '@/components/network/directory';
import { PlayerAvatar } from '@/components/network/player-avatar';
import { ProfileReportDialog, ReportProfileButton, TeamHiddenNote, type ProfileToReport } from '@/components/network/profile-report';
import { directoryOrder, ShowMore, useMorePages, withParams, wordParams } from '@/components/network/show-more';
import { btnGhost, btnPitch, btnSun } from '@/components/opportunities/offer-card';
import { FieldError, inputClass, useLanguageName } from '@/components/passport/fields';
import { openAuthDialog } from '@/components/site/account-menu';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { pagePath } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Head, Link, router } from '@inertiajs/react';
import * as Dialog from '@radix-ui/react-dialog';
import { FormEvent, useMemo, useState } from 'react';

/** What the directory shows of a coach passport: everything is declared by the coach. */
interface Coach {
    id: number;
    name: string;
    country: string | null;
    licence: string | null;
    /** The Contactfoot team checked the licence (Administration page). */
    licence_checked: boolean;
    /** The Contactfoot team could not confirm the licence (Administration page). */
    licence_not_confirmed: boolean;
    speciality: string | null;
    languages: string[];
    /** codes/coach_availability.json: available | employed */
    availability_status: string | null;
    /** Free text, e.g. "From January 2027". */
    availability: string | null;
    current_club: string | null;
    /** Coaches in women's football (declared in My passport). */
    womens_football: boolean;
    /** My career (coaches): the role still held (the latest started) and its club. */
    current_role: { role: string; club: string } | null;
    /** Number of coaching career entries, and the latest of them (at most 10). */
    career_count: number;
    /** At least one diploma verified by the Contactfoot team (Coach CV). */
    verified_diplomas: boolean;
    /** The viewer's short-lived link to the profile photo, or null (initials). */
    photo: string | null;
    career: CoachEntry[];
    /** The coach's place in the directory's order (App\Services\DirectoryPages). */
    pos: string;
}

/** [value, number of coaches] over the whole directory. */
type Counts = [string, number][];

interface Props {
    stats: { open_offers: number; countries_covered: number; new_today: number };
    /** The first page (the first 300 coaches). */
    coaches: Coach[];
    /** Where "Show more" goes on, null when every coach is on the page. */
    more: string | null;
    /** The filters' option lists with their counts over the whole directory. */
    facets: { countries: Counts; specialities: Counts; licences: Counts; availability: Counts; languages: Counts };
    viewer: { id: number | null; isCoach: boolean; contactBlock: string | null };
    /** The signed-in coach's own passport, if any; teamHidden: hidden by the Contactfoot team after a report, with its reason. */
    myProfile: { listed: boolean; minor: boolean; teamHidden: { reason: string | null } | null } | null;
    options: { specialities: string[]; availability: string[]; maxMessage: number };
}

/** "caf  b" and "CAF B" are one licence level in the filter (CoachesController::licenceLevel on the server). */
const licenceLevel = (licence: string | null) => (licence ?? '').trim().replace(/\s+/g, ' ').toUpperCase();

export default function Coaches({ stats, coaches, more, facets, viewer, myProfile, options }: Props) {
    const t = useT();
    const { number, intl } = useLocale();
    const label = useLabels();
    const languageName = useLanguageName();
    const [q, setQ] = useState('');
    const [country, setCountry] = useState('');
    const [speciality, setSpeciality] = useState('');
    const [licence, setLicence] = useState('');
    const [availability, setAvailability] = useState('');
    const [language, setLanguage] = useState('');
    const [contact, setContact] = useState<Coach | null>(null);
    const [reporting, setReporting] = useState<ProfileToReport | null>(null);
    const pages = useMorePages(coaches, more, directoryOrder);

    // Filter lists with real counts (coaches in the whole directory per value, from the server); only values that exist.
    const lists = useMemo(() => {
        const collator = new Intl.Collator(intl);
        const sorted = (counts: Counts, name: (code: string) => string) =>
            counts.map(([code, count]) => ({ code, count, name: name(code) })).sort((a, b) => collator.compare(a.name, b.name));
        const bySpeciality = new Map(facets.specialities);
        const byAvailability = new Map(facets.availability);
        return {
            countries: sorted(facets.countries, (c) => label.country(c)),
            specialities: options.specialities
                .filter((s) => bySpeciality.has(s))
                .map((s) => ({ code: s, count: bySpeciality.get(s)!, name: label.position(s) })),
            licences: sorted(facets.licences, (l) => l),
            availability: options.availability
                .filter((a) => byAvailability.has(a))
                .map((a) => ({ code: a, count: byAvailability.get(a)!, name: t(`coach_availability.${a}`) })),
            languages: sorted(facets.languages, (l) => languageName(l)),
        };
    }, [facets, options, label, languageName, intl, t]);

    const words = useMemo(() => fold(q).split(/\s+/).filter(Boolean), [q]);
    const matches = (c: Coach) => {
        if (country && c.country !== country) return false;
        if (speciality && c.speciality !== speciality) return false;
        if (licence && licenceLevel(c.licence) !== licence) return false;
        if (availability && c.availability_status !== availability) return false;
        if (language && !c.languages.includes(language)) return false;
        if (words.length === 0) return true;
        const text = fold(
            [
                c.name,
                label.country(c.country),
                label.position(c.speciality),
                c.licence,
                c.current_club,
                ...c.languages.map((l) => languageName(l)),
                // My career: the clubs and teams coached.
                ...c.career.map((e) => e.club_name),
            ]
                .filter(Boolean)
                .join(' '),
        );
        return words.every((w) => text.includes(w));
    };
    // Each set of filters loads its own "Show more" pages ('' = no filter: the first page's own pages).
    const filtered = words.length > 0 || country || speciality || licence || availability || language;
    const key = filtered ? JSON.stringify([words, country, speciality, licence, availability, language]) : '';
    const view = pages.view(key, matches);
    const shown = view.items;
    const loadMore = () =>
        pages.load(key, (after) =>
            withParams(route('coaches.more'), {
                after,
                country,
                speciality,
                licence,
                availability,
                language,
                ...wordParams(words, {
                    countries: facets.countries.map(([code]) => ({ code, folded: fold(label.country(code)) })),
                    positions: facets.specialities.map(([code]) => ({ code, folded: fold(label.position(code)) })),
                    languages: facets.languages.map(([code]) => ({ code, folded: fold(languageName(code)) })),
                }),
            }),
        );

    const select = (value: string, set: (v: string) => void, aria: string, all: string, items: { code: string; count: number; name: string }[]) => (
        <select className={inputClass} value={value} onChange={(e) => set(e.target.value)} aria-label={aria}>
            <option value="">{all}</option>
            {items.map((i) => (
                <option key={i.code} value={i.code}>
                    {`${i.name} (${number(i.count)})`}
                </option>
            ))}
        </select>
    );

    return (
        <SiteLayout
            hero={
                <SiteHero
                    title={t('coaches.hero.title')}
                    subtitle={t('coaches.hero.subtitle')}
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
            <Head title={t('nav.coaches')} />

            {viewer.isCoach ? <MyListingPanel profile={myProfile} /> : <JoinPanel guest={viewer.id === null} />}

            <div className="mt-4 grid gap-2.5 sm:grid-cols-2 lg:grid-cols-3">
                <input
                    type="search"
                    className={inputClass}
                    value={q}
                    onChange={(e) => setQ(e.target.value)}
                    placeholder={t('coaches.filters.search')}
                    aria-label={t('coaches.filters.search')}
                    dir="auto"
                />
                {select(country, setCountry, t('agents.filters.country'), t('agents.filters.all_countries'), lists.countries)}
                {select(speciality, setSpeciality, t('passport.edit.speciality'), t('coaches.filters.all_specialities'), lists.specialities)}
                {select(licence, setLicence, t('coaches.filters.licence'), t('coaches.filters.all_licences'), lists.licences)}
                {select(availability, setAvailability, t('passport.edit.availability'), t('coaches.filters.all_availability'), lists.availability)}
                {select(language, setLanguage, t('agents.filters.language'), t('agents.filters.all_languages'), lists.languages)}
            </div>

            <div aria-live="polite" className="mt-4">
                {shown.length === 0 ? (
                    <p className={cn(panel, 'text-mute text-center')}>
                        {coaches.length === 0
                            ? t('coaches.empty.none')
                            : view.end !== null
                              ? t('directory.more.none_yet')
                              : t('coaches.empty.filtered')}
                    </p>
                ) : (
                    <ul className="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                        {shown.map((c) => (
                            <li key={c.id} className="min-w-0">
                                <CoachCard
                                    coach={c}
                                    own={c.id === viewer.id}
                                    signedIn={viewer.id !== null}
                                    onMessage={() => setContact(c)}
                                    onReport={() => setReporting({ url: route('profiles.report', { directory: 'coach', user: c.id }), name: c.name })}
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
                    label={t('coaches.more.show')}
                    none={t('coaches.more.none')}
                />
            </div>
            <p className="text-mute mt-4 text-[13px]">{t('coaches.note')}</p>

            <MessageDialog coach={contact} viewer={viewer} maxMessage={options.maxMessage} onClose={() => setContact(null)} />
            <ProfileReportDialog profile={reporting} onClose={() => setReporting(null)} />
        </SiteLayout>
    );
}

const tag = 'inline-flex items-center rounded-full bg-soft px-2.5 py-0.5 text-[13px] font-semibold';

/** "Senegal · Licence CAF A" */
function useMetaLine() {
    const t = useT();
    const label = useLabels();
    return (c: Coach) =>
        [label.country(c.country), c.licence ? t('coaches.card.licence', { licence: c.licence }) : t('coaches.card.no_licence')]
            .filter(Boolean)
            .join(' · ');
}

function CoachCard({
    coach: c,
    own,
    signedIn,
    onMessage,
    onReport,
}: {
    coach: Coach;
    own: boolean;
    signedIn: boolean;
    onMessage: () => void;
    onReport: () => void;
}) {
    const t = useT();
    const label = useLabels();
    const languageName = useLanguageName();
    const metaLine = useMetaLine();
    // My career's role still held replaces the passport's "current club" line (same club, said with the role).
    const currentClub = c.current_role ? null : c.current_club;

    return (
        <article className={cn(panel, 'flex h-full flex-col')}>
            <div className="flex items-center gap-3">
                {/* B296 / B298: decorative (the name is the heading next to it); the initials when the link fails. */}
                <PlayerAvatar url={c.photo} name={c.name} decorative className="size-14 text-[22px]" />
                <div className="min-w-0">
                    <h3 className="text-[22px] leading-tight [overflow-wrap:anywhere]" dir="auto">
                        {c.name}
                    </h3>
                    <p className="text-mute text-sm break-words">{metaLine(c)}</p>
                </div>
            </div>
            {c.licence && (
                <div className="mt-2.5">
                    <LicenceBadge checked={c.licence_checked} notConfirmed={c.licence_not_confirmed} />
                </div>
            )}
            <ul className="mt-2.5 flex flex-wrap gap-1.5">
                {c.speciality && (
                    <li>
                        <span className={tag}>{label.position(c.speciality)}</span>
                    </li>
                )}
                {c.languages.length > 0 && (
                    <li>
                        <span className={tag}>{c.languages.map((l) => languageName(l)).join(', ')}</span>
                    </li>
                )}
                {c.womens_football && (
                    <li>
                        <span className={tag}>{t('opportunities.tag.womens')}</span>
                    </li>
                )}
                {c.verified_diplomas && (
                    <li>
                        <span className={tag}>{t('coach_cv.diplomas')}</span>
                    </li>
                )}
                {c.availability_status && (
                    <li>
                        <span className={cn(tag, c.availability_status === 'available' && 'bg-sun text-[#2b2000]')}>
                            {t(`coach_availability.${c.availability_status}`)}
                        </span>
                    </li>
                )}
            </ul>
            <div className="text-mute mt-2 flex flex-1 flex-col gap-0.5 text-sm">
                {c.availability && (
                    <p className="[overflow-wrap:anywhere]">
                        {t('passport.label_value', { label: t('passport.edit.availability'), value: '' })}
                        <span dir="auto">{c.availability}</span>
                    </p>
                )}
                {c.current_role && (
                    <p className="[overflow-wrap:anywhere]">
                        {t('passport.label_value', { label: t('coaches.card.current_role'), value: '' })}
                        {label.position(c.current_role.role)} · <bdi>{c.current_role.club}</bdi>
                    </p>
                )}
                {currentClub && (
                    <p className="[overflow-wrap:anywhere]">
                        {t('passport.label_value', { label: t('opportunities.card.current_club'), value: '' })}
                        <span dir="auto">{currentClub}</span>
                    </p>
                )}
                <CoachCareerSection entries={c.career} count={c.career_count} />
            </div>
            {own ? (
                <p className="bg-soft mt-3 rounded-[10px] px-3 py-2 text-sm font-semibold">{t('agents.card.you')}</p>
            ) : (
                <div className="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1">
                    <button type="button" onClick={onMessage} className={btnPitch}>
                        {t('coaches.card.message')}
                    </button>
                    <ReportProfileButton name={c.name} signedIn={signedIn} onReport={onReport} />
                </div>
            )}
        </article>
    );
}

/** "Are you a coach?" (prototype): coaching offers for everyone, account creation for guests. */
function JoinPanel({ guest }: { guest: boolean }) {
    const t = useT();
    return (
        <section className="border-line bg-mint/60 flex flex-wrap items-center justify-between gap-4 rounded-[14px] border p-[18px] dark:bg-transparent">
            <div className="min-w-0">
                <h2 className="text-[22px] leading-tight">{t('coaches.join.title')}</h2>
                <p className="text-mute mt-1.5 text-sm">{t('coaches.join.text')}</p>
            </div>
            <div className="flex flex-wrap gap-2.5">
                <Link href={`${pagePath('opportunities')}?role=coach`} className={btnGhost}>
                    {t('coaches.join.offers')}
                </Link>
                {guest && (
                    <button type="button" onClick={() => openAuthDialog('create')} className={btnSun}>
                        {t('coaches.join.create')}
                    </button>
                )}
            </div>
        </section>
    );
}

/** A coach's own listing: shown / hidden (saved at once, limiter "coaches"), and the passport to edit it. */
function MyListingPanel({ profile }: { profile: Props['myProfile'] }) {
    const t = useT();
    const [busy, setBusy] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const text = !profile
        ? t('coaches.mine.empty')
        : profile.minor
          ? t('coaches.mine.minor')
          : profile.listed
            ? t('coaches.mine.listed')
            : t('coaches.mine.hidden');

    const toggle = () => {
        if (!profile) return;
        setBusy(true);
        setError(null);
        router.put(
            route('coaches.listing'),
            { listed: !profile.listed },
            {
                preserveScroll: true,
                onError: (errs) => setError(errs.listed ?? Object.values(errs)[0] ?? 'coaches.errors.invalid'),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <section className={cn(panel, 'flex flex-wrap items-center justify-between gap-3')}>
            <div className="min-w-0">
                <h2 className="text-[22px] leading-tight">{t('coaches.mine.title')}</h2>
                <p className="text-mute mt-1 text-sm">{text}</p>
                <TeamHiddenNote hidden={profile?.teamHidden} />
                <FieldError message={error ?? undefined} />
            </div>
            <div className="flex flex-wrap gap-2.5">
                <Link href={`${pagePath('opportunities')}?role=coach`} className={btnGhost}>
                    {t('coaches.join.offers')}
                </Link>
                <Link href={`${pagePath('passport')}?edit=1`} className={profile ? btnGhost : btnSun}>
                    {profile ? t('coaches.mine.edit') : t('coaches.join.create')}
                </Link>
                {profile && !profile.minor && (
                    <button type="button" onClick={toggle} disabled={busy} className={profile.listed ? btnGhost : btnSun}>
                        {profile.listed ? t('coaches.mine.hide') : t('coaches.mine.show')}
                    </button>
                )}
            </div>
        </section>
    );
}

/**
 * "Message" (coaches_message.png): the first message opens a conversation in My space › Messages (messages.contact).
 * Guests sign in; under-18s and players without a date of birth see why they can't write (Messages safety rules).
 */
function MessageDialog({
    coach,
    viewer,
    maxMessage,
    onClose,
}: {
    coach: Coach | null;
    viewer: Props['viewer'];
    maxMessage: number;
    onClose: () => void;
}) {
    const t = useT();
    const metaLine = useMetaLine();
    const [body, setBody] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    // A draft stays for the same coach (popup closed by mistake), never for another one (B67).
    const [draftFor, setDraftFor] = useState<number | null>(null);
    if (coach && coach.id !== draftFor) {
        setDraftFor(coach.id);
        setBody('');
        setError(null);
    }

    const close = () => {
        setError(null);
        onClose();
    };

    const send = (e: FormEvent) => {
        e.preventDefault();
        if (!coach) return;
        if (body.trim() === '') {
            setError('messages.errors.body_required');
            return;
        }
        setBusy(true);
        setError(null);
        router.post(
            route('messages.contact', coach.id),
            { body: body.trim() },
            {
                onSuccess: () => setBody(''),
                onError: (errs) => setError(errs.message ?? errs.body ?? Object.values(errs)[0] ?? 'messages.errors.unavailable'),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <DirectoryDialog open={coach !== null} onClose={close} title={coach ? t('coaches.contact.title', { name: coach.name }) : ''}>
            {coach && (
                <>
                    <p className="text-mute mt-1.5 text-sm">
                        {metaLine(coach)}
                        {coach.licence && ` · ${t(licenceStateKey(coach))}`}
                    </p>
                    {viewer.id === null ? (
                        <>
                            <p className="mt-4">{t('coaches.contact.guest')}</p>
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
                    ) : viewer.contactBlock ? (
                        <>
                            <p role="alert" className="bg-sun/30 mt-4 rounded-[10px] p-3 text-sm">
                                {t(`messages.errors.${viewer.contactBlock}`)}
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
                                {t('coaches.contact.message')}
                                <textarea
                                    className={cn(inputClass, 'min-h-28')}
                                    value={body}
                                    onChange={(e) => {
                                        setBody(e.target.value);
                                        setError(null);
                                    }}
                                    placeholder={t('coaches.contact.placeholder')}
                                    maxLength={maxMessage}
                                    rows={4}
                                    required
                                    dir="auto"
                                    aria-invalid={!!error}
                                />
                            </label>
                            <FieldError message={error ?? undefined} />
                            <p className="text-mute text-[13px]">{t('messages.safety')}</p>
                            <div className="mt-2 flex flex-wrap justify-end gap-2.5">
                                <Dialog.Close type="button" className={btnGhost}>
                                    {t('passport.edit.cancel')}
                                </Dialog.Close>
                                <button type="submit" disabled={busy} className={btnPitch}>
                                    {t('coaches.contact.send')}
                                </button>
                            </div>
                        </form>
                    )}
                </>
            )}
        </DirectoryDialog>
    );
}
