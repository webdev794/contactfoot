import type { CoachCareerData } from '@/components/career/coach-career';
import { btnGhost, btnPitch } from '@/components/opportunities/offer-card';
import { FieldError, inputClass } from '@/components/passport/fields';
import { NewTabLink } from '@/components/site/new-tab-link';
import { useScrollIntoView } from '@/hooks/use-scroll-into-view';
import { useLocale, useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { router, useForm, usePage } from '@inertiajs/react';
import { FormEvent, useRef, useState } from 'react';

/** CoachDiploma::ownerData: the coach's own diploma (never the stored path). */
export interface CoachOwnDiploma {
    id: number;
    title: string;
    issuer: string;
    year: number;
    has_document: boolean;
    document_name: string | null;
    status: 'declared' | 'verified' | 'refused';
    requested: boolean;
    refusal_reason: string | null;
    decided_on: string | null;
}

const panel = 'rounded-[14px] border border-line bg-surface p-[18px]';
const tag = 'inline-flex items-center rounded-full bg-mint px-2.5 py-0.5 text-[13px] font-semibold text-pitch';
// Accessibility part 2: 44 px tall on phones (the document link too: `hit-area`).
const link = 'hit-area text-pitch-2 dark:text-sun min-h-11 px-1 text-sm font-semibold underline underline-offset-2 disabled:opacity-60';
const fieldLabel = 'flex flex-col gap-1 text-sm font-semibold';

/**
 * My career for coaches › "Diplomas and licences" (decisions.md 2026-12-30): the coach adds diplomas beyond the main
 * licence (title, issuer, year, an optional PDF / JPG / PNG document kept private), asks for a check and reads the team's
 * decision. Only verified diplomas reach the public Coach CV, never the document.
 */
export function CoachDiplomas({ data }: { data: CoachCareerData }) {
    const t = useT();
    const [editing, setEditing] = useState<CoachOwnDiploma | null>(null);
    const full = data.diplomas.length >= data.options.maxDiplomas;
    // A document gone from the server when opened (CoachDiplomasController::open sends the coach back here). Only that
    // key: the form's own "document" errors already show under its file field.
    const docError = (usePage().props.errors as Record<string, string> | undefined)?.document;
    const missing = docError === 'diplomas.errors.missing';
    const alertRef = useRef<HTMLParagraphElement>(null);
    // B314: kept in view also on a first page load (the "Open the document" link opens a new tab).
    useScrollIntoView(alertRef, missing);

    return (
        <section className={cn(panel, 'mt-4')} aria-labelledby="coach-diplomas-title">
            <h2 id="coach-diplomas-title" className="text-[24px]">
                {t('diplomas.title')}
            </h2>
            <p className="text-mute mt-1 max-w-[80ch] text-sm">{t('diplomas.intro')}</p>
            {missing && (
                <p ref={alertRef} role="alert" className="bg-alert/10 text-alert mt-2 rounded-[10px] px-3 py-2.5 text-[15px] font-semibold">
                    {t('diplomas.errors.missing')}
                </p>
            )}
            <div className="mt-3 grid grid-cols-1 gap-4 lg:grid-cols-[minmax(0,1fr)_minmax(0,390px)]">
                <div className="min-w-0">
                    {data.diplomas.length === 0 ? (
                        <p className="text-mute">{t('diplomas.empty')}</p>
                    ) : (
                        <ul>
                            {data.diplomas.map((d) => (
                                <DiplomaRow key={d.id} diploma={d} editing={editing?.id === d.id} onEdit={() => setEditing(d)} />
                            ))}
                        </ul>
                    )}
                </div>
                <div className="min-w-0">
                    {!editing && full ? (
                        <p className="text-mute text-sm">{t('diplomas.full')}</p>
                    ) : (
                        <DiplomaForm key={editing?.id ?? 'new'} diploma={editing} data={data} onDone={() => setEditing(null)} />
                    )}
                </div>
            </div>
        </section>
    );
}

function DiplomaRow({ diploma: d, editing, onEdit }: { diploma: CoachOwnDiploma; editing: boolean; onEdit: () => void }) {
    const t = useT();
    const [busy, setBusy] = useState(false);
    const opts = { preserveScroll: true, preserveState: true, onFinish: () => setBusy(false) };
    const remove = () => {
        if (!window.confirm(t('diplomas.delete_confirm'))) return;
        setBusy(true);
        router.delete(route('career.diplomas.destroy', d.id), opts);
    };
    const ask = () => {
        setBusy(true);
        router.post(route('career.diplomas.check', d.id), {}, opts);
    };

    return (
        <li className={cn('border-line border-b py-3 last:border-b-0', editing && 'bg-mint/40 -mx-2 rounded-lg px-2')}>
            <p className="flex flex-wrap items-center gap-1.5">
                <b className="me-1 min-w-0 [overflow-wrap:anywhere]" dir="auto">
                    {d.title}
                </b>
                <span className={cn(tag, d.status === 'verified' && 'bg-sun text-[#2b2000]', d.status === 'refused' && 'bg-alert text-white')}>
                    {t(`diplomas.status.${d.status}`)}
                </span>
                {d.requested && <span className={tag}>{t('diplomas.requested')}</span>}
            </p>
            <p className="text-mute mt-1 text-sm [overflow-wrap:anywhere]">
                <bdi>{d.issuer}</bdi> · <span dir="ltr">{d.year}</span>
            </p>
            {d.status === 'refused' && d.refusal_reason && (
                <p className="text-alert mt-1 text-sm [overflow-wrap:anywhere]">
                    {t('diplomas.refused_reason', { reason: `\u2068${d.refusal_reason}\u2069` })}
                </p>
            )}
            <p className="mt-1 flex flex-wrap gap-x-3">
                {d.has_document && (
                    <NewTabLink
                        href={route('career.diplomas.document', d.id)}
                        newTabLabel={t('compare_offers.new_tab')}
                        className={cn(link, 'inline-flex items-center')}
                    >
                        {t('diplomas.open_document')}
                    </NewTabLink>
                )}
                <button type="button" onClick={onEdit} disabled={busy} className={link}>
                    {t('diplomas.edit')}
                </button>
                {d.status === 'declared' && !d.requested && (
                    <button type="button" onClick={ask} disabled={busy} className={link}>
                        {t('career.request_check')}
                    </button>
                )}
                <button type="button" onClick={remove} disabled={busy} className={link}>
                    {t('diplomas.delete')}
                </button>
            </p>
        </li>
    );
}

type DiplomaFormData = { title: string; issuer: string; year: string; document: File | null; remove_document: boolean };

/** Add a diploma, or edit the one chosen in the list (same form; the key resets it). */
function DiplomaForm({ diploma, data, onDone }: { diploma: CoachOwnDiploma | null; data: CoachCareerData; onDone: () => void }) {
    const t = useT();
    const { number } = useLocale();
    const { options } = data;
    const file = useRef<HTMLInputElement>(null);
    const form = useForm<DiplomaFormData>({
        title: diploma?.title ?? '',
        issuer: diploma?.issuer ?? '',
        year: diploma ? String(diploma.year) : '',
        document: null,
        remove_document: false,
    });
    const errors = form.errors as Record<string, string | undefined>;

    const submit = (ev: FormEvent) => {
        ev.preventDefault();
        const opts = {
            preserveScroll: true,
            preserveState: true,
            forceFormData: true,
            onSuccess: () => {
                if (file.current) file.current.value = '';
                if (diploma) onDone();
                else form.reset();
            },
        };
        if (diploma) form.post(route('career.diplomas.update', diploma.id), opts);
        else form.post(route('career.diplomas.store'), opts);
    };

    return (
        <form onSubmit={submit} noValidate className="flex flex-col gap-3">
            <h3 className="text-[20px]">{diploma ? t('diplomas.edit_title') : t('diplomas.add')}</h3>
            {diploma && diploma.status !== 'declared' && <p className="text-mute text-sm">{t('diplomas.edit_warning')}</p>}
            <label className={fieldLabel}>
                {t('diplomas.field.title')}
                <input
                    value={form.data.title}
                    onChange={(e) => form.setData('title', e.target.value)}
                    maxLength={options.maxDiplomaText}
                    placeholder={t('diplomas.field.title_placeholder')}
                    required
                    dir="auto"
                    className={inputClass}
                />
                <FieldError message={errors.title} />
            </label>
            <label className={fieldLabel}>
                {t('diplomas.field.issuer')}
                <input
                    value={form.data.issuer}
                    onChange={(e) => form.setData('issuer', e.target.value)}
                    maxLength={options.maxDiplomaText}
                    placeholder={t('diplomas.field.issuer_placeholder')}
                    required
                    dir="auto"
                    className={inputClass}
                />
                <FieldError message={errors.issuer} />
            </label>
            <label className={fieldLabel}>
                {t('diplomas.field.year')}
                <input
                    type="number"
                    inputMode="numeric"
                    min={options.minYear}
                    max={options.maxYear}
                    value={form.data.year}
                    onChange={(e) => form.setData('year', e.target.value)}
                    required
                    className={cn(inputClass, 'max-w-40')}
                />
                <FieldError message={errors.year} />
            </label>
            <label className={fieldLabel}>
                {t('diplomas.field.document', { mb: number(Math.round(options.maxDocumentKb / 1024)) })}
                <input
                    ref={file}
                    type="file"
                    accept="application/pdf,image/jpeg,image/png,.pdf,.jpg,.jpeg,.png"
                    onChange={(e) => form.setData('document', e.target.files?.[0] ?? null)}
                    className="file:border-line min-w-0 text-sm font-normal file:me-3 file:min-h-10 file:rounded-[10px] file:border file:bg-transparent file:px-3"
                />
                <FieldError message={errors.document} />
            </label>
            {diploma?.has_document && (
                <div className="text-sm">
                    <p className="[overflow-wrap:anywhere]">
                        {t('diplomas.document_current', { name: `\u2068${diploma.document_name ?? ''}\u2069` })}
                    </p>
                    <p className="text-mute">{t('diplomas.replace_hint')}</p>
                    <label className="mt-1 flex min-h-10 items-center gap-2">
                        <input
                            type="checkbox"
                            className="size-4"
                            checked={form.data.remove_document}
                            onChange={(e) => form.setData('remove_document', e.target.checked)}
                        />
                        {t('diplomas.remove_document')}
                    </label>
                </div>
            )}
            <div className="flex flex-wrap gap-2">
                <button type="submit" disabled={form.processing} className={btnPitch}>
                    {diploma ? t('diplomas.save') : t('diplomas.add')}
                </button>
                {diploma && (
                    <button type="button" onClick={onDone} className={btnGhost}>
                        {t('diplomas.cancel')}
                    </button>
                )}
            </div>
        </form>
    );
}
