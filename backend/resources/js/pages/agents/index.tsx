import { fieldLabel, fold, LicenceBadge, licenceStateKey, panel, DirectoryDialog as Shell } from '@/components/network/directory';
import { ProfileReportDialog, ReportProfileButton, TeamHiddenNote, type ProfileToReport } from '@/components/network/profile-report';
import { directoryOrder, ShowMore, useMorePages, withParams, wordParams } from '@/components/network/show-more';
import { btnGhost, btnPitch, btnSun } from '@/components/opportunities/offer-card';
import { CountryOptions, FieldError, inputClass, useLanguageName } from '@/components/passport/fields';
import { openAuthDialog } from '@/components/site/account-menu';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { pagePath } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Head, Link, router, useForm } from '@inertiajs/react';
import * as Dialog from '@radix-ui/react-dialog';
import { FormEvent, useMemo, useState } from 'react';

/** What the directory shows of an agent's profile: everything is declared by the agent. */
interface ProfileData {
    country: string;
    work_countries: string[];
    languages: string[];
    other_languages: string | null;
    licence_number: string;
    licence_body: string | null;
    specialities: string | null;
    represents_minors: boolean;
    /** The Contactfoot team checked the licence in FIFA's directory (Administration page). */
    licence_checked: boolean;
    /** The Contactfoot team could not confirm the licence (Administration page). */
    licence_not_confirmed: boolean;
}

interface Agent extends ProfileData {
    id: number;
    name: string | null;
    /** The agent's place in the directory's order (App\Services\DirectoryPages). */
    pos: string;
}

/** [value, number of agents] over the whole directory. */
type Counts = [string, number][];

interface Options {
    countries: { code: string; continent: string }[];
    continents: string[];
    languages: string[];
    maxWorkCountries: number;
    maxOtherLanguages: number;
    maxLicenceNumber: number;
    maxLicenceBody: number;
    maxSpecialities: number;
    maxMessage: number;
}

interface Props {
    stats: { open_offers: number; countries_covered: number; new_today: number };
    /** The first page (the first 300 agents). */
    agents: Agent[];
    /** Where "Show more" goes on, null when every agent is on the page. */
    more: string | null;
    /** The filters' option lists with their counts over the whole directory (minors: agents who represent under-18s). */
    facets: { countries: Counts; languages: Counts; minors: number };
    viewer: { id: number | null; isAgent: boolean; contactBlock: string | null };
    /** teamHidden: hidden by the Contactfoot team after a report, with its reason (decisions.md 2026-12-31). */
    myProfile: (ProfileData & { listed: boolean; teamHidden: { reason: string | null } | null }) | null;
    options: Options;
    openEdit: boolean;
}

const FIFA_DIRECTORY = 'https://legal.fifa.com/transfer-system/agents';
const SUBJECTS = ['representation', 'offer_advice', 'general'] as const;

/** The agent's country, then the other countries they place players in. */
const countriesOf = (a: ProfileData) => [a.country, ...a.work_countries];

export default function Agents({ stats, agents, more, facets, viewer, myProfile, options, openEdit }: Props) {
    const t = useT();
    const { number, intl } = useLocale();
    const label = useLabels();
    const languageName = useLanguageName();
    const [q, setQ] = useState('');
    const [country, setCountry] = useState('');
    const [language, setLanguage] = useState('');
    const [minors, setMinors] = useState(false);
    const [contact, setContact] = useState<Agent | null>(null);
    const [reporting, setReporting] = useState<ProfileToReport | null>(null);
    const [editing, setEditing] = useState(openEdit && viewer.isAgent);
    const pages = useMorePages(agents, more, directoryOrder);

    // Filter lists with real counts (agents in the whole directory per country / language, from the server).
    const { countryList, languageList } = useMemo(() => {
        const collator = new Intl.Collator(intl);
        const sorted = (counts: Counts, name: (code: string) => string) =>
            counts.map(([code, n]) => ({ code, n, name: name(code) })).sort((a, b) => collator.compare(a.name, b.name));
        return {
            countryList: sorted(facets.countries, (c) => label.country(c)),
            languageList: sorted(facets.languages, (l) => languageName(l)),
        };
    }, [facets, label, languageName, intl]);

    const words = useMemo(() => fold(q).split(/\s+/).filter(Boolean), [q]);
    const matches = (a: Agent) => {
        if (country && !countriesOf(a).includes(country)) return false;
        if (language && !a.languages.includes(language)) return false;
        if (minors && !a.represents_minors) return false;
        if (words.length === 0) return true;
        const text = fold(
            [
                a.name,
                ...countriesOf(a).map((c) => label.country(c)),
                ...a.languages.map((l) => languageName(l)),
                a.other_languages,
                a.specialities,
                a.licence_body,
            ]
                .filter(Boolean)
                .join(' '),
        );
        return words.every((w) => text.includes(w));
    };
    // Each set of filters loads its own "Show more" pages ('' = no filter: the first page's own pages).
    const filtered = words.length > 0 || country || language || minors;
    const key = filtered ? JSON.stringify([words, country, language, minors]) : '';
    const view = pages.view(key, matches);
    const shown = view.items;
    const loadMore = () =>
        pages.load(key, (after) =>
            withParams(route('agents.more'), {
                after,
                country,
                language,
                minors: minors ? '1' : '',
                ...wordParams(words, {
                    countries: facets.countries.map(([code]) => ({ code, folded: fold(label.country(code)) })),
                    languages: facets.languages.map(([code]) => ({ code, folded: fold(languageName(code)) })),
                }),
            }),
        );

    return (
        <SiteLayout
            hero={
                <SiteHero
                    title={t('agents.hero.title')}
                    subtitle={t('agents.hero.subtitle')}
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
            <Head title={t('nav.agents')} />

            {viewer.isAgent && <MyProfilePanel profile={myProfile} onEdit={() => setEditing(true)} />}

            <section className="border-line bg-mint/60 flex flex-wrap items-center justify-between gap-4 rounded-[14px] border p-[18px] dark:bg-transparent">
                <div className="min-w-0">
                    <h2 className="text-[22px] leading-tight">{t('agents.unsure.title')}</h2>
                    <p className="text-mute mt-1.5 text-sm">{t('agents.unsure.text')}</p>
                </div>
                <div className="flex flex-wrap gap-2.5">
                    <a href={FIFA_DIRECTORY} target="_blank" rel="noopener noreferrer" className={btnGhost}>
                        {t('agents.unsure.fifa')}
                    </a>
                    <Link href={pagePath('protect')} className={btnSun}>
                        {t('agents.unsure.check')}
                    </Link>
                </div>
            </section>

            <div className="mt-4 grid gap-2.5 sm:grid-cols-2 lg:grid-cols-[minmax(0,2fr)_repeat(3,minmax(0,1fr))]">
                <input
                    type="search"
                    className={cn(inputClass, 'sm:col-span-2 lg:col-span-1')}
                    value={q}
                    onChange={(e) => setQ(e.target.value)}
                    placeholder={t('agents.filters.search')}
                    aria-label={t('agents.filters.search')}
                    dir="auto"
                />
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
                    value={language}
                    onChange={(e) => setLanguage(e.target.value)}
                    aria-label={t('agents.filters.language')}
                >
                    <option value="">{t('agents.filters.all_languages')}</option>
                    {languageList.map((l) => (
                        <option key={l.code} value={l.code}>
                            {`${l.name} (${number(l.n)})`}
                        </option>
                    ))}
                </select>
                <select
                    className={inputClass}
                    value={minors ? '1' : ''}
                    onChange={(e) => setMinors(e.target.value === '1')}
                    aria-label={t('agents.filters.minors_label')}
                >
                    <option value="">{t('agents.filters.all_agents')}</option>
                    <option value="1">{`${t('agents.filters.minors')} (${number(facets.minors)})`}</option>
                </select>
            </div>

            <div aria-live="polite" className="mt-4">
                {shown.length === 0 ? (
                    <p className={cn(panel, 'text-mute text-center')}>
                        {agents.length === 0 ? t('agents.empty.none') : view.end !== null ? t('directory.more.none_yet') : t('agents.empty.filtered')}
                    </p>
                ) : (
                    <ul className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4">
                        {shown.map((a) => (
                            <li key={a.id}>
                                <AgentCard
                                    agent={a}
                                    own={a.id === viewer.id}
                                    signedIn={viewer.id !== null}
                                    onContact={() => setContact(a)}
                                    onReport={() =>
                                        setReporting({ url: route('profiles.report', { directory: 'agent', user: a.id }), name: a.name ?? '' })
                                    }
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
                    label={t('agents.more.show')}
                    none={t('agents.more.none')}
                />
            </div>
            <p className="text-mute mt-4 text-[13px]">{t('protect.agent.not_checked')}</p>

            <ContactDialog agent={contact} viewer={viewer} maxMessage={options.maxMessage} onClose={() => setContact(null)} />
            <ProfileReportDialog profile={reporting} onClose={() => setReporting(null)} />
            {viewer.isAgent && <EditDialog open={editing} profile={myProfile} options={options} onClose={() => setEditing(false)} />}
        </SiteLayout>
    );
}

/** Country · other countries, e.g. "Morocco · Spain". */
function useCountriesLine() {
    const label = useLabels();
    return (a: ProfileData) =>
        countriesOf(a)
            .map((c) => label.country(c))
            .join(' · ');
}

function AgentCard({
    agent: a,
    own,
    signedIn,
    onContact,
    onReport,
}: {
    agent: Agent;
    own: boolean;
    signedIn: boolean;
    onContact: () => void;
    onReport: () => void;
}) {
    const t = useT();
    const languageName = useLanguageName();
    const countriesLine = useCountriesLine();
    const languages = [...a.languages.map((l) => languageName(l)), a.other_languages].filter(Boolean).join(', ');

    return (
        <article className={cn(panel, 'flex h-full flex-col')}>
            <div>
                <LicenceBadge checked={a.licence_checked} notConfirmed={a.licence_not_confirmed} />
            </div>
            <h3 className="mt-2.5 text-[22px] leading-tight break-words" dir="auto">
                {a.name}
            </h3>
            <p className="text-mute text-sm">{countriesLine(a)}</p>
            <div className="text-mute mt-2.5 flex flex-1 flex-col gap-0.5 text-sm">
                {a.specialities && (
                    <p className="break-words" dir="auto">
                        {a.specialities}
                    </p>
                )}
                {languages && (
                    <p className="break-words">
                        {t('agents.card.languages')} <span dir="auto">{languages}</span>
                    </p>
                )}
                <p className="break-words">
                    {t('agents.card.licence')} <span dir="auto">{[a.licence_body, a.licence_number].filter(Boolean).join(' · ')}</span>
                </p>
                {a.represents_minors && <p>{t('agents.card.minors')}</p>}
            </div>
            {own ? (
                <p className="bg-soft mt-3 rounded-[10px] px-3 py-2 text-sm font-semibold">{t('agents.card.you')}</p>
            ) : (
                <div className="mt-3 flex flex-wrap items-center gap-x-4 gap-y-1">
                    <button type="button" onClick={onContact} className={btnPitch}>
                        {t('agents.card.contact')}
                    </button>
                    <ReportProfileButton name={a.name ?? ''} signedIn={signedIn} onReport={onReport} />
                </div>
            )}
        </article>
    );
}

function MyProfilePanel({ profile, onEdit }: { profile: Props['myProfile']; onEdit: () => void }) {
    const t = useT();
    const text = !profile ? t('agents.mine.empty') : profile.listed ? t('agents.mine.listed') : t('agents.mine.hidden');
    return (
        <section className={cn(panel, 'mb-4 flex flex-wrap items-center justify-between gap-3')}>
            <div className="min-w-0">
                <h2 className="text-[22px] leading-tight">{t('agents.mine.title')}</h2>
                <p className="text-mute mt-1 text-sm">{text}</p>
                <TeamHiddenNote hidden={profile?.teamHidden} />
            </div>
            <button type="button" onClick={onEdit} className={profile ? btnGhost : btnSun}>
                {profile ? t('agents.mine.edit') : t('agents.mine.fill')}
            </button>
        </section>
    );
}

/**
 * Contact popup (agents_contact.png): opens a conversation in My space › Messages (messages.contact). Guests sign in;
 * under-18s and players without a date of birth see why they can't write to agents (Messages safety rules).
 */
function ContactDialog({
    agent,
    viewer,
    maxMessage,
    onClose,
}: {
    agent: Agent | null;
    viewer: Props['viewer'];
    maxMessage: number;
    onClose: () => void;
}) {
    const t = useT();
    const countriesLine = useCountriesLine();
    const [subject, setSubject] = useState<(typeof SUBJECTS)[number]>('representation');
    const [body, setBody] = useState('');
    const [error, setError] = useState<string | null>(null);
    const [busy, setBusy] = useState(false);
    // A draft stays for the same agent (popup closed by mistake), never for another one (B67).
    const [draftFor, setDraftFor] = useState<number | null>(null);
    if (agent && agent.id !== draftFor) {
        setDraftFor(agent.id);
        setSubject('representation');
        setBody('');
        setError(null);
    }
    // The subject goes first in the message (Messages has no subject line).
    const maxBody = Math.max(100, maxMessage - 120);

    const close = () => {
        setError(null);
        onClose();
    };

    const send = (e: FormEvent) => {
        e.preventDefault();
        if (!agent) return;
        if (body.trim() === '') {
            setError('messages.errors.body_required');
            return;
        }
        setBusy(true);
        setError(null);
        router.post(
            route('messages.contact', agent.id),
            { body: `${t(`agents.contact.subjects.${subject}`)}\n\n${body.trim()}` },
            {
                onSuccess: () => setBody(''),
                onError: (errs) => setError(errs.message ?? errs.body ?? Object.values(errs)[0] ?? 'messages.errors.unavailable'),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <Shell open={agent !== null} onClose={close} title={agent ? t('agents.contact.title', { name: agent.name ?? '' }) : ''}>
            {agent && (
                <>
                    <p className="text-mute mt-1.5 text-sm">
                        {countriesLine(agent)} · {t(licenceStateKey(agent))}
                    </p>
                    {viewer.id === null ? (
                        <>
                            <p className="mt-4">{t('agents.contact.guest')}</p>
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
                                {t('agents.contact.subject')}
                                <select
                                    className={inputClass}
                                    value={subject}
                                    onChange={(e) => setSubject(e.target.value as (typeof SUBJECTS)[number])}
                                >
                                    {SUBJECTS.map((s) => (
                                        <option key={s} value={s}>
                                            {t(`agents.contact.subjects.${s}`)}
                                        </option>
                                    ))}
                                </select>
                            </label>
                            <label className={fieldLabel}>
                                {t('agents.contact.message')}
                                <textarea
                                    className={cn(inputClass, 'min-h-28')}
                                    value={body}
                                    onChange={(e) => {
                                        setBody(e.target.value);
                                        setError(null);
                                    }}
                                    placeholder={t('agents.contact.placeholder')}
                                    maxLength={maxBody}
                                    rows={4}
                                    required
                                    dir="auto"
                                    aria-invalid={!!error}
                                />
                            </label>
                            <FieldError message={error ?? undefined} />
                            <p className="text-mute text-[13px]">{t('agents.contact.reminder')}</p>
                            <div className="mt-2 flex flex-wrap justify-end gap-2.5">
                                <Dialog.Close type="button" className={btnGhost}>
                                    {t('passport.edit.cancel')}
                                </Dialog.Close>
                                <button type="submit" disabled={busy} className={btnPitch}>
                                    {t('agents.contact.send')}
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
    country: string;
    work_countries: string[];
    languages: string[];
    other_languages: string;
    licence_number: string;
    licence_body: string;
    specialities: string;
    represents_minors: boolean;
    listed: boolean;
};

/** An agent fills in their own directory profile (everything declared; the licence is not checked yet). */
function EditDialog({ open, profile, options, onClose }: { open: boolean; profile: Props['myProfile']; options: Options; onClose: () => void }) {
    const t = useT();
    const languageName = useLanguageName();
    const initial = (p: Props['myProfile'] = profile): EditData => ({
        country: p?.country ?? '',
        work_countries: Array.from({ length: options.maxWorkCountries }, (_, i) => p?.work_countries[i] ?? ''),
        languages: p?.languages ?? [],
        other_languages: p?.other_languages ?? '',
        licence_number: p?.licence_number ?? '',
        licence_body: p?.licence_body ?? '',
        specialities: p?.specialities ?? '',
        represents_minors: p?.represents_minors ?? false,
        listed: p?.listed ?? true,
    });
    const form = useForm<EditData>(initial());
    const errors = form.errors as Record<string, string | undefined>;
    const workError = Object.entries(errors).find(([k]) => k.startsWith('work_countries'))?.[1];
    const languageError = Object.entries(errors).find(([k]) => k.startsWith('languages'))?.[1];

    const close = () => {
        form.clearErrors();
        form.setData(initial());
        onClose();
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({ ...d, work_countries: d.work_countries.filter(Boolean) }));
        form.put(route('agents.profile'), {
            preserveScroll: true,
            // Next time, show what was saved: the server drops the base country and repeats from the other countries,
            // and trims the texts (B63).
            onSuccess: (page) => {
                form.setData(initial((page.props as unknown as Props).myProfile));
                onClose();
            },
        });
    };

    const toggleLanguage = (code: string, on: boolean) =>
        form.setData('languages', on ? [...form.data.languages, code] : form.data.languages.filter((l) => l !== code));

    return (
        <Shell open={open} onClose={close} title={t('agents.edit.title')}>
            <p className="text-mute mt-1.5 text-sm">{t('agents.edit.licence_hint')}</p>
            <form onSubmit={submit} className="mt-4 flex flex-col gap-3" noValidate>
                <label className={fieldLabel}>
                    {t('agents.edit.country')}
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
                <fieldset className="flex flex-col gap-1.5">
                    <legend className="mb-1 text-sm font-semibold">{t('agents.edit.work_countries', { count: options.maxWorkCountries })}</legend>
                    {form.data.work_countries.map((code, i) => (
                        <select
                            key={i}
                            className={inputClass}
                            value={code}
                            onChange={(e) =>
                                form.setData(
                                    'work_countries',
                                    form.data.work_countries.map((c, j) => (j === i ? e.target.value : c)),
                                )
                            }
                            aria-label={`${t('agents.edit.work_countries', { count: options.maxWorkCountries })} ${i + 1}`}
                        >
                            <option value="">{t('agents.edit.none')}</option>
                            <CountryOptions options={options} />
                        </select>
                    ))}
                    <FieldError message={workError} />
                </fieldset>
                <fieldset>
                    <legend className="mb-1 text-sm font-semibold">{t('agents.edit.languages')}</legend>
                    <div className="grid grid-cols-2 gap-x-3">
                        {options.languages.map((code) => (
                            <label key={code} className="flex min-h-11 items-center gap-2 text-[15px]">
                                <input
                                    type="checkbox"
                                    className="accent-pitch size-5"
                                    checked={form.data.languages.includes(code)}
                                    onChange={(e) => toggleLanguage(code, e.target.checked)}
                                />
                                {languageName(code)}
                            </label>
                        ))}
                    </div>
                    <FieldError message={languageError} />
                </fieldset>
                <label className={fieldLabel}>
                    {t('agents.edit.other_languages')}
                    <input
                        className={inputClass}
                        value={form.data.other_languages}
                        onChange={(e) => form.setData('other_languages', e.target.value)}
                        maxLength={options.maxOtherLanguages}
                        placeholder={t('agents.edit.other_languages_hint')}
                        dir="auto"
                    />
                    <FieldError message={errors.other_languages} />
                </label>
                <div className="grid gap-3 sm:grid-cols-2">
                    <label className={fieldLabel}>
                        {t('agents.edit.licence_number')}
                        <input
                            className={inputClass}
                            value={form.data.licence_number}
                            onChange={(e) => form.setData('licence_number', e.target.value)}
                            maxLength={options.maxLicenceNumber}
                            required
                            dir="ltr"
                            aria-invalid={!!errors.licence_number}
                        />
                        <FieldError message={errors.licence_number} />
                    </label>
                    <label className={fieldLabel}>
                        {t('agents.edit.licence_body')}
                        <input
                            className={inputClass}
                            value={form.data.licence_body}
                            onChange={(e) => form.setData('licence_body', e.target.value)}
                            maxLength={options.maxLicenceBody}
                            placeholder={t('agents.edit.licence_body_hint')}
                            dir="auto"
                        />
                        <FieldError message={errors.licence_body} />
                    </label>
                </div>
                <label className={fieldLabel}>
                    {t('agents.edit.specialities')}
                    <input
                        className={inputClass}
                        value={form.data.specialities}
                        onChange={(e) => form.setData('specialities', e.target.value)}
                        maxLength={options.maxSpecialities}
                        placeholder={t('agents.edit.specialities_hint')}
                        dir="auto"
                    />
                    <FieldError message={errors.specialities} />
                </label>
                <label className="flex min-h-11 items-center gap-3 text-[15px]">
                    <input
                        type="checkbox"
                        className="accent-pitch size-5"
                        checked={form.data.represents_minors}
                        onChange={(e) => form.setData('represents_minors', e.target.checked)}
                    />
                    {t('agents.edit.minors')}
                </label>
                <label className="flex min-h-11 items-center gap-3 text-[15px]">
                    <input
                        type="checkbox"
                        className="accent-pitch size-5"
                        checked={form.data.listed}
                        onChange={(e) => form.setData('listed', e.target.checked)}
                    />
                    {t('agents.edit.listed')}
                </label>
                <FieldError message={errors.represents_minors ?? errors.listed} />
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
