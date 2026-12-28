import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { FieldError } from '@/components/passport/fields';
import { useLocale, useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { router } from '@inertiajs/react';
import { shortDate } from '@shared/i18n';
import { useState } from 'react';

/**
 * My career for members of a verified club (Administration part 3c, decisions.md 2026-12-28): "Career confirmations" —
 * the entries players declared with the club and asked to be checked (CareerChecks::forClub): waiting ones first. A
 * decision goes back with the entry's version, so it never applies to an entry changed since; the server answers
 * career.errors.check_changed otherwise. Typed texts (names, clubs, details) are isolated inside translated sentences.
 */
export interface ClubCareerRow {
    id: number;
    version: string;
    player: string;
    position: string | null;
    age: number | null;
    minor: boolean;
    year: number;
    end_year: number | null;
    type: string;
    club_name: string;
    details: string | null;
    matches: number | null;
    goals: number | null;
    assists: number | null;
    state: 'waiting' | 'confirmed' | 'rejected';
    requested_on: string | null;
    decided_on: string | null;
}

export interface ClubCareerData {
    name: string;
    rows: ClubCareerRow[];
    waiting: number;
    total: number;
    maxRows: number;
}

const panel = 'rounded-[14px] border border-line bg-surface p-[18px]';
const tag = 'inline-flex items-center rounded-full bg-soft px-2.5 py-0.5 text-[13px] font-semibold text-ink';
const isolate = (text: string) => `\u2068${text}\u2069`;

export function yearLabel(e: { year: number; end_year: number | null }): string {
    if (!e.end_year || e.end_year === e.year) return String(e.year);
    return e.end_year === e.year + 1 ? `${e.year}/${String(e.end_year).slice(-2)}` : `${e.year}–${e.end_year}`;
}

export function ClubConfirmations({ data }: { data: ClubCareerData }) {
    const t = useT();
    const { intl, number } = useLocale();
    const [busy, setBusy] = useState<number | null>(null);
    const [errors, setErrors] = useState<Record<number, string>>({});
    const date = (d: string | null) => (d ? shortDate(d, intl) : '');

    const decide = (row: ClubCareerRow, decision: 'confirm' | 'reject') => {
        setBusy(row.id);
        setErrors((e) => ({ ...e, [row.id]: '' }));
        router.post(
            route('career.confirm', row.id),
            { decision, version: row.version },
            {
                preserveScroll: true,
                preserveState: true,
                onError: (e) =>
                    setErrors((all) => ({ ...all, [row.id]: e.decision ?? e.version ?? Object.values(e)[0] ?? 'career.errors.check_changed' })),
                onFinish: () => setBusy(null),
            },
        );
    };

    return (
        <section className={panel} aria-labelledby="career-confirmations-title">
            <h2 id="career-confirmations-title" className="text-[24px]">
                {t('career.club.title')}
            </h2>
            <p className="text-mute mt-1 max-w-[90ch] text-sm [overflow-wrap:anywhere]">{t('career.club.intro', { club: isolate(data.name) })}</p>
            {data.waiting > 0 && (
                <p className="bg-sun mt-3 rounded-[10px] px-3 py-2.5 text-[15px] font-semibold text-[#2b2000]" role="status">
                    {t('career.club.waiting', { count: data.waiting })}
                </p>
            )}
            {data.rows.length === 0 ? (
                <p className="bg-soft mt-3 rounded-[10px] px-3 py-2.5 text-[15px] [overflow-wrap:anywhere]">
                    {t('career.club.empty', { club: isolate(data.name) })}
                </p>
            ) : (
                <ul className="mt-2">
                    {data.rows.map((row) => {
                        const id = `career-check-${row.id}`;
                        const stats = (['matches', 'goals', 'assists'] as const).filter((k) => row[k] != null);
                        const meta = [
                            row.position ? t(`positions.${row.position}`) : '',
                            row.age != null ? t('career.club.age', { age: number(row.age) }) : '',
                            row.requested_on ? t('career.club.requested', { date: date(row.requested_on) }) : '',
                        ].filter(Boolean);
                        return (
                            <li key={row.id} className="border-line flex flex-wrap items-center justify-between gap-3 border-t py-3 first:border-t-0">
                                <div className="min-w-0 flex-1 basis-64">
                                    <p id={id} className="font-semibold break-words">
                                        <span dir="auto">{row.player}</span>
                                    </p>
                                    <p className="text-mute text-sm break-words">{meta.join(' · ')}</p>
                                    {row.minor && <p className="text-mute text-sm">{t('career.club.minor')}</p>}
                                    <p className="mt-1 flex flex-wrap items-center gap-x-2 gap-y-1 text-[15px]">
                                        <b dir="ltr">{yearLabel(row)}</b>
                                        {/* B262: a flex item keeps its longest word as its minimum width unless it may break anywhere. */}
                                        <span dir="auto" className="min-w-0 [overflow-wrap:anywhere]">
                                            {row.club_name}
                                        </span>
                                        <span className={tag}>{t(`career_types.${row.type}`)}</span>
                                    </p>
                                    {stats.length > 0 && (
                                        <p className="text-mute text-sm">
                                            {stats
                                                .map((k) => `${number(row[k] ?? 0)} ${t(`career.kpi.${k}_count`, { count: row[k] ?? 0 })}`)
                                                .join(' · ')}
                                        </p>
                                    )}
                                    {row.details && (
                                        <p className="text-sm break-words" dir="auto">
                                            {row.details}
                                        </p>
                                    )}
                                    <p
                                        className={cn(
                                            tag,
                                            'mt-1.5',
                                            row.state === 'waiting' && 'bg-sun text-[#2b2000]',
                                            row.state === 'confirmed' && 'bg-pitch text-white',
                                        )}
                                    >
                                        {row.state === 'waiting'
                                            ? t('free_agents.confirm.pending')
                                            : t(`free_agents.confirm.${row.state}`, { date: date(row.decided_on) })}
                                    </p>
                                    <FieldError message={errors[row.id] || undefined} />
                                </div>
                                <div className="flex flex-wrap gap-2">
                                    {row.state !== 'confirmed' && (
                                        <button
                                            type="button"
                                            className={btnPitch}
                                            disabled={busy !== null}
                                            aria-describedby={id}
                                            onClick={() => decide(row, 'confirm')}
                                        >
                                            {t('free_agents.confirm.confirm')}
                                        </button>
                                    )}
                                    {row.state !== 'rejected' && (
                                        <button
                                            type="button"
                                            className={btnGhost}
                                            disabled={busy !== null}
                                            aria-describedby={id}
                                            onClick={() => decide(row, 'reject')}
                                        >
                                            {t('free_agents.confirm.reject')}
                                        </button>
                                    )}
                                </div>
                            </li>
                        );
                    })}
                </ul>
            )}
            {data.total > data.rows.length && <p className="text-mute mt-3 text-sm">{t('career.club.first', { shown: number(data.rows.length) })}</p>}
        </section>
    );
}
