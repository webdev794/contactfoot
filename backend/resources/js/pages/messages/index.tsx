import { MessageFile, useFileSize, type MessageFileData } from '@/components/messages/message-file';
import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { FieldError, inputClass } from '@/components/passport/fields';
import { openAuthDialog } from '@/components/site/account-menu';
import { HeroStat, SiteHero } from '@/components/site/site-hero';
import SiteLayout from '@/layouts/site-layout';
import { useDir, useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { pagePath } from '@/lib/site';
import { cn } from '@/lib/utils';
import { Head, Link, router, useForm } from '@inertiajs/react';
import * as Dialog from '@radix-ui/react-dialog';
import { relativeTime } from '@shared/i18n';
import { checkMessage } from '@shared/offerChecker';
import { FileText, Paperclip, TriangleAlert, X } from 'lucide-react';
import { FormEvent, useEffect, useId, useRef, useState } from 'react';

interface Header {
    id: number;
    /** null: the other side erased their account. */
    title: string | null;
    /** A photographer's studio name from Network › Photographers (B77), shown before the account name. */
    studio: string | null;
    initials: string;
    /** A role code (coach, agent...), or club/academy for a club side. */
    kind: string | null;
    country: string | null;
    context:
        | { type: 'application'; position: string | null; role: string | null }
        | { type: 'trial'; title: string | null }
        /** Football › Trial days: a registration (event title, date Y-m-d). */
        | { type: 'trial_day'; title: string | null; date: string | null }
        /** My space › Scholarships "Message the club": the university of the club's scholarship. */
        | { type: 'scholarship'; title: string | null }
        /** Network › For clubs "Invite to trial": date Y-m-d. */
        | { type: 'invitation'; date: string | null }
        /** Network › Photographers "Book": the latest booking request (service code, match date Y-m-d). */
        | { type: 'booking'; service: string; date: string | null }
        | null;
    /** Guardians: the child whose conversation this is. */
    ward: string | null;
    blocked: boolean;
}

interface ListItem extends Header {
    unread: number;
    last: string | null;
    /** The latest message carried a photo or a PDF. */
    last_file: 'photo' | 'pdf' | null;
    last_at: string | null;
}

interface ThreadMessage {
    id: number;
    mine: boolean;
    author: string | null;
    /** Written by a parent or guardian for this child (name; '' = the child's account was erased), null otherwise. */
    guardian_of: string | null;
    /** The text, or the caption of a file (may then be empty). */
    body: string;
    /** Its photo or PDF (decisions.md 2026-12-31 "Messages: attachments"). */
    file: MessageFileData | null;
    /** Y-m-d: this message carried a trial invitation (Network › For clubs) for that date. */
    invitation_date: string | null;
    /** This message carried a photographer booking request (Network › Photographers). */
    booking: { service: string; date: string | null; venue: string } | null;
    at: string | null;
}

/** The attach button (MessageFiles::options): the picker's types, PDF allowed here (never with a player under 18), limits. */
interface AttachOptions {
    pdf: boolean;
    photoTypes: string[];
    accept: string;
    photoMb: number;
    pdfMb: number;
    photoBytes: number;
    pdfBytes: number;
}

interface Thread extends Header {
    role: 'person' | 'club' | 'guardian';
    blocked_by_me: boolean;
    /** Why the viewer can't write now (messages.errors.*), null when they can. */
    block: string | null;
    /** Null while the viewer can't write. */
    attach: AttachOptions | null;
    show_authors: boolean;
    messages: ThreadMessage[];
}

/** A chosen file's kind as the browser tells it (type, else the name's extension); the server reads the bytes again. */
function chosenKind(file: File, attach: AttachOptions): 'photo' | 'pdf' | null {
    const type = file.type.toLowerCase();
    if (attach.photoTypes.includes(type)) return 'photo';
    if (type === 'application/pdf') return 'pdf';
    if (type !== '') return null;
    if (/\.(jpe?g|png|webp)$/i.test(file.name)) return 'photo';
    return /\.pdf$/i.test(file.name) ? 'pdf' : null;
}

interface Props {
    stats: { open_offers: number; countries_covered: number; new_today: number };
    mode: 'guest' | 'member';
    conversations: ListItem[];
    thread: Thread | null;
    options?: { maxLength: number; reportTypes: string[] };
}

const POLL_MS = 30_000;

/** "Moussa Films · Moussa Ndiaye" for a photographer's studio (B77), else the name; null = erased account. */
const headerName = (h: Pick<Header, 'title' | 'studio'>, deleted: string) =>
    h.title === null ? deleted : h.studio ? `${h.studio} · ${h.title}` : h.title;
const RELOAD = ['conversations', 'thread', 'notifications'];
const linkBtn = 'hit-area text-pitch-2 dark:text-sun min-h-11 px-1 text-sm font-semibold underline underline-offset-2';

// Warnings of each message text already checked: the thread re-renders on every keystroke and every 30 s poll, and a
// message is checked once, not on every render (B92). Cleared when it grows large.
const warningCache = new Map<string, string[]>();

/** Warning signs in a message from the other side: the offer checker's signs plus contact details or links (shared rules). */
function warningsOf(body: string): string[] {
    const cached = warningCache.get(body);
    if (cached) return cached;
    const result = checkMessage(body);
    const flags: string[] = result.flags.map((f) => `opportunities.checker.flags.${f}`);
    if (result.outsideContact) flags.push('messages.warn.outside_contact');
    if (warningCache.size >= 500) warningCache.clear();
    warningCache.set(body, flags);
    return flags;
}

/** "Trial invitation: 29 Dec 2026" in the reader's language. */
function useInvitationText() {
    const t = useT();
    const { intl } = useLocale();
    return (date: string | null) =>
        t('messages.context.invitation', {
            date: date ? new Intl.DateTimeFormat(intl, { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(`${date}T12:00:00`)) : '',
        });
}

/** "Booking request: Full match video · 20 Dec 2026" (+ " · venue") in the reader's language. */
function useBookingText() {
    const t = useT();
    const { intl } = useLocale();
    return (b: { service: string; date: string | null; venue?: string }) =>
        [
            t('messages.context.booking', {
                service: t(`photo_services.${b.service}`),
                date: b.date
                    ? new Intl.DateTimeFormat(intl, { day: 'numeric', month: 'short', year: 'numeric' }).format(new Date(`${b.date}T12:00:00`))
                    : '',
            }),
            b.venue,
        ]
            .filter(Boolean)
            .join(' · ');
}

function useSubtitle() {
    const t = useT();
    const labels = useLabels();
    const invitation = useInvitationText();
    const booking = useBookingText();
    return (h: Header) => {
        const who = h.kind ? t(`roles.${h.kind}`) : '';
        const context =
            h.context?.type === 'application'
                ? t('messages.context.application', { what: labels.position(h.context.position) })
                : h.context?.type === 'trial'
                  ? t('messages.context.trial', { what: h.context.title ?? '' })
                  : h.context?.type === 'trial_day'
                    ? t('messages.context.trial_day', { what: h.context.title ?? '' })
                    : h.context?.type === 'scholarship'
                      ? t('messages.context.scholarship', { what: h.context.title ?? '' })
                      : h.context?.type === 'invitation'
                        ? invitation(h.context.date)
                        : h.context?.type === 'booking'
                          ? booking(h.context)
                          : null;
        return [who, labels.country(h.country), context].filter(Boolean).join(' · ');
    };
}

export default function Messages({ stats, mode, conversations, thread, options }: Props) {
    const t = useT();
    const { number } = useLocale();

    // Fresh messages without websockets (shared hosting): reload the inbox every 30 s while the tab is
    // visible, and at once when the tab comes back. Opening the page marks the open conversation read.
    useEffect(() => {
        if (mode !== 'member') return;
        const reload = () => {
            if (document.visibilityState === 'visible') router.reload({ only: RELOAD });
        };
        const timer = window.setInterval(reload, POLL_MS);
        document.addEventListener('visibilitychange', reload);
        return () => {
            window.clearInterval(timer);
            document.removeEventListener('visibilitychange', reload);
        };
    }, [mode]);

    return (
        <SiteLayout
            hero={
                <SiteHero
                    title={t('pages.messages.title')}
                    subtitle={t('pages.messages.subtitle')}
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
            <Head title={t('nav.messages')} />

            {mode === 'guest' ? (
                <section className="border-line bg-surface rounded-[14px] border p-[18px]">
                    <p>{t('messages.guest')}</p>
                    <button type="button" onClick={() => openAuthDialog('signin')} className={cn(btnPitch, 'mt-3')}>
                        {t('messages.sign_in')}
                    </button>
                </section>
            ) : (
                <>
                    <div className="border-line bg-surface grid min-h-[480px] overflow-hidden rounded-[14px] border md:grid-cols-[minmax(0,300px)_minmax(0,1fr)]">
                        <ConversationList conversations={conversations} selected={thread?.id ?? null} />
                        <div className="flex min-w-0 flex-col">
                            {thread ? (
                                <Conversation key={thread.id} thread={thread} options={options} />
                            ) : (
                                <div className="text-mute p-5">
                                    <p>{t('messages.empty')}</p>
                                    <p className="mt-2 text-sm">{t('messages.empty_hint')}</p>
                                </div>
                            )}
                        </div>
                    </div>
                    <p className="text-mute mt-3 text-sm">{t('messages.note')}</p>
                </>
            )}
        </SiteLayout>
    );
}

function ConversationList({ conversations, selected }: { conversations: ListItem[]; selected: number | null }) {
    const t = useT();
    const { locale, number } = useLocale();
    const subtitle = useSubtitle();
    if (conversations.length === 0) return <div className="border-line border-b md:border-e md:border-b-0" />;

    return (
        <nav aria-label={t('messages.list')} className="border-line max-h-[220px] overflow-auto border-b md:max-h-[560px] md:border-e md:border-b-0">
            <ul>
                {conversations.map((c) => (
                    <li key={c.id}>
                        <Link
                            href={route('messages', { c: c.id })}
                            only={RELOAD}
                            preserveScroll
                            preserveState
                            aria-current={c.id === selected ? 'true' : undefined}
                            className={cn(
                                'border-line hover:bg-soft flex min-h-16 w-full items-center gap-2.5 border-b p-3 text-start',
                                c.id === selected && 'bg-mint dark:bg-soft',
                            )}
                        >
                            <span
                                aria-hidden
                                className="bg-sun grid size-10 flex-none place-items-center rounded-full text-[15px] font-bold text-[#2b2000]"
                            >
                                {c.initials}
                            </span>
                            <span className="min-w-0 flex-1">
                                <b className="block truncate" dir="auto">
                                    {headerName(c, t('messages.deleted_user'))}
                                </b>
                                <span className="text-mute block truncate text-sm">
                                    {c.ward
                                        ? t('messages.ward_of', { name: c.ward })
                                        : subtitle(c) ||
                                          c.last ||
                                          (c.last_file ? t(c.last_file === 'pdf' ? 'messages.attach.pdf' : 'messages.attach.photo') : '')}
                                </span>
                                {c.last_at && <small className="text-mute text-[13px]">{relativeTime(c.last_at, locale)}</small>}
                            </span>
                            {c.unread > 0 && (
                                <i className="bg-alert rounded-full px-1.5 text-[13px] leading-[18px] font-bold text-white not-italic">
                                    <span className="sr-only">{t('notifications.unread', { count: c.unread })}</span>
                                    <span aria-hidden>{number(c.unread)}</span>
                                </i>
                            )}
                        </Link>
                    </li>
                ))}
            </ul>
        </nav>
    );
}

function Conversation({ thread, options }: { thread: Thread; options?: Props['options'] }) {
    const t = useT();
    // B302: the author line follows the page's direction (the bubble's text keeps its own), names isolated.
    const pageDir = useDir();
    const { locale, percent } = useLocale();
    const subtitle = useSubtitle();
    const invitation = useInvitationText();
    const booking = useBookingText();
    const [reporting, setReporting] = useState(false);
    const bubbles = useRef<HTMLDivElement>(null);
    const fileInput = useRef<HTMLInputElement>(null);
    const rulesId = `attach-rules-${useId().replace(/:/g, '')}`;
    const fileSize = useFileSize();
    const form = useForm<{ body: string; file: File | null }>({ body: '', file: null });
    const errors = form.errors as Record<string, string | undefined>;
    // A file refused before it is sent (type, size, no PDF with a player under 18): nothing is uploaded.
    const [fileError, setFileError] = useState<string | null>(null);
    const lastId = thread.messages.at(-1)?.id;
    const attach = thread.attach;
    const chosen = form.data.file;
    const chosenPhoto = chosen !== null && attach !== null && chosenKind(chosen, attach) === 'photo';
    // The chosen photo shown small before sending (read from the device, nothing is sent).
    const [localPreview, setLocalPreview] = useState<string | null>(null);
    useEffect(() => {
        if (!chosen || !chosenPhoto) {
            setLocalPreview(null);
            return;
        }
        const url = URL.createObjectURL(chosen);
        setLocalPreview(url);
        return () => URL.revokeObjectURL(url);
    }, [chosen, chosenPhoto]);

    // Newest message in view when the conversation opens or a message arrives.
    useEffect(() => {
        if (bubbles.current) bubbles.current.scrollTop = bubbles.current.scrollHeight;
    }, [lastId]);

    const clearFile = () => {
        form.setData('file', null);
        setFileError(null);
        if (fileInput.current) fileInput.current.value = '';
    };
    const chooseFile = (file: File | null) => {
        setFileError(null);
        form.clearErrors('file');
        if (!file || !attach) return clearFile();
        const kind = chosenKind(file, attach);
        const refusal =
            kind === null
                ? 'messages.errors.file_type'
                : kind === 'pdf' && !attach.pdf
                  ? 'messages.errors.file_minor_pdf'
                  : kind === 'photo' && file.size > attach.photoBytes
                    ? 'messages.errors.file_photo_size'
                    : kind === 'pdf' && file.size > attach.pdfBytes
                      ? 'messages.errors.file_pdf_size'
                      : null;
        if (refusal) {
            form.setData('file', null);
            if (fileInput.current) fileInput.current.value = '';
            setFileError(refusal);
            return;
        }
        form.setData('file', file);
    };

    const send = (e: { preventDefault(): void }) => {
        e.preventDefault();
        if (form.processing) return;
        if (form.data.file) {
            form.post(route('messages.files.store', thread.id), {
                preserveScroll: true,
                forceFormData: true,
                onSuccess: () => {
                    form.reset();
                    clearFile();
                },
            });
            return;
        }
        if (!form.data.body.trim()) return;
        form.post(route('messages.send', thread.id), { preserveScroll: true, onSuccess: () => form.reset('body') });
    };
    const toggleBlock = () => {
        const opts = { preserveScroll: true };
        if (thread.blocked_by_me) router.delete(route('messages.unblock', thread.id), opts);
        else if (window.confirm(t('messages.block_confirm'))) router.post(route('messages.block', thread.id), {}, opts);
    };

    const title = headerName(thread, t('messages.deleted_user'));
    const sub = subtitle(thread);

    return (
        <>
            <div className="border-line flex flex-wrap items-center justify-between gap-x-3 gap-y-1 border-b px-3.5 py-2.5">
                <div className="min-w-0">
                    <h2 className="font-sans text-base font-bold" dir="auto">
                        {title}
                    </h2>
                    {sub && <p className="text-mute text-sm">{sub}</p>}
                </div>
                <div className="flex gap-3">
                    <button type="button" onClick={toggleBlock} className={linkBtn}>
                        {thread.blocked_by_me ? t('messages.unblock') : t('messages.block')}
                    </button>
                    <button type="button" onClick={() => setReporting(true)} className={linkBtn}>
                        {t('messages.report.open')}
                    </button>
                </div>
            </div>
            <p className="bg-sun/25 px-3.5 py-2 text-sm">{t('messages.safety')}</p>
            {thread.ward && (
                <p className="bg-mint text-pitch px-3.5 py-2 text-sm">
                    {t(thread.block === 'read_only' ? 'messages.guardian_note' : 'messages.guardian_note_reply', { name: thread.ward })}
                </p>
            )}

            <div ref={bubbles} className="flex max-h-[420px] min-h-[240px] flex-1 flex-col gap-2 overflow-auto p-3.5" aria-live="polite">
                {thread.messages.length === 0 && <p className="text-mute text-sm">{t('messages.no_messages')}</p>}
                {thread.messages.map((m) => {
                    const warnings = m.mine ? [] : warningsOf(m.body);
                    return (
                        <div key={m.id} className={cn('flex max-w-[88%] flex-col', m.mine ? 'items-end self-end' : 'items-start self-start')}>
                            <div
                                className={cn(
                                    'rounded-xl px-3 py-2 text-[15px] [overflow-wrap:anywhere] whitespace-pre-line',
                                    m.mine ? 'bg-pitch text-white' : 'bg-mint text-ink dark:bg-soft',
                                )}
                                dir="auto"
                            >
                                {(thread.show_authors || !m.author) && !(m.mine && thread.role !== 'guardian') && (
                                    <b className="block text-[13px]" dir={pageDir}>
                                        <bdi>{m.author ?? t('messages.deleted_user')}</bdi>
                                        {m.guardian_of !== null && (
                                            <span className="font-semibold opacity-80">
                                                {' · '}
                                                {t('messages.guardian_of', { name: `\u2068${m.guardian_of || t('messages.deleted_user')}\u2069` })}
                                            </span>
                                        )}
                                    </b>
                                )}
                                {m.invitation_date && <span className="mb-0.5 block text-[13px] font-semibold">{invitation(m.invitation_date)}</span>}
                                {m.booking && (
                                    <span className="mb-0.5 block text-[13px] font-semibold" dir="auto">
                                        {booking(m.booking)}
                                    </span>
                                )}
                                {m.file && <MessageFile file={m.file} mine={m.mine} />}
                                {m.body}
                                {m.at && <small className="mt-0.5 block text-[13px] opacity-70">{relativeTime(m.at, locale)}</small>}
                            </div>
                            {warnings.length > 0 && (
                                <div role="note" className="border-alert/40 bg-surface mt-1 rounded-lg border p-2 text-[13px]">
                                    <p className="text-alert flex items-center gap-1.5 font-semibold">
                                        <TriangleAlert className="size-4 flex-none" aria-hidden />
                                        {t('messages.warn.title')}
                                    </p>
                                    <ul className="ms-5 list-disc">
                                        {warnings.map((w) => (
                                            <li key={w}>{t(w)}</li>
                                        ))}
                                    </ul>
                                    <p className="text-mute mt-1">{t('messages.warn.advice')}</p>
                                </div>
                            )}
                        </div>
                    );
                })}
            </div>

            {thread.block ? (
                <p role="status" className="border-line text-mute border-t p-3 text-sm">
                    {t(thread.block === 'blocked' && thread.blocked_by_me ? 'messages.errors.blocked_by_me' : `messages.errors.${thread.block}`)}
                    {thread.block === 'own_guardian_required' && (
                        <>
                            {' '}
                            <Link href={`${pagePath('passport')}?guardian=1`} className="text-pitch-2 font-semibold underline">
                                {t('home.steps.link_guardian')}
                            </Link>
                        </>
                    )}
                </p>
            ) : (
                <form onSubmit={send} className="border-line flex flex-col gap-1 border-t p-3">
                    {chosen && (
                        <div className="border-line flex items-center gap-2 rounded-lg border p-2 text-sm">
                            {localPreview ? (
                                <img src={localPreview} alt="" className="size-11 flex-none rounded object-cover" />
                            ) : (
                                <FileText className="size-6 flex-none" aria-hidden />
                            )}
                            <span className="min-w-0 flex-1">
                                <span className="sr-only">{t('messages.attach.chosen')} </span>
                                <bdi className="block truncate font-semibold" dir="auto">
                                    {chosen.name}
                                </bdi>
                                <span className="text-mute block text-[13px]">{fileSize(chosen.size)}</span>
                            </span>
                            <button
                                type="button"
                                onClick={clearFile}
                                disabled={form.processing}
                                aria-label={t('messages.attach.remove', { name: chosen.name })}
                                className="hit-area grid size-11 flex-none place-items-center rounded-full"
                            >
                                <X className="size-5" aria-hidden />
                            </button>
                        </div>
                    )}
                    {/* The real limits (PHP's upload limit may be lower than 10 / 5 MB): the size errors point here. */}
                    {(chosen || fileError || errors.file) && attach && (
                        <p className="text-mute text-[13px]">
                            {t(attach.pdf ? 'messages.attach.rules' : 'messages.attach.rules_photos', {
                                photo_mb: attach.photoMb,
                                pdf_mb: attach.pdfMb,
                            })}
                        </p>
                    )}
                    <div className="flex gap-2">
                        {attach && (
                            <>
                                <button
                                    type="button"
                                    onClick={() => fileInput.current?.click()}
                                    disabled={form.processing}
                                    aria-label={t(attach.pdf ? 'messages.attach.button' : 'messages.attach.button_photo')}
                                    title={t(attach.pdf ? 'messages.attach.button' : 'messages.attach.button_photo')}
                                    aria-describedby={rulesId}
                                    className="border-line hover:bg-soft grid min-h-11 w-11 flex-none place-items-center rounded-[10px] border"
                                >
                                    <Paperclip className="size-5" aria-hidden />
                                </button>
                                <span id={rulesId} className="sr-only">
                                    {t(attach.pdf ? 'messages.attach.rules' : 'messages.attach.rules_photos', {
                                        photo_mb: attach.photoMb,
                                        pdf_mb: attach.pdfMb,
                                    })}
                                </span>
                                {/* Opened by the button above (keyboard and screen readers use the button). */}
                                <input
                                    ref={fileInput}
                                    type="file"
                                    accept={attach.accept}
                                    tabIndex={-1}
                                    aria-hidden
                                    onChange={(e) => chooseFile(e.target.files?.[0] ?? null)}
                                    className="sr-only"
                                />
                            </>
                        )}
                        <textarea
                            value={form.data.body}
                            onChange={(e) => form.setData('body', e.target.value)}
                            onKeyDown={(e) => {
                                if (e.key === 'Enter' && !e.shiftKey && !e.nativeEvent.isComposing) send(e);
                            }}
                            rows={1}
                            maxLength={options?.maxLength}
                            placeholder={
                                chosen
                                    ? t('messages.attach.caption')
                                    : thread.role === 'guardian' && thread.ward
                                      ? t('messages.guardian_placeholder', { name: thread.ward })
                                      : t('messages.placeholder')
                            }
                            aria-label={chosen ? t('messages.attach.caption_label') : t('messages.your_message')}
                            dir="auto"
                            className={cn(inputClass, 'min-h-11 min-w-0 flex-1 resize-y')}
                        />
                        <button type="submit" disabled={form.processing || (!form.data.body.trim() && !chosen)} className={btnPitch}>
                            {t('messages.send')}
                        </button>
                    </div>
                    {form.processing && chosen && (
                        <p role="status" className="text-mute text-[13px]">
                            {t('messages.attach.sending', { percent: percent(Math.round(form.progress?.percentage ?? 0)) })}
                        </p>
                    )}
                    <FieldError message={fileError ?? errors.file ?? errors.body ?? errors.message} />
                </form>
            )}

            <ReportDialog open={reporting} onClose={() => setReporting(false)} thread={thread} title={title} types={options?.reportTypes ?? []} />
        </>
    );
}

function ReportDialog({
    open,
    onClose,
    thread,
    title,
    types,
}: {
    open: boolean;
    onClose: () => void;
    thread: Thread;
    title: string;
    types: string[];
}) {
    const t = useT();
    const [sent, setSent] = useState(false);
    // B105: no reason preselected (a safety reason may hold a guardian's links, B102): Send stays off until one is chosen.
    const form = useForm({ type: '', description: '' });
    const errors = form.errors as Record<string, string | undefined>;

    const close = () => {
        onClose();
        setSent(false);
        form.reset();
    };
    const submit = (e: FormEvent) => {
        e.preventDefault();
        form.post(route('messages.report', thread.id), { preserveScroll: true, onSuccess: () => setSent(true) });
    };

    return (
        <Dialog.Root open={open} onOpenChange={(o) => !o && close()}>
            <Dialog.Portal>
                <Dialog.Overlay className="fixed inset-0 z-50 bg-[rgba(5,20,12,.6)]" />
                <Dialog.Content
                    aria-describedby={undefined}
                    className="bg-surface text-ink fixed top-1/2 left-1/2 z-50 max-h-[92vh] w-[min(560px,92vw)] -translate-x-1/2 -translate-y-1/2 overflow-y-auto rounded-2xl p-[22px] shadow-xl"
                >
                    <Dialog.Title className="text-[clamp(22px,2.6vw,28px)]">{t('messages.report.title')}</Dialog.Title>
                    <p className="text-mute mt-1 text-sm" dir="auto">
                        {title}
                    </p>
                    {sent ? (
                        <>
                            <p className="mt-4" role="status">
                                {t('messages.report.thanks')}
                            </p>
                            <div className="mt-5 flex justify-end">
                                <button type="button" onClick={close} className={btnPitch}>
                                    {t('opportunities.close')}
                                </button>
                            </div>
                        </>
                    ) : (
                        <form onSubmit={submit} noValidate>
                            <label className="mt-4 flex flex-col gap-1 text-sm font-semibold">
                                {t('opportunities.report.reason')}
                                <select value={form.data.type} onChange={(e) => form.setData('type', e.target.value)} className={inputClass} required>
                                    <option value="" disabled>
                                        {t('reports.choose_reason')}
                                    </option>
                                    {types.map((type) => (
                                        <option key={type} value={type}>
                                            {t(`report_types.${type}`)}
                                        </option>
                                    ))}
                                </select>
                                <FieldError message={errors.type} />
                            </label>
                            <label className="mt-3 flex flex-col gap-1 text-sm font-semibold">
                                {t('opportunities.report.details')}
                                <textarea
                                    value={form.data.description}
                                    onChange={(e) => form.setData('description', e.target.value)}
                                    rows={3}
                                    maxLength={1000}
                                    className={inputClass}
                                />
                                <FieldError message={errors.description} />
                            </label>
                            <p className="text-mute mt-2 text-sm">{t('messages.report.hint_files')}</p>
                            <div className="mt-5 flex flex-wrap justify-end gap-2.5">
                                <Dialog.Close type="button" className={btnGhost}>
                                    {t('opportunities.apply_dialog.cancel')}
                                </Dialog.Close>
                                <button type="submit" disabled={form.processing || !form.data.type} className={btnPitch}>
                                    {t('opportunities.report.send')}
                                </button>
                            </div>
                        </form>
                    )}
                </Dialog.Content>
            </Dialog.Portal>
        </Dialog.Root>
    );
}
