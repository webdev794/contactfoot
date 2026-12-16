import { btnPitch } from '@/components/opportunities/offer-card';
import { openAuthDialog } from '@/components/site/account-menu';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { useLocale, useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { Head, router } from '@inertiajs/react';
import { TRAINING_QUIZ_OPTIONS } from '@shared';
import { useRef, useState } from 'react';

interface Props {
    stats: { open_offers: number; countries_covered: number; new_today: number };
    signedIn: boolean;
    /** Lesson codes in order (packages/shared/src/codes/training_lessons.json). */
    lessons: string[];
    /** Lessons this user finished (quiz answered right), stored on the server. */
    done: string[];
}

type Result = { lesson: string; ok: boolean; message: string } | null;

const panel = 'rounded-[14px] border border-line bg-surface p-[18px]';
const POINTS = ['p1', 'p2', 'p3'] as const;

export default function Training({ stats, signedIn, lessons, done }: Props) {
    const t = useT();
    const { number } = useLocale();
    const [open, setOpen] = useState(lessons[0]);
    const [result, setResult] = useState<Result>(null);
    const [busy, setBusy] = useState(false);
    const detail = useRef<HTMLElement>(null);
    const total = lessons.length;
    const finished = done.length;
    const allDone = total > 0 && finished >= total;

    const choose = (code: string) => {
        setOpen(code);
        setResult(null);
        // On phones the lesson is below the list: bring it into view.
        if (window.matchMedia('(max-width: 1023px)').matches) {
            requestAnimationFrame(() => detail.current?.scrollIntoView({ behavior: 'smooth', block: 'start' }));
        }
    };

    const answer = (index: number) => {
        if (!signedIn) {
            openAuthDialog('signin');
            return;
        }
        const lesson = open;
        setBusy(true);
        router.post(
            route('training.answer', lesson),
            { answer: index },
            {
                preserveScroll: true,
                preserveState: true,
                onSuccess: () => setResult({ lesson, ok: true, message: 'training.correct' }),
                onError: (errors) => setResult({ lesson, ok: false, message: errors.answer ?? 'training.errors.answer' }),
                onFinish: () => setBusy(false),
            },
        );
    };

    const k = (key: string) => `training.lessons.${open}.${key}`;
    const shown = result?.lesson === open ? result : null;

    return (
        <SiteLayout
            hero={
                <SiteHero
                    title={t('pages.training.title')}
                    subtitle={t('pages.training.subtitle')}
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
            <Head title={t('nav.training')} />

            <section className={panel}>
                {signedIn ? (
                    <>
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h2 className="text-[24px]">{t('training.progress_count', { done: number(finished), total: number(total) })}</h2>
                            {allDone && (
                                <span className="bg-sun rounded-full px-3 py-1 text-[13px] font-semibold text-[#3a2a00]">
                                    {t('training.badge_earned')}
                                </span>
                            )}
                        </div>
                        <div
                            className="bg-soft mt-3 h-2.5 overflow-hidden rounded-full"
                            role="progressbar"
                            aria-valuemin={0}
                            aria-valuemax={total}
                            aria-valuenow={finished}
                            aria-label={t('nav.training')}
                        >
                            <i
                                className="bg-pitch-2 block h-full rounded-full"
                                style={{ width: `${total ? Math.round((finished / total) * 100) : 0}%` }}
                            />
                        </div>
                    </>
                ) : (
                    <div className="flex flex-wrap items-center justify-between gap-3">
                        <p className="text-mute max-w-[70ch]">{t('training.guest')}</p>
                        <button type="button" onClick={() => openAuthDialog('signin')} className={btnPitch}>
                            {t('opportunities.card.sign_in')}
                        </button>
                    </div>
                )}
            </section>

            <div className="mt-4 grid gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,400px)]">
                <ol className="flex flex-col gap-2">
                    {lessons.map((code, i) => {
                        const isDone = done.includes(code);
                        const on = code === open;
                        return (
                            <li key={code}>
                                <button
                                    type="button"
                                    onClick={() => choose(code)}
                                    aria-current={on ? 'true' : undefined}
                                    className={cn(
                                        'flex min-h-14 w-full items-center gap-3 rounded-[12px] border px-3 py-2 text-start font-semibold',
                                        on ? 'border-pitch-2 bg-soft' : 'border-line bg-surface hover:border-pitch-2',
                                    )}
                                >
                                    <span
                                        aria-hidden
                                        className="bg-pitch flex size-9 flex-none items-center justify-center rounded-full text-[15px] font-bold text-white"
                                    >
                                        {isDone ? '✓' : number(i + 1)}
                                    </span>
                                    <span>{t(`training.lessons.${code}.title`)}</span>
                                    {isDone && <span className="sr-only">{t('training.done')}</span>}
                                </button>
                            </li>
                        );
                    })}
                </ol>

                {open && (
                    <section ref={detail} className={cn(panel, 'scroll-mt-4 self-start')} aria-live="polite">
                        <h2 className="text-[26px]">{t(k('title'))}</h2>
                        <ul className="mt-2 list-disc space-y-1.5 ps-5">
                            {POINTS.map((p) => (
                                <li key={p}>{t(k(p))}</li>
                            ))}
                        </ul>
                        <h3 className="mt-4 text-[19px]">{t('training.quiz_question', { question: t(k('question')) })}</h3>
                        <div className="mt-2 flex flex-col gap-2">
                            {Array.from({ length: TRAINING_QUIZ_OPTIONS }, (_, i) => (
                                <button
                                    key={i}
                                    type="button"
                                    disabled={busy}
                                    onClick={() => answer(i)}
                                    className="border-line hover:border-pitch-2 min-h-12 rounded-[10px] border px-3 py-2 text-start disabled:opacity-60"
                                >
                                    {t(k(`o${i + 1}`))}
                                </button>
                            ))}
                        </div>
                        {shown ? (
                            <p
                                role="status"
                                className={cn(
                                    'mt-3 rounded-[10px] px-3 py-2 text-sm font-semibold',
                                    shown.ok ? 'bg-mint text-pitch' : 'bg-alert/15 text-alert',
                                )}
                            >
                                {t(shown.message)}
                            </p>
                        ) : (
                            done.includes(open) && <p className="text-pitch-2 dark:text-sun mt-3 text-sm font-semibold">✓ {t('training.done')}</p>
                        )}
                        {!signedIn && <p className="text-mute mt-3 text-[13px]">{t('training.guest')}</p>}
                    </section>
                )}
            </div>
        </SiteLayout>
    );
}
