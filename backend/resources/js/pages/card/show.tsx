import { yearLabel } from '@/components/career/club-confirmations';
import { SaverVideo } from '@/components/media/saver-video';
import { ProfileReportDialog, ReportProfileButton, type ProfileToReport } from '@/components/network/profile-report';
import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { openAuthDialog } from '@/components/site/account-menu';
import { SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { initials, pagePath } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Head, Link } from '@inertiajs/react';
import { Play } from 'lucide-react';
import { useState } from 'react';

/** PlayerCardController::card: only the player's public facts (never email, phone, date of birth, ids, private media). */
interface Card {
    name: string;
    photo: string | null;
    position: string | null;
    strong_foot: string | null;
    height_cm: number | null;
    origin_country: string | null;
    second_nationality: string | null;
    residence_country: string | null;
    age_group: { from: number; to: number | null };
    current_club: string | null;
    completeness: number;
    career: {
        year: number;
        end_year: number | null;
        type: string;
        club_name: string | null;
        details: string | null;
        matches: number | null;
        goals: number | null;
        assists: number | null;
        level: 'declared' | 'trial_day' | 'club_confirmed';
    }[];
    career_total: number;
    /** url, low_url (data saver) and size: VideoStorage::playback. */
    videos: {
        title: string | null;
        category: string | null;
        seconds: number | null;
        url: string | null;
        low_url: string | null;
        size: number | null;
    }[];
}

type Viewer = { kind: 'guest' } | { kind: 'owner' } | { kind: 'member' } | { kind: 'club'; compare: string | null };

const panel = 'rounded-[14px] border border-line bg-surface p-[18px] min-w-0';
const tag = 'inline-flex items-center rounded-full bg-soft px-2.5 py-0.5 text-[13px] font-semibold text-ink';
const wrap = '[overflow-wrap:anywhere]';

/**
 * The public player card (/card/{token}, decisions.md 2026-12-28): guests too; link previews are in the page's HTML.
 * report: where "Report this profile" sends (decisions.md 2026-12-31), null for the player themselves.
 */
export default function PlayerCard({ card, viewer, report }: { card: Card; viewer: Viewer; report: string | null }) {
    const t = useT();
    const [reporting, setReporting] = useState<ProfileToReport | null>(null);

    return (
        <SiteLayout hero={<SiteHero title={card.name} subtitle={t('player_card.subtitle')} />}>
            <Head title={card.name} />
            <div className="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,360px)_minmax(0,1fr)]">
                <div className="grid min-w-0 content-start gap-4">
                    <IdentityCard card={card} />
                    <ViewerPanel viewer={viewer} />
                </div>
                <div className="grid min-w-0 content-start gap-4">
                    <Career card={card} />
                    <Videos videos={card.videos} />
                    <p className="text-mute text-sm" role="note">
                        {t('player_card.safety')}{' '}
                        <Link href={pagePath('protect')} className="text-pitch-2 dark:text-sun font-semibold underline underline-offset-2">
                            {t('nav.protect')}
                        </Link>
                    </p>
                    {report && (
                        <ReportProfileButton
                            name={card.name}
                            signedIn={viewer.kind !== 'guest'}
                            onReport={() => setReporting({ url: report, name: card.name })}
                            className="justify-self-start"
                        />
                    )}
                </div>
            </div>
            <ProfileReportDialog profile={reporting} onClose={() => setReporting(null)} />
        </SiteLayout>
    );
}

function IdentityCard({ card }: { card: Card }) {
    const t = useT();
    const { number, intl } = useLocale();
    const label = useLabels();
    const height = card.height_cm
        ? new Intl.NumberFormat(intl, { style: 'unit', unit: 'meter', minimumFractionDigits: 2 }).format(card.height_cm / 100)
        : null;
    const nationality = [label.country(card.origin_country), label.country(card.second_nationality)].filter(Boolean).join(' / ');
    const age =
        card.age_group.to === null
            ? t('player_card.age_group_over', { from: number(card.age_group.from) })
            : t('player_card.age_group', { from: number(card.age_group.from), to: number(card.age_group.to) });
    const facts: [string, string | null][] = [
        [t('player_card.nationality'), nationality || null],
        [t('passport.residence'), label.country(card.residence_country) || null],
        [t('player_card.age'), age],
        [t('player_card.height'), height],
        [t('opportunities.card.current_club'), card.current_club],
    ];

    return (
        <section className="border-sun relative min-w-0 overflow-hidden rounded-[18px] border-4 bg-[linear-gradient(160deg,#0f7349,#0b5d3b_55%,#073d27)] p-5 text-white">
            <div className="flex items-start justify-between gap-3">
                <div>
                    <b className="font-display text-sun block text-[56px] leading-none">{number(card.completeness)}</b>
                    <span className="text-chalk text-[13px]">{t('home.counters.passport_complete')}</span>
                </div>
                {card.photo ? (
                    <img src={card.photo} alt="" className="size-24 shrink-0 rounded-full object-cover" />
                ) : (
                    <div
                        aria-hidden
                        className="bg-sun font-display grid size-24 shrink-0 place-items-center rounded-full text-[40px] font-extrabold text-[#2b2000]"
                    >
                        {initials(card.name)}
                    </div>
                )}
            </div>
            <p className="mt-3 text-sm font-semibold">
                {[
                    label.position(card.position),
                    card.strong_foot
                        ? t('passport.label_value', { label: t('passport.edit.strong_foot'), value: label.foot(card.strong_foot) })
                        : null,
                ]
                    .filter(Boolean)
                    .join(' · ') || t('passport.card.no_position')}
            </p>
            <h2 className={cn('mt-3 text-[30px] leading-tight text-white', wrap)}>{card.name}</h2>
            <hr className="my-4 border-white/30" />
            <dl className="grid gap-1.5 text-sm">
                {facts
                    .filter(([, value]) => value)
                    .map(([name, value]) => (
                        <div key={name} className="flex flex-wrap gap-x-2">
                            <dt className="text-chalk">{name}</dt>
                            <dd className={cn('font-semibold', wrap)}>{value}</dd>
                        </div>
                    ))}
            </dl>
        </section>
    );
}

/** Verified clubs open the full passport through Compare players (its rules); guests sign in; others read who can. */
function ViewerPanel({ viewer }: { viewer: Viewer }) {
    const t = useT();
    if (viewer.kind === 'owner') {
        return (
            <section className={panel}>
                <p>{t('player_card.owner')}</p>
                <Link href={pagePath('passport')} className={cn(btnGhost, 'mt-3')}>
                    {t('nav.passport')}
                </Link>
            </section>
        );
    }
    if (viewer.kind === 'guest') {
        return (
            <section className={panel}>
                <p>{t('player_card.guest')}</p>
                <button type="button" onClick={() => openAuthDialog('signin')} className={cn(btnPitch, 'mt-3')}>
                    {t('opportunities.card.sign_in')}
                </button>
            </section>
        );
    }
    if (viewer.kind === 'club') {
        return (
            <section className={panel}>
                {viewer.compare ? (
                    <>
                        <a href={viewer.compare} className={btnPitch}>
                            {t('player_card.club_open')}
                        </a>
                        <p className="text-mute mt-2 text-sm">{t('player_card.club_note')}</p>
                    </>
                ) : (
                    <p className="text-sm">{t('player_card.club_not_listed')}</p>
                )}
            </section>
        );
    }
    return (
        <section className={panel}>
            <p className="text-sm">{t('player_card.member')}</p>
        </section>
    );
}

function Career({ card }: { card: Card }) {
    const t = useT();

    return (
        <section className={panel}>
            <h2 className="text-[26px]">{t('player_card.career')}</h2>
            {card.career.length === 0 ? (
                <p className="text-mute mt-1 text-sm">{t('player_card.career_empty')}</p>
            ) : (
                <>
                    <ul className="mt-1">
                        {card.career.map((e, i) => {
                            const stats = (
                                [
                                    ['matches', 'career.stat.matches_count'],
                                    ['goals', 'career.stat.goals_count'],
                                    ['assists', 'career.stat.assists_count'],
                                ] as const
                            ).filter(([k]) => e[k] != null);
                            return (
                                <li key={i} className="border-line grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 border-b py-3 last:border-b-0">
                                    <span
                                        dir="ltr"
                                        className="font-display text-pitch dark:text-sun min-w-[72px] text-[24px] leading-none font-extrabold"
                                    >
                                        {yearLabel(e)}
                                    </span>
                                    <div className="min-w-0">
                                        <p className="flex flex-wrap items-center gap-1.5">
                                            {e.club_name && <b className={cn('me-1', wrap)}>{e.club_name}</b>}
                                            <span className={tag}>{t(`career_types.${e.type}`)}</span>
                                            <span className={e.level === 'declared' ? tag : cn(tag, 'bg-sun text-[#3a2a00]')}>
                                                {t(`verification_levels.${e.level}`)}
                                            </span>
                                        </p>
                                        {stats.length > 0 && (
                                            <p className="text-mute mt-1 flex flex-wrap gap-x-3 text-sm">
                                                {stats.map(([k, key]) => (
                                                    <span key={k}>{t(key, { count: e[k] ?? 0 })}</span>
                                                ))}
                                            </p>
                                        )}
                                        {e.details && <p className={cn('mt-1 text-sm', wrap)}>{e.details}</p>}
                                    </div>
                                </li>
                            );
                        })}
                    </ul>
                    {card.career_total > card.career.length && (
                        <p className="text-mute mt-2 text-sm">{t('player_card.career_more', { count: card.career.length })}</p>
                    )}
                    <p className="text-mute mt-2 text-[13px]">
                        {/* B265: the note quotes the tags above with their own texts. */}
                        {t('player_card.levels_note', {
                            declared: t('verification_levels.declared'),
                            trial_day: t('verification_levels.trial_day'),
                            club_confirmed: t('verification_levels.club_confirmed'),
                        })}
                    </p>
                </>
            )}
        </section>
    );
}

function Videos({ videos }: { videos: Card['videos'] }) {
    const t = useT();

    return (
        <section className={panel}>
            <h2 className="text-[26px]">{t('player_card.videos')}</h2>
            {videos.length === 0 ? (
                <p className="text-mute mt-1 text-sm">{t('player_card.videos_empty')}</p>
            ) : (
                <ul className="mt-2 grid grid-cols-1 gap-3 sm:grid-cols-2">
                    {videos.map((v, i) => (
                        <VideoItem key={i} video={v} />
                    ))}
                </ul>
            )}
        </section>
    );
}

/** Videos load only when asked (weak networks: nothing is downloaded before "Watch"). */
function VideoItem({ video: v }: { video: Card['videos'][number] }) {
    const t = useT();
    const [watching, setWatching] = useState(false);

    return (
        <li className="border-line min-w-0 rounded-[12px] border p-3">
            <p className={cn('font-semibold', wrap)}>{v.title || t('player_card.video')}</p>
            {v.category && <span className={cn(tag, 'mt-1')}>{t(`media_categories.${v.category}`)}</span>}
            {v.url && !watching && (
                <button
                    type="button"
                    onClick={() => setWatching(true)}
                    className="text-pitch-2 dark:text-sun mt-1 flex min-h-11 items-center text-sm font-semibold underline underline-offset-2"
                >
                    <Play className="me-1 inline size-3.5" aria-hidden />
                    {t('passport.watch_video')}
                </button>
            )}
            {v.url && watching && (
                <SaverVideo video={v} autoPlay label={v.title || t('player_card.video')} className="mt-2 aspect-video w-full rounded-[10px]" />
            )}
        </li>
    );
}
