import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { CardQr } from '@/components/passport/card-qr';
import { FieldError, inputClass } from '@/components/passport/fields';
import { useLocale, useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import type { SharedData } from '@/types';
import { router, usePage } from '@inertiajs/react';
import { shortDate } from '@shared/i18n';
import { useState } from 'react';

/** PlayerCardController::ownerData / CoachCvController::ownerData: the public link, or why it can't be shared (no switch then). */
export interface CardShareData {
    /** hidden: by the Contactfoot team after a report (decisions.md 2026-12-31), with `reason`. */
    block: 'minor' | 'no_dob' | 'no_profile' | 'suspended' | 'hidden' | null;
    reason?: string | null;
    url: string | null;
    since: string | null;
}

/** The player card (/card/{token}) or the Coach CV (/cv/{token}, decisions.md 2026-12-30): same tools, own texts and routes. */
const KINDS = {
    player: {
        id: 'card-share-title',
        title: 'passport.share.title',
        text: 'player_card',
        routes: 'passport.card',
        field: 'card',
        qr: { title: 'player_card.qr.title', alt: 'player_card.qr.alt', hint: 'player_card.qr.hint', file: 'contactfoot-player-card-qr' },
    },
    coach: {
        id: 'cv-share-title',
        title: 'coach_cv.share_title',
        text: 'coach_cv',
        routes: 'passport.cv',
        field: 'cv',
        qr: { title: 'coach_cv.qr.title', alt: 'coach_cv.qr.alt', hint: 'coach_cv.qr.hint', file: 'contactfoot-coach-cv-qr' },
    },
} as const;

// Accessibility part 2: 44 px tall on phones ("See my card" is a link: `hit-area`).
const link = 'hit-area text-pitch-2 dark:text-sun min-h-11 px-1 text-sm font-semibold underline underline-offset-2';

/**
 * My passport › "Share my player card" (decisions.md 2026-12-28): players 18 and over make a public link (/card/{token}),
 * copy it, share it (the browser's share sheet where it has one, else copy), make a new link (the old one stops at once)
 * or turn sharing off. Under 18, without a date of birth or a passport: only the reason, no switch.
 */
export function CardShare({ data, kind = 'player' }: { data: CardShareData; kind?: keyof typeof KINDS }) {
    const k = KINDS[kind];
    // Texts of this kind: the Coach CV has its own; the buttons that say nothing of a card are shared.
    const own = (key: string) => `${k.text}.${key}`;
    const t = useT();
    const { intl } = useLocale();
    const { errors } = usePage<SharedData & { errors: Record<string, string> }>().props;
    const [busy, setBusy] = useState(false);
    const [copied, setCopied] = useState<'ok' | 'failed' | null>(null);
    const opts = { preserveScroll: true, preserveState: true, onFinish: () => setBusy(false) };
    const send = (method: 'post' | 'delete', name: string, confirmText?: string) => {
        if (confirmText && !window.confirm(confirmText)) return;
        setBusy(true);
        setCopied(null);
        if (method === 'post') router.post(route(name), {}, opts);
        else router.delete(route(name), opts);
    };
    const copy = async () => {
        if (!data.url) return;
        try {
            await navigator.clipboard.writeText(data.url);
            setCopied('ok');
        } catch {
            setCopied('failed');
        }
    };
    const share = async () => {
        if (!data.url) return;
        if (typeof navigator.share === 'function') {
            try {
                await navigator.share({ title: t(own('share_text')), url: data.url });
            } catch {
                // closed by the player: nothing to do
            }
            return;
        }
        await copy();
    };

    return (
        <section aria-labelledby={k.id}>
            <h3 id={k.id} className="mt-4 text-[22px]">
                {t(k.title)}
            </h3>
            {data.block ? (
                <p className="text-mute mt-1 text-sm" role="note">
                    {t(own(`errors.${data.block}`))}
                    {data.block === 'hidden' && data.reason && (
                        <span className="block [overflow-wrap:anywhere]">
                            {t('profile_report.hidden.reason', { reason: `\u2068${data.reason}\u2069` })}
                        </span>
                    )}
                </p>
            ) : (
                <>
                    <p className="mt-1 text-sm">{t(own('intro'))}</p>
                    {data.url ? (
                        <>
                            <div className="mt-2 flex flex-wrap items-start gap-2">
                                <input
                                    readOnly
                                    dir="ltr"
                                    value={data.url}
                                    aria-label={t(own('link_label'))}
                                    onFocus={(e) => e.currentTarget.select()}
                                    className={cn(inputClass, 'min-w-0 flex-[1_1_220px] text-start')}
                                />
                                <button type="button" onClick={copy} className={btnPitch}>
                                    {copied === 'ok' ? t('player_card.copied') : t('passport.share.copy')}
                                </button>
                                <button type="button" onClick={share} className={btnGhost}>
                                    {t('player_card.share')}
                                </button>
                            </div>
                            <p className="mt-1 text-sm" role="status">
                                {copied === 'failed' ? t('player_card.copy_failed') : copied === 'ok' ? t('player_card.copied') : ''}
                            </p>
                            {data.since && <p className="text-mute text-sm">{t(own('since'), { date: shortDate(data.since, intl) })}</p>}
                            <p className="mt-1 flex flex-wrap gap-x-3">
                                <a href={data.url} className={cn(link, 'inline-flex items-center')}>
                                    {t(own('open'))}
                                </a>
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={() => send('post', `${k.routes}.renew`, t('player_card.new_link_confirm'))}
                                    className={link}
                                >
                                    {t('player_card.new_link')}
                                </button>
                                <button
                                    type="button"
                                    disabled={busy}
                                    onClick={() => send('delete', `${k.routes}.stop`, t('player_card.turn_off_confirm'))}
                                    className={link}
                                >
                                    {t('player_card.turn_off')}
                                </button>
                            </p>
                            <CardQr url={data.url} texts={k.qr} />
                        </>
                    ) : (
                        <>
                            <p className="text-mute mt-1 text-sm">{t(own('off'))}</p>
                            <button type="button" disabled={busy} onClick={() => send('post', `${k.routes}.share`)} className={cn(btnPitch, 'mt-2')}>
                                {t(own('turn_on'))}
                            </button>
                        </>
                    )}
                    <p className="text-mute mt-2 text-[13px]">{t(own('what'))}</p>
                </>
            )}
            <FieldError message={errors?.[k.field]} />
        </section>
    );
}
