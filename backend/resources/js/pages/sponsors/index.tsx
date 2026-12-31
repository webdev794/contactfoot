import { fieldLabel, LicenceBadge, linkBtn, panel, DirectoryDialog as Shell } from '@/components/network/directory';
import { ProfileReportDialog, ReportProfileButton, TeamHiddenNote, type ProfileToReport } from '@/components/network/profile-report';
import { btnGhost, btnPitch, btnSun } from '@/components/opportunities/offer-card';
import { CountryOptions, FieldError, inputClass } from '@/components/passport/fields';
import { openAuthDialog } from '@/components/site/account-menu';
import { MessageButton } from '@/components/site/message-button';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { initials } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Head, router, useForm } from '@inertiajs/react';
import * as Dialog from '@radix-ui/react-dialog';
import { FormEvent, useState } from 'react';

/** What the page shows of a sponsor's programme: everything is declared by the sponsor. */
interface ProfileData {
    name: string;
    /** codes/sponsor_kinds.json */
    kind: string;
    country: string;
    /** What players get (kit, data, plans…); never money (checked on save). */
    offer: string;
    /** The Contactfoot team checked the profile (Administration page). */
    checked: boolean;
    /** The Contactfoot team could not confirm the profile (Administration page). */
    not_confirmed: boolean;
    /** The sponsor marked it "Women's football programme" (shown as saved; also listed on Football › Women's football). */
    womens: boolean;
}

/** One of the viewer's own applications (B83: one for themselves and/or one per child). */
interface MyApplication {
    id: number;
    for_child: boolean;
    /** The viewer's child (parent's own view only; the sponsor never gets the child's name or id). */
    child_id: number | null;
    child_name: string | null;
    /** B86: the child turned 18, so this application has ended (hidden from the sponsor; the child may apply himself). */
    ended: boolean;
}

interface Sponsor extends ProfileData {
    id: number;
    /** The viewer's applications to this sponsor. */
    applications: MyApplication[];
}

/** Who an application is for: "self" or "child:<id>". */
type ApplyChoice = string;

interface Received {
    id: number;
    user_id: number;
    name: string;
    /** A parent or guardian applied for a child under 18: only the parent is shown. */
    for_child: boolean;
    position: string | null;
    country: string | null;
    applied_at: string | null;
}

interface Options {
    countries: { code: string; continent: string }[];
    continents: string[];
    kinds: string[];
    /** codes/sponsor_packs.json */
    packs: string[];
    maxName: number;
    maxOffer: number;
}

/**
 * Part 2b (B84): where the sponsor's own name and text stand. New or changed texts wait for the Contactfoot team; players
 * see the last approved ones (`public`; null: none yet, so the profile is not on the page).
 */
interface Review {
    state: 'approved' | 'pending' | 'refused';
    /** The team's reason for a refusal. */
    reason: string | null;
    sent_at: string | null;
    public: { name: string; offer: string } | null;
}

interface Props {
    stats: { open_offers: number; countries_covered: number; new_today: number };
    sponsors: Sponsor[];
    viewer: {
        id: number | null;
        isSponsor: boolean;
        /** An adult player with a date of birth applies for themselves. */
        canSelf: boolean;
        /** A parent or guardian of a linked child (consent given) applies for the child. */
        canChild: boolean;
        /** The children the viewer may apply for (first names, the parent's own view). */
        children: { id: number; name: string }[];
        /** Why this account can't apply at all: suspended | wrong_role | minor | date_of_birth_required. */
        applyBlock: string | null;
    };
    myProfile:
        | (ProfileData & {
              listed: boolean;
              /** Hidden by the Contactfoot team after a report, with its reason (decisions.md 2026-12-31). */
              teamHidden: { reason: string | null } | null;
              pack: string | null;
              pack_requested_at: string | null;
              /** The team's status of the pack request (Administration › Requests); null without a pack. Never the team's note. */
              pack_status: 'waiting' | 'contacted' | 'closed' | null;
              pack_status_at: string | null;
              review: Review;
          })
        | null;
    received: Received[];
    options: Options;
    openEdit: boolean;
}

/** A card's tag (as on Network › Coaches). */
const tag = 'inline-flex items-center rounded-full bg-soft px-2.5 py-0.5 text-[13px] font-semibold';

function useShortDate() {
    const { intl } = useLocale();
    return (iso: string) => new Intl.DateTimeFormat(intl, { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(iso));
}

export default function Sponsors({ stats, sponsors, viewer, myProfile, received, options, openEdit }: Props) {
    const t = useT();
    const { number } = useLocale();
    const [applying, setApplying] = useState<Sponsor | null>(null);
    const [reporting, setReporting] = useState<ProfileToReport | null>(null);
    const [editing, setEditing] = useState(openEdit && viewer.isSponsor);
    const [presetPack, setPresetPack] = useState<string | null>(null);
    const [askOther, setAskOther] = useState(false);

    // "Become a sponsor": guests create a Sponsor account, sponsors ask for the pack in their profile, others are told
    // that packs are for Sponsor accounts.
    const become = (pack: string) => {
        if (viewer.id === null) openAuthDialog('create', 'sponsor');
        else if (viewer.isSponsor) {
            setPresetPack(pack);
            setEditing(true);
        } else setAskOther(true);
    };

    return (
        <SiteLayout
            hero={
                <SiteHero
                    title={t('sponsors.hero.title')}
                    subtitle={t('sponsors.hero.subtitle')}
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
            <Head title={t('nav.sponsors')} />

            {viewer.isSponsor && (
                <>
                    <MyProfilePanel
                        profile={myProfile}
                        onEdit={() => {
                            setPresetPack(null);
                            setEditing(true);
                        }}
                    />
                    {myProfile && <ReceivedList received={received} />}
                </>
            )}

            <h2 className="mt-6 mb-3 text-[26px] leading-tight">{t('sponsors.players.title')}</h2>
            {sponsors.length === 0 ? (
                <p className={cn(panel, 'text-mute text-center')}>{t('sponsors.empty')}</p>
            ) : (
                <ul className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                    {sponsors.map((s) => (
                        <li key={s.id}>
                            <SponsorCard
                                sponsor={s}
                                viewer={viewer}
                                own={s.id === viewer.id}
                                onApply={() => setApplying(s)}
                                onReport={() => setReporting({ url: route('profiles.report', { directory: 'sponsor', user: s.id }), name: s.name })}
                            />
                        </li>
                    ))}
                </ul>
            )}

            <h2 className="mt-8 mb-3 text-[26px] leading-tight">{t('sponsors.brands.title')}</h2>
            <ul className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
                {options.packs.map((code) => (
                    <li key={code}>
                        <article className={cn(panel, 'flex h-full flex-col')}>
                            <h3 className="text-[21px] leading-tight break-words">{t(`sponsor_packs.${code}`)}</h3>
                            <p className="font-display text-pitch-2 dark:text-sun my-2 flex-1 text-[28px] leading-tight font-extrabold break-words">
                                {t(`sponsors.price.${code}`)}
                            </p>
                            <button type="button" onClick={() => become(code)} className={cn(btnSun, 'self-start')}>
                                {t('sponsors.brands.become')}
                            </button>
                        </article>
                    </li>
                ))}
            </ul>
            <p className="text-mute mt-3 text-[13px]">{t('sponsors.brands.note')}</p>
            <p className="text-mute mt-2 text-[13px]">{t('sponsors.note')}</p>

            <ApplyDialog sponsor={applying} viewer={viewer} onClose={() => setApplying(null)} />
            <ProfileReportDialog profile={reporting} onClose={() => setReporting(null)} />
            <Shell open={askOther} onClose={() => setAskOther(false)} title={t('sponsors.brands.become')}>
                <p className="mt-4">{t('sponsors.become.other')}</p>
                <div className="mt-5 flex justify-end">
                    <Dialog.Close type="button" className={btnGhost}>
                        {t('agents.contact.close')}
                    </Dialog.Close>
                </div>
            </Shell>
            {viewer.isSponsor && (
                <EditDialog open={editing} profile={myProfile} presetPack={presetPack} options={options} onClose={() => setEditing(false)} />
            )}
        </SiteLayout>
    );
}

/** Who the viewer can still apply for at this sponsor (B83): themselves, and each child without an application yet. */
function applyChoices(s: Sponsor, viewer: Props['viewer']): ApplyChoice[] {
    const choices: ApplyChoice[] = [];
    if (viewer.canSelf && !s.applications.some((a) => !a.for_child)) choices.push('self');
    for (const c of viewer.children) if (!s.applications.some((a) => a.child_id === c.id)) choices.push(`child:${c.id}`);
    return choices;
}

function SponsorCard({
    sponsor: s,
    viewer,
    own,
    onApply,
    onReport,
}: {
    sponsor: Sponsor;
    viewer: Props['viewer'];
    own: boolean;
    onApply: () => void;
    onReport: () => void;
}) {
    const t = useT();
    const label = useLabels();
    const [busy, setBusy] = useState(false);
    // Apply stays for whom the viewer can still apply; guests and blocked accounts get the popup's explanation.
    const canApplyMore = s.applications.length === 0 || applyChoices(s, viewer).length > 0;

    const withdraw = (application: number) => {
        setBusy(true);
        router.delete(route('sponsors.withdraw', { user: s.id, application }), { preserveScroll: true, onFinish: () => setBusy(false) });
    };

    return (
        <article className={cn(panel, 'flex h-full flex-col')}>
            <div className="flex items-center gap-3">
                <span
                    aria-hidden
                    className="bg-sun font-display flex size-14 shrink-0 items-center justify-center rounded-full text-[22px] font-extrabold text-[#2b2000]"
                >
                    {initials(s.name)}
                </span>
                <div className="min-w-0">
                    <h3 className="text-[21px] leading-tight break-words" dir="auto">
                        {s.name}
                    </h3>
                    <p className="text-mute text-sm break-words">
                        {t(`sponsor_kinds.${s.kind}`)} · {label.country(s.country)}
                    </p>
                </div>
            </div>
            <div className="mt-2.5">
                <LicenceBadge
                    checked={s.checked}
                    notConfirmed={s.not_confirmed}
                    checkedKey="photographers.card.checked"
                    declaredKey="photographers.card.not_checked"
                    notConfirmedKey="photographers.card.not_confirmed"
                />
            </div>
            {s.womens && (
                <p className="mt-2">
                    <span className={tag}>{t('opportunities.tag.womens')}</span>
                </p>
            )}
            <p className="mt-2.5 flex-1 break-words" dir="auto">
                {s.offer}
            </p>
            {own ? (
                <p className="bg-soft mt-3 rounded-[10px] px-3 py-2 text-sm font-semibold">{t('agents.card.you')}</p>
            ) : (
                <>
                    {s.applications.length > 0 && (
                        <ul className="mt-3 flex flex-col gap-1.5">
                            {s.applications.map((a) => (
                                <li key={a.id} className="flex flex-wrap items-center gap-x-3">
                                    <span className="bg-soft rounded-[10px] px-3 py-1.5 text-sm font-semibold">
                                        {a.for_child
                                            ? a.ended
                                                ? a.child_name
                                                    ? t('sponsors.card.ended_child', { name: a.child_name })
                                                    : t('sponsors.card.ended_child_unnamed')
                                                : a.child_name
                                                  ? t('sponsors.card.applied_child', { name: a.child_name })
                                                  : t('sponsors.card.applied_child_unnamed')
                                            : t('sponsors.card.applied_self')}
                                    </span>
                                    <button
                                        type="button"
                                        onClick={() => withdraw(a.id)}
                                        disabled={busy}
                                        className={cn(linkBtn, 'min-h-11 disabled:opacity-60')}
                                    >
                                        {t('sponsors.card.withdraw')}
                                    </button>
                                </li>
                            ))}
                        </ul>
                    )}
                    {canApplyMore && (
                        <button type="button" onClick={onApply} className={cn(btnPitch, 'mt-3 self-start')}>
                            {t('sponsors.card.apply')}
                        </button>
                    )}
                    <ReportProfileButton name={s.name} signedIn={viewer.id !== null} onReport={onReport} className="mt-1 self-start" />
                </>
            )}
        </article>
    );
}

/**
 * "Apply": no message and no money, only "I am interested"; the sponsor may answer in Messages (safety rules there).
 * Under-18s never apply: a consented parent applies for them and is the only one the sponsor sees and writes to.
 */
function ApplyDialog({ sponsor: s, viewer, onClose }: { sponsor: Sponsor | null; viewer: Props['viewer']; onClose: () => void }) {
    const t = useT();
    const label = useLabels();
    const [choice, setChoice] = useState<ApplyChoice>('self');
    const [error, setError] = useState<string | undefined>(undefined);
    const [busy, setBusy] = useState(false);
    const [shownFor, setShownFor] = useState<number | null>(null);
    const choices = s ? applyChoices(s, viewer) : [];
    if (s && s.id !== shownFor) {
        setShownFor(s.id);
        setChoice(choices[0] ?? 'self');
        setError(undefined);
    }
    const forChild = choice.startsWith('child:');
    const childName = (c: ApplyChoice) => viewer.children.find((x) => `child:${x.id}` === c)?.name ?? '';

    const close = () => {
        setShownFor(null);
        onClose();
    };

    const send = (e: FormEvent) => {
        e.preventDefault();
        if (!s) return;
        setBusy(true);
        setError(undefined);
        router.post(
            route('sponsors.apply', s.id),
            { for_child: forChild, child_id: forChild ? Number(choice.slice(6)) : null },
            {
                preserveScroll: true,
                onSuccess: () => close(),
                onError: (errs) => setError(errs.apply ?? Object.values(errs)[0]),
                onFinish: () => setBusy(false),
            },
        );
    };

    const choiceText = (c: ApplyChoice) => (c === 'self' ? t('sponsors.apply.for_me') : t('sponsors.apply.for_child_named', { name: childName(c) }));
    const radio = (value: ApplyChoice) => (
        <label key={value} className="flex min-h-11 items-center gap-3 text-[15px]">
            <input type="radio" name="apply_for" className="accent-pitch size-5" checked={choice === value} onChange={() => setChoice(value)} />
            <span dir="auto">{choiceText(value)}</span>
        </label>
    );

    return (
        <Shell open={s !== null} onClose={close} title={s ? t('sponsors.apply.title', { name: s.name }) : ''}>
            {s && (
                <>
                    <p className="text-mute mt-1.5 text-sm" dir="auto">
                        {t(`sponsor_kinds.${s.kind}`)} · {label.country(s.country)}
                    </p>
                    {viewer.id === null ? (
                        <>
                            <p className="mt-4">{t('sponsors.apply.guest')}</p>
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
                    ) : viewer.applyBlock ? (
                        <>
                            <p role="alert" className="bg-sun/30 mt-4 rounded-[10px] p-3 text-sm">
                                {t(`sponsors.errors.${viewer.applyBlock}`)}
                            </p>
                            <div className="mt-5 flex justify-end">
                                <Dialog.Close type="button" className={btnGhost}>
                                    {t('agents.contact.close')}
                                </Dialog.Close>
                            </div>
                        </>
                    ) : (
                        <form onSubmit={send} className="mt-4 flex flex-col gap-3" noValidate>
                            <p className="break-words" dir="auto">
                                {s.offer}
                            </p>
                            {choices.length > 1 ? (
                                <fieldset>{choices.map(radio)}</fieldset>
                            ) : (
                                forChild && (
                                    <p className="text-sm font-semibold" dir="auto">
                                        {t('sponsors.apply.as_guardian')} {choiceText(choice)}
                                    </p>
                                )
                            )}
                            <p className="text-mute text-[13px]">{forChild ? t('sponsors.apply.shared_child') : t('sponsors.apply.shared_self')}</p>
                            <p className="text-mute text-[13px]">{t('sponsors.apply.reminder')}</p>
                            <FieldError message={error} />
                            <div className="mt-2 flex flex-wrap justify-end gap-2.5">
                                <Dialog.Close type="button" className={btnGhost}>
                                    {t('passport.edit.cancel')}
                                </Dialog.Close>
                                <button type="submit" disabled={busy} className={btnPitch}>
                                    {t('sponsors.apply.send')}
                                </button>
                            </div>
                        </form>
                    )}
                </>
            )}
        </Shell>
    );
}

/** A sponsor's own profile: shown / hidden, the pack asked for, and the form to fill it in. */
function MyProfilePanel({ profile, onEdit }: { profile: Props['myProfile']; onEdit: () => void }) {
    const t = useT();
    const date = useShortDate();
    const text = !profile ? t('sponsors.mine.empty') : profile.listed ? t('sponsors.mine.listed') : t('sponsors.mine.hidden');
    return (
        <section className="border-line bg-mint/60 flex flex-wrap items-center justify-between gap-4 rounded-[14px] border p-[18px] dark:bg-transparent">
            <div className="min-w-0">
                <h2 className="text-[22px] leading-tight">{t('sponsors.mine.title')}</h2>
                <p className="text-mute mt-1 text-sm">{text}</p>
                <TeamHiddenNote hidden={profile?.teamHidden} />
                {profile && <ReviewNote review={profile.review} />}
                {profile?.pack && profile.pack_requested_at && (
                    <p className="text-mute mt-1 text-sm">
                        {t('sponsors.mine.pack', { pack: t(`sponsor_packs.${profile.pack}`), date: date(profile.pack_requested_at) })}
                        {profile.pack_status && (
                            <span className="block">
                                {t(`pricing.review.${profile.pack_status}`, { date: profile.pack_status_at ? date(profile.pack_status_at) : '' })}
                            </span>
                        )}
                    </p>
                )}
            </div>
            <button type="button" onClick={onEdit} className={profile ? btnGhost : btnSun}>
                {profile ? t('sponsors.mine.edit') : t('sponsors.mine.fill')}
            </button>
        </section>
    );
}

/**
 * Part 2b (B84): "waiting for review" or the team's refusal with its reason, and the texts players see meanwhile (none: the
 * profile is not on the page yet). Nothing once the texts are approved.
 */
function ReviewNote({ review }: { review: Review }) {
    const t = useT();
    const date = useShortDate();
    if (review.state === 'approved') return null;
    const sent = review.sent_at ? date(review.sent_at) : '';
    return (
        <div className="mt-2 text-sm">
            <p className="font-semibold">
                {review.state === 'pending'
                    ? t(review.public ? 'sponsors.review.pending' : 'sponsors.review.pending_first', { date: sent })
                    : t('sponsors.review.refused', { date: sent })}
            </p>
            {review.state === 'refused' && review.reason && (
                <p className="mt-0.5 break-words">
                    {t('sponsors.review.reason')} <span dir="auto">{review.reason}</span>
                </p>
            )}
            {review.public ? (
                <div className="mt-1">
                    <p>{t('sponsors.review.players_see')}</p>
                    <p className="mt-0.5 font-semibold break-words" dir="auto">
                        {review.public.name}
                    </p>
                    <p className="break-words" dir="auto">
                        {review.public.offer}
                    </p>
                </div>
            ) : (
                <p className="mt-0.5">{t('sponsors.review.not_public')}</p>
            )}
            {review.state === 'refused' && <p className="mt-1">{t('sponsors.review.send_again')}</p>}
        </div>
    );
}

/** Applications to the sponsor's programme; "Message" opens Messages (the B50 rules decide who can be written to). */
function ReceivedList({ received }: { received: Received[] }) {
    const t = useT();
    const label = useLabels();
    const date = useShortDate();
    return (
        <section className={cn(panel, 'mt-4')}>
            <div className="flex flex-wrap items-baseline justify-between gap-2">
                <h2 className="text-[22px] leading-tight">{t('sponsors.received.title')}</h2>
                <span className="text-mute text-sm">{t('sponsors.received.count', { count: received.length })}</span>
            </div>
            {received.length === 0 ? (
                <p className="text-mute mt-2 text-sm">{t('sponsors.received.empty')}</p>
            ) : (
                <ul className="divide-line mt-2 divide-y">
                    {received.map((r) => (
                        <li key={r.id} className="flex flex-wrap items-center justify-between gap-x-4 gap-y-1 py-2.5">
                            <div className="min-w-0">
                                <p className="font-semibold break-words" dir="auto">
                                    {r.name}
                                </p>
                                <p className="text-mute text-sm break-words">
                                    {[
                                        r.for_child ? t('sponsors.received.child') : t('sponsors.received.self'),
                                        r.position ? label.position(r.position) : null,
                                        r.country ? label.country(r.country) : null,
                                        r.applied_at ? t('sponsors.received.on', { date: date(r.applied_at) }) : null,
                                    ]
                                        .filter(Boolean)
                                        .join(' · ')}
                                </p>
                            </div>
                            <MessageButton url={route('messages.contact', r.user_id)} label={t('sponsors.received.message')} />
                        </li>
                    ))}
                </ul>
            )}
            <p className="text-mute mt-2 text-[13px]">{t('sponsors.received.note')}</p>
        </section>
    );
}

type EditData = { name: string; kind: string; country: string; offer: string; listed: boolean; is_womens: boolean; pack: string };

/** The sponsor fills in their programme and may ask for a pack (a request only: no payment step). */
function EditDialog({
    open,
    profile,
    presetPack,
    options,
    onClose,
}: {
    open: boolean;
    profile: Props['myProfile'];
    presetPack: string | null;
    options: Options;
    onClose: () => void;
}) {
    const t = useT();
    const initial = (p: Props['myProfile'] = profile): EditData => ({
        name: p?.name ?? '',
        kind: p?.kind ?? '',
        country: p?.country ?? '',
        offer: p?.offer ?? '',
        listed: p?.listed ?? true,
        is_womens: p?.womens ?? false,
        pack: p?.pack ?? '',
    });
    const form = useForm<EditData>(initial());
    const errors = form.errors as Record<string, string | undefined>;
    // "Become a sponsor" on a pack card opens the form with that pack chosen.
    const [presetFor, setPresetFor] = useState<string | null>(null);
    if (open && presetPack && presetPack !== presetFor) {
        setPresetFor(presetPack);
        form.setData('pack', presetPack);
    }

    const close = () => {
        form.clearErrors();
        form.setData(initial());
        setPresetFor(null);
        onClose();
    };

    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.transform((d) => ({ ...d, pack: d.pack === '' ? null : d.pack }));
        form.put(route('sponsors.profile'), {
            preserveScroll: true,
            // Next time, show what was saved (the server trims the texts).
            onSuccess: (page) => {
                form.setData(initial((page.props as unknown as Props).myProfile));
                setPresetFor(null);
                onClose();
            },
        });
    };

    return (
        <Shell open={open} onClose={close} title={t('sponsors.mine.title')}>
            <p className="text-mute mt-1.5 text-sm">{t('sponsors.edit.intro')}</p>
            <p className="text-mute mt-1 text-sm">{t('sponsors.edit.review_note')}</p>
            {profile && profile.review.state !== 'approved' && (
                <div className="bg-sun/30 mt-2 rounded-[10px] p-2.5 text-sm" role="note">
                    <ReviewNote review={profile.review} />
                </div>
            )}
            <form onSubmit={submit} className="mt-4 flex flex-col gap-3" noValidate>
                <label className={fieldLabel}>
                    {t('sponsors.edit.name')}
                    <input
                        className={inputClass}
                        value={form.data.name}
                        onChange={(e) => form.setData('name', e.target.value)}
                        maxLength={options.maxName}
                        required
                        dir="auto"
                        aria-invalid={!!errors.name}
                    />
                    <FieldError message={errors.name} />
                </label>
                <label className={fieldLabel}>
                    {t('sponsors.edit.kind')}
                    <select
                        className={inputClass}
                        value={form.data.kind}
                        onChange={(e) => form.setData('kind', e.target.value)}
                        required
                        aria-invalid={!!errors.kind}
                    >
                        <option value="">{t('agents.edit.choose')}</option>
                        {options.kinds.map((k) => (
                            <option key={k} value={k}>
                                {t(`sponsor_kinds.${k}`)}
                            </option>
                        ))}
                    </select>
                    <FieldError message={errors.kind} />
                </label>
                <label className={fieldLabel}>
                    {t('sponsors.edit.country')}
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
                <label className={fieldLabel}>
                    {t('sponsors.edit.offer')}
                    <textarea
                        className={cn(inputClass, 'min-h-24')}
                        value={form.data.offer}
                        onChange={(e) => form.setData('offer', e.target.value)}
                        maxLength={options.maxOffer}
                        rows={3}
                        required
                        dir="auto"
                        aria-invalid={!!errors.offer}
                    />
                    <FieldError message={errors.offer} />
                </label>
                <label className="flex min-h-11 items-center gap-3 text-[15px]">
                    <input
                        type="checkbox"
                        className="accent-pitch size-5"
                        checked={form.data.listed}
                        onChange={(e) => form.setData('listed', e.target.checked)}
                    />
                    {t('sponsors.edit.listed')}
                </label>
                <FieldError message={errors.listed} />
                {/* Women's football (decisions.md 2026-12-31): a choice, shown as saved (no review). */}
                <div>
                    <label className="flex min-h-11 items-center gap-3 text-[15px]">
                        <input
                            type="checkbox"
                            className="accent-pitch size-5"
                            checked={form.data.is_womens}
                            onChange={(e) => form.setData('is_womens', e.target.checked)}
                            aria-describedby="sponsor-womens-note"
                        />
                        {t('sponsors.edit.womens')}
                    </label>
                    <p id="sponsor-womens-note" className="text-mute text-[13px]">
                        {t('sponsors.edit.womens_note')}
                    </p>
                    <FieldError message={errors.is_womens} />
                </div>
                <label className={fieldLabel}>
                    {t('sponsors.edit.pack')}
                    <select
                        className={inputClass}
                        value={form.data.pack}
                        onChange={(e) => form.setData('pack', e.target.value)}
                        aria-invalid={!!errors.pack}
                    >
                        <option value="">{t('sponsors.edit.pack_none')}</option>
                        {options.packs.map((p) => (
                            <option key={p} value={p}>
                                {`${t(`sponsor_packs.${p}`)} · ${t(`sponsors.price.${p}`)}`}
                            </option>
                        ))}
                    </select>
                    <FieldError message={errors.pack} />
                </label>
                <p className="text-mute text-[13px]">{t('sponsors.edit.pack_note')}</p>
                <p className="text-mute text-[13px]">{t('sponsors.edit.private')}</p>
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
