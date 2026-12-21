import { useLocale, useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { relativeTime } from '@shared/i18n';
import { useMemo } from 'react';

/** An article card (texts in the reader's language when the team wrote that version, else the original). */
export interface ArticleCard {
    id: number;
    /** codes/news_categories.json */
    category: string;
    /** Plain text, shown as text. */
    title: string;
    summary: string | null;
    /** Site locale of the texts when not the reader's (no automatic translation), else null. */
    language: string | null;
    published_at: string | null;
    /** Demo row of the test site: shown with an "Example" tag. */
    example: boolean;
}

export const chip = 'inline-flex items-center rounded-full bg-soft px-2.5 py-0.5 text-[12px] font-semibold text-ink';

/** "Africa · 2 hours ago" plus the Example / language tags. */
export function ArticleMeta({ article: a, onDark = false }: { article: ArticleCard; onDark?: boolean }) {
    const t = useT();
    const { locale, intl } = useLocale();
    const languageName = useMemo(() => {
        if (!a.language) return null;
        try {
            return new Intl.DisplayNames([intl], { type: 'language' }).of(a.language) ?? a.language;
        } catch {
            return a.language;
        }
    }, [a.language, intl]);

    return (
        <p className={cn('flex flex-wrap items-center gap-x-2 gap-y-1 text-[13px] font-semibold', onDark ? 'text-sun' : 'text-mute')}>
            <span>
                {t(`news_categories.${a.category}`)}
                {a.published_at && <> · {relativeTime(a.published_at, locale)}</>}
            </span>
            {a.example && <span className={chip}>{t('news.example')}</span>}
            {languageName && <span className={chip}>{t('news.in_language', { language: languageName })}</span>}
        </p>
    );
}
