import { CoachPeriod, useEntryFacts, type CoachEntry } from '@/components/career/coach-entry';
import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { useLanguageName } from '@/components/passport/fields';
import { openAuthDialog } from '@/components/site/account-menu';
import { SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { initials, pagePath } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Head, Link } from '@inertiajs/react';

/**
 * CoachCvController::cv: only the coach's public facts (never email, phone, date of birth, documents, ids, waiting or
 * refused diplomas).
 */
interface Cv {
    name: string;
    photo: string | null;
    speciality: string | null;
    current_role: { role: string; club: string } | null;
    origin_country: string | null;
    residence_country: string | null;
    languages: string[];
    availability: string | null;
    licence: { name: string; state: 'checked' | 'not_confirmed' | 'declared' } | null;
    diplomas: { title: string; issuer: string; year: number }[];
    career: (CoachEntry & { verification: 'declared' | 'team_checked' })[];
    career_total: number;
}

type Viewer = 'guest' | 'owner' | 'member';

const panel = 'rounded-[14px] border border-line bg-surface p-[18px] min-w-0';
const tag = 'inline-flex items-center rounded-full bg-soft px-2.5 py-0.5 text-[13px] font-semibold text-ink';
const wrap = '[overflow-wrap:anywhere]';

/** The public Coach CV (/cv/{token}, decisions.md 2026-12-30): guests too; link previews are in the page's HTML. */
export default function CoachCv({ cv, viewer }: { cv: Cv; viewer: Viewer }) {
    const t = useT();

    return (
        <SiteLayout hero={<SiteHero title={cv.name} subtitle={t('coach_cv.subtitle')} />}>
            <Head title={cv.name} />
            <div className="grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,360px)_minmax(0,1fr)]">
                <div className="grid min-w-0 content-start gap-4">
                    <IdentityCard cv={cv} />
                    <ViewerPanel viewer={viewer} />
                </div>
                <div className="grid min-w-0 content-start gap-4">
                    <Diplomas diplomas={cv.diplomas} />
                    <Career cv={cv} />
                    <p className="text-mute text-sm" role="note">
                        {t('coach_cv.safety')}{' '}
                        <Link href={pagePath('protect')} className="text-pitch-2 dark:text-sun font-semibold underline underline-offset-2">
                            {t('nav.protect')}
                        </Link>
                    </p>
                </div>
            </div>
        </SiteLayout>
    );
}

function IdentityCard({ cv }: { cv: Cv }) {
    const t = useT();
    const label = useLabels();
    const languageName = useLanguageName();
    const licenceState = cv.licence
        ? cv.licence.state === 'checked'
            ? t('passport.licence_checked')
            : cv.licence.state === 'not_confirmed'
              ? t('passport.licence_not_confirmed')
              : t('passport.licence_unchecked')
        : null;
    const facts: [string, string | null][] = [
        [t('coach_cv.current_role'), cv.current_role ? `${label.position(cv.current_role.role)} · \u2068${cv.current_role.club}\u2069` : null],
        [t('coach_cv.origin'), label.country(cv.origin_country) || null],
        [t('passport.residence'), label.country(cv.residence_country) || null],
        [t('passport.edit.languages'), cv.languages.length ? cv.languages.map(languageName).join(', ') : null],
        [t('coach_cv.availability'), cv.availability ? t(`coach_availability.${cv.availability}`) : null],
    ];

    return (
        <section className="border-sun relative min-w-0 overflow-hidden rounded-[18px] border-4 bg-[linear-gradient(160deg,#0f7349,#0b5d3b_55%,#073d27)] p-5 text-white">
            <div className="flex items-start justify-between gap-3">
                <p className="text-sm font-semibold">{label.position(cv.speciality) || t('coach_cv.subtitle')}</p>
                {cv.photo ? (
                    <img src={cv.photo} alt="" className="size-24 shrink-0 rounded-full object-cover" />
                ) : (
                    <div
                        aria-hidden
                        className="bg-sun font-display grid size-24 shrink-0 place-items-center rounded-full text-[40px] font-extrabold text-[#2b2000]"
                    >
                        {initials(cv.name)}
                    </div>
                )}
            </div>
            <h2 className={cn('mt-3 text-[30px] leading-tight text-white', wrap)}>{cv.name}</h2>
            <hr className="my-4 border-white/30" />
            {cv.licence && (
                <p className="mb-3 text-sm">
                    <b className={wrap}>{t('passport.label_value', { label: t('coach_cv.licence'), value: `\u2068${cv.licence.name}\u2069` })}</b>
                    <span
                        className={cn(
                            'ms-2 inline-block rounded-full px-2 py-0.5 text-[12px] font-semibold',
                            cv.licence.state === 'checked'
                                ? 'bg-sun text-[#2b2000]'
                                : cv.licence.state === 'not_confirmed'
                                  ? 'bg-alert text-white'
                                  : 'bg-white/15',
                        )}
                    >
                        {licenceState}
                    </span>
                </p>
            )}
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

/** The coach reads how others see the CV; everyone else is told to contact coaches through Contactfoot. */
function ViewerPanel({ viewer }: { viewer: Viewer }) {
    const t = useT();
    if (viewer === 'owner') {
        return (
            <section className={panel}>
                <p>{t('coach_cv.owner')}</p>
                <Link href={pagePath('passport')} className={cn(btnGhost, 'mt-3')}>
                    {t('nav.passport')}
                </Link>
            </section>
        );
    }
    return (
        <section className={panel}>
            <p className="text-sm">{t('coach_cv.contact')}</p>
            {viewer === 'guest' ? (
                <button type="button" onClick={() => openAuthDialog('signin')} className={cn(btnPitch, 'mt-3')}>
                    {t('opportunities.card.sign_in')}
                </button>
            ) : (
                <Link href={pagePath('coaches')} className={cn(btnGhost, 'mt-3')}>
                    {t('nav.coaches')}
                </Link>
            )}
        </section>
    );
}

function Diplomas({ diplomas }: { diplomas: Cv['diplomas'] }) {
    const t = useT();

    return (
        <section className={panel}>
            <h2 className="text-[26px]">{t('coach_cv.diplomas')}</h2>
            {diplomas.length === 0 ? (
                <p className="text-mute mt-1 text-sm">{t('coach_cv.diplomas_empty')}</p>
            ) : (
                <>
                    <ul className="mt-1">
                        {diplomas.map((d, i) => (
                            <li key={i} className="border-line grid grid-cols-[auto_minmax(0,1fr)] gap-x-4 border-b py-3 last:border-b-0">
                                <span
                                    dir="ltr"
                                    className="font-display text-pitch dark:text-sun min-w-[56px] text-[22px] leading-none font-extrabold"
                                >
                                    {d.year}
                                </span>
                                <div className="min-w-0">
                                    <p className="flex flex-wrap items-center gap-1.5">
                                        <b className={cn('me-1', wrap)} dir="auto">
                                            {d.title}
                                        </b>
                                        <span className={cn(tag, 'bg-sun text-[#3a2a00]')}>{t('diplomas.status.verified')}</span>
                                    </p>
                                    <p className={cn('text-mute mt-1 text-sm', wrap)} dir="auto">
                                        {d.issuer}
                                    </p>
                                </div>
                            </li>
                        ))}
                    </ul>
                    <p className="text-mute mt-2 text-[13px]">{t('coach_cv.diplomas_note')}</p>
                </>
            )}
        </section>
    );
}

function Career({ cv }: { cv: Cv }) {
    const t = useT();
    const label = useLabels();
    const facts = useEntryFacts();

    return (
        <section className={panel}>
            <h2 className="text-[26px]">{t('coach_cv.career')}</h2>
            {cv.career.length === 0 ? (
                <p className="text-mute mt-1 text-sm">{t('coach_cv.career_empty')}</p>
            ) : (
                <>
                    <ol className="mt-1">
                        {cv.career.map((e, i) => (
                            <li key={i} className="border-line border-b py-3 last:border-b-0">
                                <p className="flex flex-wrap items-center gap-1.5">
                                    <span className="font-semibold">
                                        <CoachPeriod entry={e} />
                                    </span>
                                    <span className={tag}>{label.position(e.role)}</span>
                                    <span className={e.verification === 'team_checked' ? cn(tag, 'bg-sun text-[#3a2a00]') : tag}>
                                        {e.verification === 'team_checked' ? t('coach_career.level.team_checked') : t('coach_career.declared')}
                                    </span>
                                </p>
                                <p className={cn('mt-1 font-semibold', wrap)} dir="auto">
                                    {e.club_name}
                                </p>
                                <p className="text-mute text-sm">{facts(e)}</p>
                                {e.achievements && (
                                    <p className={cn('mt-1 text-sm', wrap)} dir="auto">
                                        {e.achievements}
                                    </p>
                                )}
                            </li>
                        ))}
                    </ol>
                    {cv.career_total > cv.career.length && <p className="text-mute mt-2 text-sm">{t('coach_cv.career_more')}</p>}
                    <p className="text-mute mt-2 text-[13px]">
                        {t('coach_cv.levels_note', { declared: t('coach_career.declared'), checked: t('coach_career.level.team_checked') })}
                    </p>
                </>
            )}
        </section>
    );
}
