import { linkBtn } from '@/components/network/directory';
import { useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { cn } from '@/lib/utils';
import { ChevronDown } from 'lucide-react';
import { useId, useState } from 'react';

/**
 * One entry of a coach's coaching career as the server sends it (CoachCareerEntry::publicData): My space › My career
 * for coach accounts and the cards of Network › Coaches. Everything is declared by the coach.
 */
export interface CoachEntry {
    start_year: number;
    /** null: a single year, or a role still held. */
    end_year: number | null;
    /** The coach still holds this role (no end year). */
    is_current: boolean;
    club_name: string;
    /** A coach speciality: codes/positions.json, role "coach". */
    role: string;
    /** codes/coach_team_categories.json: men | women | youth */
    team_category: string;
    /** codes/youth_age_groups.json (U9…U23), youth teams only. */
    age_group: string | null;
    country: string;
    /** codes/offer_levels.json, optional. */
    level: string | null;
    achievements: string | null;
}

/** "Youth team U17", "Women's team"… */
export function useTeamLabel() {
    const t = useT();
    return (e: Pick<CoachEntry, 'team_category' | 'age_group'>) =>
        e.team_category === 'youth' && e.age_group
            ? t('coach_career.youth_team', { age: e.age_group })
            : t(`coach_team_categories.${e.team_category}`);
}

/** "Youth team U17 · Academy · Mali": the team, its level (when given) and its country. */
export function useEntryFacts() {
    const label = useLabels();
    const team = useTeamLabel();
    return (e: CoachEntry) => [team(e), label.level(e.level), label.country(e.country)].filter(Boolean).join(' · ');
}

/** "Since 2023" (role still held), "2019–2022" or "2018"; a span of years reads left to right, as on the players' career. */
export function CoachPeriod({ entry: e }: { entry: Pick<CoachEntry, 'start_year' | 'end_year' | 'is_current'> }) {
    const t = useT();
    if (e.is_current) return <>{t('coach_career.since', { year: e.start_year })}</>;
    return <span dir="ltr">{e.end_year ? `${e.start_year}–${e.end_year}` : e.start_year}</span>;
}

/**
 * Network › Coaches card: the number of career entries, opening the card's "Career" section (the latest entries, at
 * most CoachesController::MAX_CAREER_SHOWN). Only "declared" wording: nobody checks a coach's career yet.
 */
export function CoachCareerSection({ entries, count }: { entries: CoachEntry[]; count: number }) {
    const t = useT();
    const label = useLabels();
    const facts = useEntryFacts();
    const [open, setOpen] = useState(false);
    const id = useId();
    if (count === 0) return null;

    return (
        <div className="mt-1">
            <button
                type="button"
                onClick={() => setOpen((v) => !v)}
                aria-expanded={open}
                aria-controls={id}
                className={cn(linkBtn, 'inline-flex min-h-10 items-center gap-1')}
            >
                {t('coaches.career.entries', { count })}
                <ChevronDown aria-hidden className={cn('size-4 transition-transform', open && 'rotate-180')} />
            </button>
            <section id={id} hidden={!open} className="bg-soft text-ink mt-1 rounded-[10px] p-3 text-sm">
                <h4 className="font-sans text-sm font-bold">{t('coaches.career.title')}</h4>
                <ol className="mt-1.5 flex flex-col gap-2.5">
                    {entries.map((e, i) => (
                        <li key={i} className="min-w-0 [overflow-wrap:anywhere]">
                            <p className="font-semibold">
                                <CoachPeriod entry={e} /> · {label.position(e.role)}
                            </p>
                            <p>
                                <bdi>{e.club_name}</bdi>
                            </p>
                            <p className="text-mute">{facts(e)}</p>
                            {e.achievements && (
                                <p className="text-mute mt-0.5" dir="auto">
                                    {e.achievements}
                                </p>
                            )}
                        </li>
                    ))}
                </ol>
                {count > entries.length && <p className="text-mute mt-2 text-[13px]">{t('coaches.career.more', { count: entries.length })}</p>}
                <p className="text-mute mt-2 text-[13px]">{t('coaches.career.declared')}</p>
            </section>
        </div>
    );
}
