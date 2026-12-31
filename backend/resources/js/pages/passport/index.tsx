import { DataSaverSetting } from '@/components/media/data-saver-setting';
import { DeleteMediaButton, duration, PublicBlockNote, VisibilitySelect, type PublicBlock } from '@/components/media/media-controls';
import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { CardShare, type CardShareData } from '@/components/passport/card-share';
import { CoachEditDialog, PlayerEditDialog } from '@/components/passport/edit-dialog';
import { CountryOptions, FieldError, inputClass, useLanguageName } from '@/components/passport/fields';
import { GuardianPanel, type GuardianPanelData } from '@/components/passport/guardian-panel';
import { Avatar, ProfilePhotoPanel, type PhotoData } from '@/components/passport/profile-photo';
import type { CoachPassport, Completeness, MediaItem, Mode, PassportOptions, PlayerPassport } from '@/components/passport/types';
import { openAuthDialog } from '@/components/site/account-menu';
import { NewTabLink } from '@/components/site/new-tab-link';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { pagePath } from '@/lib/site';
import { cn } from '@/lib/utils';
import type { SharedData } from '@/types';
import { Head, Link, router, usePage } from '@inertiajs/react';
import { Camera, Check, Video } from 'lucide-react';
import { ReactNode, useState } from 'react';

interface Props {
    stats: { open_offers: number; countries_covered: number; new_today: number };
    mode: Mode;
    role: string | null;
    profile: PlayerPassport | CoachPassport | null;
    completeness: Completeness | null;
    /** All training lessons finished: "Contactfoot Ready" badge (My space › Training). */
    trainingBadge: boolean;
    /** Completeness items filled in the Edit popup (PassportController::FORM_ITEMS). */
    formItems: string[];
    /** Shareable player card (players only): the public link, or why it can't be shared. */
    card: CardShareData | null;
    /** Coach CV (coaches only, decisions.md 2026-12-30): the public link, or why it can't be shared. */
    cv: CardShareData | null;
    media: MediaItem[];
    /** Profile photo (players and coaches): the own short-lived link and the upload rules. */
    photo: PhotoData | null;
    guardian: { minor: boolean; linked: boolean } | null;
    wards: string[];
    /** Guardian link (Q20): null when there is nothing to show. */
    guardianPanel: GuardianPanelData | null;
    options: PassportOptions;
    /** ?edit=1 (links from Home and the Opportunities player card): open the Edit popup. */
    openEdit: boolean;
}

const panel = 'rounded-[14px] border border-line bg-surface p-[18px]';
const tag = 'inline-flex min-h-8 items-center rounded-full bg-mint px-3 py-1 text-[13px] font-semibold text-pitch';
const soon = 'rounded-full bg-sun px-2 py-0.5 text-[12px] font-semibold text-[#3a2a00]';

export default function Passport(props: Props) {
    const { stats, mode } = props;
    const t = useT();
    const { number } = useLocale();

    return (
        <SiteLayout
            hero={
                <SiteHero
                    title={t('pages.passport.title')}
                    subtitle={t('pages.passport.subtitle')}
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
            <Head title={t('nav.passport')} />
            {props.wards.length > 0 && (
                <p className={cn(panel, 'mb-4 text-sm')} role="note">
                    {t('passport.wards', { names: props.wards.join(', ') })}
                </p>
            )}
            {mode === 'player' || mode === 'coach' ? <OwnPassport {...props} /> : <NoPassport mode={mode} role={props.role} />}
        </SiteLayout>
    );
}

/** Guests: sign in. Clubs, admins, agents...: passports are for players and coaches. */
function NoPassport({ mode, role }: { mode: Mode; role: string | null }) {
    const t = useT();
    return (
        <section className={cn(panel, 'mx-auto max-w-2xl px-6 py-10 text-center')}>
            <h2 className="text-[clamp(26px,3vw,34px)]">{t('nav.passport')}</h2>
            {mode === 'guest' ? (
                <>
                    <p className="text-mute mx-auto mt-2 max-w-[52ch]">{t('passport.guest')}</p>
                    <button type="button" onClick={() => openAuthDialog('signin')} className={cn(btnPitch, 'mt-4')}>
                        {t('opportunities.card.sign_in')}
                    </button>
                </>
            ) : (
                <>
                    <p className="text-mute mx-auto mt-2 max-w-[52ch]">{t('passport.other_role', { role: role ? t(`roles.${role}`) : '' })}</p>
                    {role === 'agent' ? (
                        // Agents fill in their directory profile on Network › Licensed agents.
                        <Link href={`${pagePath('agents')}?edit=1`} className={cn(btnPitch, 'mt-4')}>
                            {t('agents.mine.from_passport')}
                        </Link>
                    ) : (
                        <Link href={pagePath('home')} className={cn(btnPitch, 'mt-4')}>
                            {t('coming_soon.back')}
                        </Link>
                    )}
                    {/* Data saver: every account type has it (clubs watch applicants' videos). */}
                    <DataSaverSetting className="border-line mt-6 border-t pt-4 text-start" />
                </>
            )}
        </section>
    );
}

function OwnPassport({
    mode,
    profile,
    completeness,
    formItems,
    card,
    cv,
    media,
    photo,
    guardian,
    guardianPanel,
    options,
    openEdit,
    trainingBadge,
}: Props) {
    const t = useT();
    const { auth } = usePage<SharedData>().props;
    const [editing, setEditing] = useState(openEdit);
    const isPlayer = mode === 'player';
    const player = isPlayer ? (profile as PlayerPassport | null) : null;
    const coach = !isPlayer ? (profile as CoachPassport | null) : null;
    const name = profile?.name || auth.user?.name || '';
    const edit = () => setEditing(true);
    const block: PublicBlock = guardian?.minor ? 'minor' : profile?.date_of_birth ? null : 'no_dob';
    const close = () => {
        setEditing(false);
        clearEditParam();
    };

    return (
        <>
            {guardian?.minor && (
                <p className="border-sun bg-surface mb-4 rounded-[14px] border-2 p-4 text-sm" role="note">
                    {guardian.linked ? t('passport.minor_linked') : t('passport.minor_no_guardian')}
                </p>
            )}
            {guardianPanel && <GuardianPanel data={guardianPanel} />}
            {!profile && (
                <section className={cn(panel, 'mb-4 flex flex-wrap items-center justify-between gap-3')}>
                    <p>{t('passport.create_intro')}</p>
                    <button type="button" onClick={edit} className={btnPitch}>
                        {t('passport.create')}
                    </button>
                </section>
            )}

            <div className="grid gap-4 lg:grid-cols-[minmax(0,330px)_minmax(0,1fr)]">
                <div className="flex min-w-0 flex-col gap-4">
                    <IdentityCard
                        mode={mode}
                        name={name}
                        player={player}
                        coach={coach}
                        score={completeness?.score ?? 0}
                        photo={photo?.current?.url}
                    />
                    {photo && <ProfilePhotoPanel data={photo} name={name} block={block} isPlayer={isPlayer} />}
                </div>
                <CompletenessPanel
                    completeness={completeness}
                    formItems={formItems}
                    onEdit={edit}
                    countries={isPlayer ? <CountryPickers profile={player} options={options} /> : null}
                    card={isPlayer && card ? <CardShare data={card} /> : !isPlayer && cv ? <CardShare data={cv} kind="coach" /> : null}
                />
            </div>

            <section className={cn(panel, 'mt-4')}>
                <div className="flex flex-wrap items-start justify-between gap-3">
                    <h2 className="text-[26px]">{t('nav.passport')}</h2>
                    <button type="button" onClick={edit} className={btnPitch}>
                        {t('passport.edit_button')}
                    </button>
                </div>
                <p className={cn('mt-2 whitespace-pre-line', !profile?.bio && 'text-mute')}>{profile?.bio || t('passport.bio_empty')}</p>
                <PassportTags player={player} coach={coach} badge={trainingBadge} />
            </section>

            <MediaSection media={media} minor={!!guardian?.minor} block={block} />

            {isPlayer ? (
                <PlayerEditDialog open={editing} onClose={close} profile={player} fallbackName={name} options={options} />
            ) : (
                <CoachEditDialog open={editing} onClose={close} profile={coach} fallbackName={name} options={options} />
            )}
        </>
    );
}

/**
 * B34: links from Home / Opportunities open the popup with ?edit=1. Once it closes (or saves), take `edit`
 * out of the address (replaceState through Inertia, so Back/Forward and reload don't reopen it). The path
 * is the browser's own, so the /ContactFoot base stays.
 */
function clearEditParam() {
    const url = new URL(window.location.href);
    if (!url.searchParams.has('edit')) return;
    url.searchParams.delete('edit');
    router.replace({
        url: url.pathname + url.search + url.hash,
        props: (p) => ({ ...p, openEdit: false }),
        preserveScroll: true,
        preserveState: true,
    });
}

/** Green card (prototype "pcard"): the number is the real completeness, not an invented rating. */
function IdentityCard({
    mode,
    name,
    player,
    coach,
    score,
    photo,
}: {
    mode: Mode;
    name: string;
    player: PlayerPassport | null;
    coach: CoachPassport | null;
    score: number;
    photo: string | null | undefined;
}) {
    const t = useT();
    const { number, intl } = useLocale();
    const label = useLabels();
    const p = player ?? coach;
    const role = mode === 'player' ? player?.position : coach?.speciality;
    const height = player?.height_cm
        ? new Intl.NumberFormat(intl, { style: 'unit', unit: 'meter', minimumFractionDigits: 2 }).format(player.height_cm / 100)
        : null;
    const origin = [label.country(p?.origin_country), label.country(player?.second_nationality)].filter(Boolean).join(' / ');
    const line2 = [origin, p?.age != null ? t('talent.card.age', { count: p.age }) : null, height].filter(Boolean);

    return (
        <section className="border-sun relative overflow-hidden rounded-[18px] border-4 bg-[linear-gradient(160deg,#0f7349,#0b5d3b_55%,#073d27)] p-5 text-white">
            <div className="flex items-start justify-between gap-3">
                <div>
                    <b className="font-display text-sun block text-[56px] leading-none">{number(score)}</b>
                    <span className="text-chalk text-[13px]">{t('home.counters.passport_complete')}</span>
                </div>
                <Avatar url={photo} name={name} className="border-sun size-24 border-2 text-[40px]" />
            </div>
            <p className="mt-3 text-sm font-semibold">
                {[
                    label.position(role),
                    player?.strong_foot
                        ? t('passport.label_value', { label: t('passport.edit.strong_foot'), value: label.foot(player.strong_foot) })
                        : null,
                ]
                    .filter(Boolean)
                    .join(' · ') || t('passport.card.no_position')}
            </p>
            <h2 className="mt-4 text-[30px] leading-tight text-white">{name}</h2>
            {line2.length > 0 && <p className="text-sm font-semibold">{line2.join(' · ')}</p>}
            <hr className="my-4 border-white/30" />
            {coach ? (
                <p className="text-sm">
                    <b>{t('passport.label_value', { label: t('passport.licence'), value: coach.declared_licence || t('passport.licence_none') })}</b>
                    {coach.declared_licence && (
                        <span
                            className={cn(
                                'ms-2 rounded-full px-2 py-0.5 text-[12px] font-semibold',
                                coach.licence_checked ? 'bg-sun text-[#2b2000]' : coach.licence_not_confirmed ? 'bg-alert text-white' : 'bg-white/15',
                            )}
                        >
                            {coach.licence_checked
                                ? t('passport.licence_checked')
                                : coach.licence_not_confirmed
                                  ? t('passport.licence_not_confirmed')
                                  : t('passport.licence_unchecked')}
                        </span>
                    )}
                </p>
            ) : (
                player?.current_club && (
                    <p className="text-sm">
                        <b>{t('passport.label_value', { label: t('opportunities.card.current_club'), value: player.current_club })}</b>
                    </p>
                )
            )}
            <p className="text-chalk mt-3 text-[13px]">{t('passport.card.ratings_later')}</p>
        </section>
    );
}

function CompletenessPanel({
    completeness,
    formItems,
    onEdit,
    countries,
    card,
}: {
    completeness: Completeness | null;
    formItems: string[];
    onEdit: () => void;
    countries: ReactNode;
    card: ReactNode;
}) {
    const t = useT();
    const { percent } = useLocale();
    const score = completeness?.score ?? 0;

    return (
        <section className={panel}>
            <h2 className="text-[26px]">{`${t('passport.complete_label')} ${percent(score)}`}</h2>
            <div className="bg-line mt-2 h-2 overflow-hidden rounded-full" aria-hidden>
                <div className="bg-sun h-full rounded-full" style={{ width: `${score}%` }} />
            </div>
            <ul className="mt-3 grid gap-x-6 sm:grid-cols-2">
                {(completeness?.items ?? []).map(({ item, done }) => (
                    <li key={item} className="flex min-h-11 items-center gap-2.5">
                        <span
                            className={cn(
                                'grid size-6 shrink-0 place-items-center rounded-md border-2',
                                done ? 'border-pitch bg-pitch text-white' : 'border-line',
                            )}
                            aria-hidden
                        >
                            {done && <Check className="size-4" strokeWidth={3} />}
                        </span>
                        <span className="sr-only">{done ? t('passport.item_done') : t('passport.item_missing')}: </span>
                        <span className={cn('flex-1 first-letter:uppercase', done && 'text-mute')}>{t(`passport_items.${item}`)}</span>
                        {!done && <MissingAction item={item} formItems={formItems} onEdit={onEdit} />}
                    </li>
                ))}
            </ul>
            {!completeness && <p className="text-mute mt-2 text-sm">{t('passport.create_intro')}</p>}
            {countries}
            {card}
            {/* Data saver (decisions.md 2026-12-30): where the prototype has it; also in Settings › Appearance. */}
            <DataSaverSetting className="border-line mt-4 border-t pt-3" />
        </section>
    );
}

/** Link for a missing item: passport fields open the popup, career goes to My career, a video to Video studio, the photo to its panel. */
function MissingAction({ item, formItems, onEdit }: { item: string; formItems: string[]; onEdit: () => void }) {
    const t = useT();
    // Accessibility part 2: 44 px tap area on phones (`hit-area` gives the short "Add" its width), yellow in the dark theme.
    const link = 'hit-area text-pitch-2 dark:text-sun min-h-11 px-1 text-sm font-semibold underline underline-offset-2';
    if (formItems.includes(item)) {
        return (
            <button type="button" onClick={onEdit} className={link}>
                {t('passport.add')}
            </button>
        );
    }
    if (item === 'career_entry' || item === 'video') {
        return (
            <Link href={pagePath(item === 'video' ? 'video_studio' : 'career')} className={cn(link, 'inline-flex items-center')}>
                {t('passport.add')}
            </Link>
        );
    }
    if (item === 'photo') {
        return (
            <a href="#photo" className={cn(link, 'inline-flex items-center')}>
                {t('passport.add')}
            </a>
        );
    }
    return <span className={soon}>{t('coming_soon.badge')}</span>;
}

/** Country of origin and second nationality, saved as soon as a list changes. */
function CountryPickers({ profile, options }: { profile: PlayerPassport | null; options: PassportOptions }) {
    const t = useT();
    const { errors } = usePage<SharedData & { errors: Record<string, string> }>().props;
    const [saving, setSaving] = useState(false);
    const save = (field: 'origin_country' | 'second_nationality', value: string) => {
        setSaving(true);
        router.patch(
            route('passport.countries'),
            {
                origin_country: profile?.origin_country ?? null,
                second_nationality: profile?.second_nationality ?? null,
                [field]: value || null,
            },
            { preserveScroll: true, preserveState: true, onFinish: () => setSaving(false) },
        );
    };

    return (
        <div className="mt-3 grid gap-3 sm:grid-cols-2">
            <label className="flex flex-col gap-1 text-sm font-semibold">
                {t('passport.origin')}
                <select
                    value={profile?.origin_country ?? ''}
                    disabled={saving}
                    onChange={(e) => save('origin_country', e.target.value)}
                    className={inputClass}
                >
                    <option value="">{t('passport.edit.choose')}</option>
                    <CountryOptions options={options} />
                </select>
                <FieldError message={errors?.origin_country} />
            </label>
            <label className="flex flex-col gap-1 text-sm font-semibold">
                {t('passport.second_nationality')}
                <select
                    value={profile?.second_nationality ?? ''}
                    disabled={saving}
                    onChange={(e) => save('second_nationality', e.target.value)}
                    className={inputClass}
                >
                    <option value="">{t('passport.none')}</option>
                    <CountryOptions options={options} />
                </select>
                <FieldError message={errors?.second_nationality} />
            </label>
        </div>
    );
}

function PassportTags({ player, coach, badge }: { player: PlayerPassport | null; coach: CoachPassport | null; badge: boolean }) {
    const t = useT();
    const label = useLabels();
    const languageName = useLanguageName();
    const p = player ?? coach;
    const items: ReactNode[] = [];

    // The tags that are links get an invisible 44 px tap area on phones (`hit-area`); the rows are 12 px apart so two
    // links on top of each other never share a tap area (accessibility part 2).
    const linkTag = cn(tag, 'hit-area underline');
    if (badge)
        items.push(
            <Link
                href={pagePath('training')}
                className="hit-area bg-sun inline-flex min-h-8 items-center rounded-full px-3 py-1 text-[13px] font-semibold text-[#3a2a00]"
            >
                {t('training.badge')}
            </Link>,
        );

    if (p?.residence_country)
        items.push(
            <span className={tag}>{t('passport.label_value', { label: t('passport.residence'), value: label.country(p.residence_country) })}</span>,
        );
    if (p?.current_club)
        items.push(<span className={tag}>{t('passport.label_value', { label: t('opportunities.card.current_club'), value: p.current_club })}</span>);
    if (coach?.languages.length)
        items.push(
            <span className={tag}>
                {t('passport.label_value', { label: t('passport.edit.languages'), value: coach.languages.map(languageName).join(', ') })}
            </span>,
        );
    if (coach?.availability_status) items.push(<span className={tag}>{t(`coach_availability.${coach.availability_status}`)}</span>);
    if (coach?.womens_football) items.push(<span className={tag}>{t('opportunities.tag.womens')}</span>);
    if (coach?.availability)
        items.push(<span className={tag}>{t('passport.label_value', { label: t('passport.edit.availability'), value: coach.availability })}</span>);
    // Network › Coaches: where the profile is shown, or how to show it.
    if (coach && !coach.is_minor)
        items.push(
            <Link href={pagePath('coaches')} className={linkTag}>
                {coach.listed ? t('coaches.mine.in_directory') : t('coaches.mine.not_in_directory')}
            </Link>,
        );
    if (player?.video_url)
        items.push(
            <NewTabLink href={player.video_url} rel="noopener noreferrer nofollow" className={linkTag}>
                {t('passport.watch_video')}
            </NewTabLink>,
        );
    // My career: players' seasons, coaches' coaching career.
    if (player || coach)
        items.push(
            <Link href={pagePath('career')} className={linkTag}>
                {t('passport.see_career')}
            </Link>,
        );

    if (!items.length) return null;
    return (
        <ul className="mt-3 flex flex-wrap gap-x-2 gap-y-3">
            {items.map((item, i) => (
                <li key={i}>{item}</li>
            ))}
        </ul>
    );
}

/** The owner's videos and photos (real rows): visibility and delete here, uploads in Video studio. */
function MediaSection({ media, minor, block }: { media: MediaItem[]; minor: boolean; block: PublicBlock }) {
    const t = useT();

    return (
        <div className="mt-4 grid gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,390px)]">
            <div>
                <div className="border-pitch-2/50 bg-mint/60 rounded-[14px] border-2 border-dashed p-6 text-center">
                    <Video className="text-pitch mx-auto size-9" aria-hidden />
                    <h2 className="mt-2 text-[26px]">{t('passport.upload.title')}</h2>
                    <p className="text-mute mt-1 text-sm">{t('passport.upload.formats')}</p>
                    <Link href={pagePath('video_studio')} className={cn(btnPitch, 'mt-3')}>
                        {t('nav.video_studio')}
                    </Link>
                </div>
                <Link href={pagePath('photographers')} className={cn(btnGhost, 'mt-3')}>
                    {t('passport.book_photographer')}
                </Link>

                <h2 className="mt-5 text-[24px]">{t('passport.media.title')}</h2>
                {media.length === 0 ? (
                    <p className="text-mute mt-1 text-sm">{t('passport.media.empty')}</p>
                ) : (
                    <ul className="mt-2 grid grid-cols-[repeat(auto-fill,minmax(220px,1fr))] gap-3">
                        {media.map((m) => (
                            <li key={m.id} className={cn(panel, 'p-0')}>
                                <div className="bg-pitch grid h-28 place-items-center rounded-t-[14px]">
                                    {m.kind === 'video' ? (
                                        <Video className="text-sun size-10" aria-hidden />
                                    ) : (
                                        <Camera className="text-sun size-10" aria-hidden />
                                    )}
                                </div>
                                <div className="p-3">
                                    <h3 className="font-sans text-base font-semibold">{m.title || t(`passport.media.kind.${m.kind}`)}</h3>
                                    <p className="mt-1 flex flex-wrap gap-1.5">
                                        <span className={tag}>{t(`passport.media.kind.${m.kind}`)}</span>
                                        {m.category && <span className={tag}>{t(`media_categories.${m.category}`)}</span>}
                                    </p>
                                    {m.seconds ? (
                                        <p dir="ltr" className="text-mute mt-1 text-start text-sm">
                                            {duration(m.seconds)}
                                        </p>
                                    ) : null}
                                    <VisibilitySelect id={m.id} value={m.visibility} block={block} className="mt-2" />
                                    <p className="mt-1">
                                        <DeleteMediaButton id={m.id} kind={m.kind} />
                                    </p>
                                </div>
                            </li>
                        ))}
                    </ul>
                )}
                {minor ? <p className="text-mute mt-2 text-sm">{t('passport.media.minor')}</p> : <PublicBlockNote block={block} className="mt-2" />}
            </div>

            <aside className={cn(panel, 'self-start')}>
                <h2 className="text-[26px]">{t('passport.tips.title')}</h2>
                <ul className="mt-2 list-disc space-y-1.5 ps-5">
                    {['length', 'shirt', 'high', 'full_match', 'photos'].map((k) => (
                        <li key={k}>{t(`passport.tips.${k}`)}</li>
                    ))}
                </ul>
                <p className="text-mute mt-3 text-[13px]">{t('passport.tips.privacy')}</p>
            </aside>
        </div>
    );
}
