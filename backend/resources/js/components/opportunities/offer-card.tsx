import { NewTabLink } from '@/components/site/new-tab-link';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { cn } from '@/lib/utils';
import { shortDate } from '@shared/i18n';
import { ExternalLink, Globe, TriangleAlert } from 'lucide-react';
import { useId } from 'react';
import type { OfferCard as Offer } from './types';

export const btn = 'inline-flex min-h-11 items-center justify-center rounded-[10px] px-4 py-2.5 font-semibold disabled:opacity-60';
export const btnPitch = cn(btn, 'bg-pitch hover:bg-pitch-2 text-white');
export const btnGhost = cn(btn, 'border-line text-ink hover:border-pitch-2 border bg-transparent');
export const btnSun = cn(btn, 'bg-sun text-[#2b2000] hover:brightness-95');

/** A web offer (decisions.md 2026-12-31) has no club, so no crest: a globe in the crest's place. */
function WebMark() {
    return (
        <span aria-hidden className="bg-soft text-mute grid h-14 w-12 flex-none place-items-center rounded-[10px]">
            <Globe className="size-7" />
        </span>
    );
}

/** Club crest in the club's two colours (no club logos are stored yet). */
export function Crest({ colors }: { colors: [string, string] }) {
    const [primary, secondary] = colors;
    return (
        <svg viewBox="0 0 48 56" aria-hidden className="h-14 w-12 flex-none">
            <path d="M24 2 4 9v17c0 14 9 23 20 28 11-5 20-14 20-28V9L24 2Z" fill={primary} />
            <path d="M4 22h40v8H4z" fill={secondary} opacity=".9" />
            <circle cx="24" cy="26" r="6" fill={secondary} stroke={primary} strokeWidth="2.5" />
        </svg>
    );
}

const tag = 'bg-soft rounded-full px-2.5 py-0.5 text-[13px] font-semibold';

interface Props {
    offer: Offer;
    highlighted?: boolean;
    /** Closed or hidden offer opened from "My applications": shown without Save/Apply/Report. */
    readOnly?: boolean;
    onSave: (offer: Offer) => void;
    onApply: (offer: Offer) => void;
    onReport: (offer: Offer) => void;
}

export function OfferCardItem({ offer: o, highlighted, readOnly, onSave, onApply, onReport }: Props) {
    const t = useT();
    const { intl, percent } = useLocale();
    const label = useLabels();
    const leavingId = useId();
    // "Found on the web" (decisions.md 2026-12-31): who posted it instead of a club; players apply on the original site.
    const web = o.web;

    const ages =
        o.age_min !== null && o.age_max !== null
            ? t('opportunities.ages', { min: o.age_min, max: o.age_max })
            : o.age_min !== null
              ? t('opportunities.ages_from', { min: o.age_min })
              : o.age_max !== null
                ? t('opportunities.ages_to', { max: o.age_max })
                : null;
    const closes = o.deadline ? `${t('opportunities.closes')} ${shortDate(o.deadline, intl)}` : null;
    const place = [o.city, label.country(o.country)].filter(Boolean).join(', ');
    const meta = [place, o.league || label.level(o.level), ages, o.requirement, closes].filter(Boolean) as string[];
    const title = [o.position ? label.position(o.position) : label.offerType(o.type), web ? web.organisation : o.club.name]
        .filter(Boolean)
        .join(' · ');
    const underAge = o.apply_block === 'guardian_required' || (o.role === 'player' && o.age_min !== null && o.age_min < 18);

    return (
        <article
            id={`offer-${o.id}`}
            className={cn(
                'border-line bg-surface grid scroll-mt-24 grid-cols-[48px_minmax(0,1fr)] gap-x-4 gap-y-3 rounded-[14px] border p-4 sm:grid-cols-[48px_minmax(0,1fr)_auto] sm:p-5',
                highlighted && 'ring-sun ring-2',
            )}
        >
            {web ? <WebMark /> : <Crest colors={o.club.crest} />}
            <div className="min-w-0">
                {/* h2: each offer is a main part of the list page (headings in order after the page's h1, accessibility pass). */}
                <h2 className="text-[22px] leading-tight">{title}</h2>
                <p className="text-mute mt-0.5 flex flex-wrap gap-x-3 text-sm">
                    {meta.map((m, i) => (
                        <span key={i}>{m}</span>
                    ))}
                </p>
                {o.description && (
                    <p className="mt-1.5 line-clamp-3 text-sm whitespace-pre-line" dir="auto" title={o.description}>
                        {o.description}
                    </p>
                )}
                <div className="mt-2 flex flex-wrap items-center gap-1.5">
                    {o.is_new && <span className={cn(tag, 'bg-sun text-[#2b2000]')}>{t('opportunities.tag.new')}</span>}
                    <span className={tag}>{label.offerType(o.type)}</span>
                    <span className={tag}>{t(`roles.${o.role}`)}</span>
                    {o.is_womens && <span className={tag}>{t('opportunities.tag.womens')}</span>}
                    {underAge && <span className={cn(tag, 'bg-alert text-white')}>{t('opportunities.tag.guardian')}</span>}
                    {o.club.verified && <span className={cn(tag, 'bg-mint text-pitch dark:text-pitch')}>{t('opportunities.tag.verified')}</span>}
                    {web && (
                        <span className={cn(tag, 'bg-sun text-[#2b2000]')}>
                            {t('opportunities.web.tag')}
                            {web.host && (
                                <>
                                    {' · '}
                                    <bdi dir="ltr">{web.host}</bdi>
                                </>
                            )}
                        </span>
                    )}
                    {web?.example && <span className={tag}>{t('opportunities.web.example')}</span>}
                    {!readOnly && (
                        <button
                            type="button"
                            onClick={() => onReport(o)}
                            className="text-mute hover:text-alert ms-1 min-h-11 text-[13px] underline-offset-2 hover:underline"
                        >
                            {t('opportunities.report.button')}
                        </button>
                    )}
                </div>
                {web && (
                    <p role="note" className="text-alert mt-2 flex items-start gap-1.5 text-sm font-semibold">
                        <TriangleAlert className="mt-0.5 size-4 flex-none" aria-hidden />
                        {t('opportunities.web.note')}
                    </p>
                )}
            </div>
            <div className="col-span-2 flex flex-wrap items-center justify-between gap-3 sm:col-span-1 sm:flex-col sm:items-end sm:justify-between">
                {o.match !== null ? (
                    <div className="text-end leading-none">
                        <b className="font-display text-pitch-2 dark:text-sun text-[32px] font-extrabold">{percent(o.match)}</b>
                        <span className="text-mute block text-[13px]">{t('opportunities.match')}</span>
                    </div>
                ) : (
                    <span />
                )}
                <div className="flex flex-wrap justify-end gap-2">
                    {!readOnly && (
                        <button
                            type="button"
                            onClick={() => onSave(o)}
                            aria-pressed={o.saved}
                            aria-label={o.saved ? t('opportunities.unsave') : t('opportunities.save')}
                            title={o.saved ? t('opportunities.unsave') : t('opportunities.save')}
                            className={cn(
                                'grid size-11 place-items-center rounded-[10px] border text-xl',
                                o.saved ? 'bg-sun border-sun text-[#2b2000]' : 'border-line text-ink hover:border-pitch-2',
                            )}
                        >
                            ★
                        </button>
                    )}
                    {web ? (
                        // Players apply on the original site, never through Contactfoot (no Apply, no messages), and are told
                        // that they leave Contactfoot (decisions.md 2026-12-31). rel adds nofollow: an unchecked site.
                        !readOnly &&
                        web.url && (
                            <div className="flex max-w-full flex-col gap-1 sm:items-end">
                                <NewTabLink
                                    href={web.url}
                                    rel="noopener noreferrer nofollow"
                                    newTabLabel={t('opportunities.web.new_tab')}
                                    aria-describedby={leavingId}
                                    className={cn(btnPitch, 'gap-1.5')}
                                >
                                    {t('opportunities.web.apply')}
                                    <ExternalLink className="size-4 flex-none rtl:-scale-x-100" aria-hidden />
                                </NewTabLink>
                                <p id={leavingId} className="text-mute max-w-[260px] text-[12px] leading-snug sm:text-end">
                                    {t('opportunities.web.leaving', { host: `\u2068${web.host ?? ''}\u2069` })}
                                </p>
                            </div>
                        )
                    ) : o.applied ? (
                        <span className={cn(btn, 'bg-mint text-pitch')}>{t('opportunities.applied')}</span>
                    ) : readOnly || o.apply_block === 'wrong_role' ? null : (
                        <button type="button" onClick={() => onApply(o)} className={btnPitch}>
                            {t('opportunities.apply')}
                        </button>
                    )}
                </div>
            </div>
        </article>
    );
}
