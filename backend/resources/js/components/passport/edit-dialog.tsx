import { btnGhost, btnSun } from '@/components/opportunities/offer-card';
import { useLocale, useT } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { useForm } from '@inertiajs/react';
import * as Dialog from '@radix-ui/react-dialog';
import { FormEvent, ReactNode, useEffect, useRef, useState } from 'react';
import { CountryOptions, FieldError, ageFrom, inputClass, useLanguageName, yearsAgo } from './fields';
import type { CoachPassport, PassportOptions, PlayerPassport } from './types';

const title = 'font-display text-[28px] leading-tight font-extrabold';
const fieldLabel = 'flex flex-col gap-1 text-sm font-semibold';

function Shell({ open, onClose, children }: { open: boolean; onClose: () => void; children: ReactNode }) {
    return (
        <Dialog.Root open={open} onOpenChange={(o) => !o && onClose()}>
            <Dialog.Portal>
                <Dialog.Overlay className="fixed inset-0 z-50 bg-[rgba(5,20,12,.6)]" />
                <Dialog.Content
                    aria-describedby={undefined}
                    className="bg-surface text-ink fixed top-1/2 left-1/2 z-50 max-h-[92vh] w-[min(520px,94vw)] -translate-x-1/2 -translate-y-1/2 overflow-y-auto rounded-2xl p-[22px] shadow-xl"
                >
                    {children}
                </Dialog.Content>
            </Dialog.Portal>
        </Dialog.Root>
    );
}

function Buttons({ processing }: { processing: boolean }) {
    const t = useT();
    return (
        <div className="mt-5 flex flex-wrap justify-end gap-2.5">
            <Dialog.Close type="button" className={btnGhost}>
                {t('passport.edit.cancel')}
            </Dialog.Close>
            <button type="submit" disabled={processing} className={btnSun}>
                {t('passport.edit.save')}
            </button>
        </div>
    );
}

/** Same as User::ADULT_AGE on the server. */
const ADULT_AGE = 18;

/**
 * B33: a date of birth that makes the account under 18 can't be changed back by the user afterwards
 * (server rule, passport.errors.minor_locked). Ask first when an adult (or an account without a date yet)
 * saves such a date. Returns the age to show, or null when no confirm step is needed.
 */
function minorConfirmAge(profile: { date_of_birth: string | null; is_minor: boolean } | null, dob: string): number | null {
    const age = ageFrom(dob);
    if (age === null || age >= ADULT_AGE || profile?.is_minor || profile?.date_of_birth === dob) return null;
    return age;
}

/** Confirm step shown in place of the Save/Cancel buttons (the form's submit saves for real). */
function MinorConfirm({ age, processing, onBack }: { age: number; processing: boolean; onBack: () => void }) {
    const t = useT();
    const { number } = useLocale();
    const box = useRef<HTMLDivElement>(null);
    useEffect(() => {
        box.current?.scrollIntoView({ block: 'nearest' });
        box.current?.focus();
    }, []);
    return (
        <div ref={box} tabIndex={-1} role="alert" className="border-sun bg-sun/15 mt-5 rounded-xl border-2 p-4 outline-none">
            <h3 className="font-sans text-base font-bold">{t('passport.confirm_minor.title')}</h3>
            <p className="mt-1 text-sm">{t('passport.confirm_minor.text', { age: number(age) })}</p>
            <div className="mt-3 flex flex-wrap justify-end gap-2.5">
                <button type="button" onClick={onBack} className={btnGhost}>
                    {t('passport.confirm_minor.back')}
                </button>
                <button type="submit" disabled={processing} className={btnSun}>
                    {t('passport.confirm_minor.ok')}
                </button>
            </div>
        </div>
    );
}

/** Date of birth with the age worked out from it (age is never typed). */
function BirthDate({
    value,
    onChange,
    error,
    options,
    minor,
}: {
    value: string;
    onChange: (v: string) => void;
    error?: string;
    options: PassportOptions;
    minor: boolean;
}) {
    const t = useT();
    const { number } = useLocale();
    const age = ageFrom(value);
    return (
        <label className={fieldLabel}>
            {t('passport.edit.date_of_birth')}
            <input
                type="date"
                value={value}
                onChange={(e) => onChange(e.target.value)}
                min={yearsAgo(options.maxAge)}
                max={yearsAgo(options.minAge)}
                className={inputClass}
            />
            <span className="text-mute text-[13px] font-normal" aria-live="polite">
                {age !== null ? t('passport.edit.age_is', { age: number(age) }) : t('passport.edit.dob_why')}
            </span>
            {minor && <span className="text-mute text-[13px] font-normal">{t('passport.edit.minor_note')}</span>}
            <FieldError message={error} />
        </label>
    );
}

type PlayerForm = {
    name: string;
    position: string;
    strong_foot: string;
    date_of_birth: string;
    height_cm: string;
    residence_country: string;
    current_club: string;
    bio: string;
    video_url: string;
    sex: string;
    in_talent_search: boolean;
};

/** Edit my passport (editmypassport_popup1/2.png): one scrolling form, saved with PUT route('passport.update'). */
export function PlayerEditDialog({
    open,
    onClose,
    profile,
    fallbackName,
    options,
}: {
    open: boolean;
    onClose: () => void;
    profile: PlayerPassport | null;
    fallbackName: string;
    options: PassportOptions;
}) {
    return (
        <Shell open={open} onClose={onClose}>
            {open && <PlayerFormBody profile={profile} fallbackName={fallbackName} options={options} onClose={onClose} />}
        </Shell>
    );
}

function PlayerFormBody({
    profile,
    fallbackName,
    options,
    onClose,
}: {
    profile: PlayerPassport | null;
    fallbackName: string;
    options: PassportOptions;
    onClose: () => void;
}) {
    const t = useT();
    const label = useLabels();
    const form = useForm<PlayerForm>({
        name: profile?.name ?? fallbackName,
        position: profile?.position ?? '',
        strong_foot: profile?.strong_foot ?? '',
        date_of_birth: profile?.date_of_birth ?? '',
        height_cm: profile?.height_cm ? String(profile.height_cm) : '',
        residence_country: profile?.residence_country ?? '',
        current_club: profile?.current_club ?? '',
        bio: profile?.bio ?? '',
        video_url: profile?.video_url ?? '',
        sex: profile?.sex ?? '',
        in_talent_search: profile?.in_talent_search ?? true,
    });
    const errors = form.errors as Record<string, string | undefined>;

    const [confirmAge, setConfirmAge] = useState<number | null>(null);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const age = minorConfirmAge(profile, form.data.date_of_birth);
        if (age !== null && confirmAge === null) {
            setConfirmAge(age);
            return;
        }
        form.put(route('passport.update'), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: onClose,
            onFinish: () => setConfirmAge(null),
        });
    };

    return (
        <form onSubmit={submit} noValidate>
            <Dialog.Title className={title}>{t('passport.edit.title')}</Dialog.Title>
            <div className="mt-4 grid gap-3 sm:grid-cols-2">
                <label className={`${fieldLabel} sm:col-span-2`}>
                    {t('passport.edit.name')}
                    <input
                        value={form.data.name}
                        onChange={(e) => form.setData('name', e.target.value)}
                        maxLength={100}
                        required
                        className={inputClass}
                    />
                    <FieldError message={errors.name} />
                </label>
                <label className={fieldLabel}>
                    {t('passport.edit.position')}
                    <select value={form.data.position} onChange={(e) => form.setData('position', e.target.value)} className={inputClass}>
                        <option value="">{t('passport.edit.choose')}</option>
                        {options.positions.map((p) => (
                            <option key={p} value={p}>
                                {label.position(p)}
                            </option>
                        ))}
                    </select>
                    <FieldError message={errors.position} />
                </label>
                <label className={fieldLabel}>
                    {t('passport.edit.strong_foot')}
                    <select value={form.data.strong_foot} onChange={(e) => form.setData('strong_foot', e.target.value)} className={inputClass}>
                        <option value="">{t('passport.edit.choose')}</option>
                        {options.feet.map((f) => (
                            <option key={f} value={f}>
                                {label.foot(f)}
                            </option>
                        ))}
                    </select>
                    <FieldError message={errors.strong_foot} />
                </label>
                <label className={fieldLabel}>
                    {t('talent.filters.sex')}
                    <select value={form.data.sex} onChange={(e) => form.setData('sex', e.target.value)} className={inputClass}>
                        <option value="">{t('passport.edit.choose')}</option>
                        {(options.sexes ?? []).map((s) => (
                            <option key={s} value={s}>
                                {t(`player_sexes.${s}`)}
                            </option>
                        ))}
                    </select>
                    <FieldError message={errors.sex} />
                </label>
                <BirthDate
                    value={form.data.date_of_birth}
                    onChange={(v) => {
                        form.setData('date_of_birth', v);
                        setConfirmAge(null);
                    }}
                    error={errors.date_of_birth}
                    options={options}
                    minor={!!profile?.is_minor}
                />
                <label className={fieldLabel}>
                    {t('passport.edit.height')}
                    <input
                        type="number"
                        inputMode="numeric"
                        min={120}
                        max={230}
                        value={form.data.height_cm}
                        onChange={(e) => form.setData('height_cm', e.target.value)}
                        className={inputClass}
                    />
                    <FieldError message={errors.height_cm} />
                </label>
                <label className={`${fieldLabel} sm:col-span-2`}>
                    {t('passport.edit.residence')}
                    <select
                        value={form.data.residence_country}
                        onChange={(e) => form.setData('residence_country', e.target.value)}
                        className={inputClass}
                    >
                        <option value="">{t('passport.edit.choose')}</option>
                        <CountryOptions options={options} />
                    </select>
                    <FieldError message={errors.residence_country} />
                </label>
                <label className={`${fieldLabel} sm:col-span-2`}>
                    {t('passport.edit.current_club')}
                    <input
                        value={form.data.current_club}
                        onChange={(e) => form.setData('current_club', e.target.value)}
                        maxLength={120}
                        className={inputClass}
                    />
                    <FieldError message={errors.current_club} />
                </label>
                <label className={`${fieldLabel} sm:col-span-2`}>
                    {t('passport.edit.bio')}
                    <textarea
                        value={form.data.bio}
                        onChange={(e) => form.setData('bio', e.target.value)}
                        rows={4}
                        maxLength={600}
                        placeholder={t('passport.edit.bio_placeholder')}
                        className={inputClass}
                    />
                    <FieldError message={errors.bio} />
                </label>
                <label className={`${fieldLabel} sm:col-span-2`}>
                    {t('passport.edit.video_url')}
                    <input
                        type="url"
                        inputMode="url"
                        dir="ltr"
                        value={form.data.video_url}
                        onChange={(e) => form.setData('video_url', e.target.value)}
                        maxLength={500}
                        placeholder="https://"
                        className={inputClass}
                    />
                    <span className="text-mute text-[13px] font-normal">{t('passport.edit.video_url_note')}</span>
                    <FieldError message={errors.video_url} />
                </label>
                {/* Network › For clubs: found by verified clubs (never without a date of birth, under-18s only with a
                    consenting guardian (Q18), whatever this says). */}
                <label className="flex min-h-11 items-center gap-3 text-[15px] sm:col-span-2">
                    <input
                        type="checkbox"
                        className="size-5"
                        checked={form.data.in_talent_search}
                        onChange={(e) => form.setData('in_talent_search', e.target.checked)}
                    />
                    {t('talent.mine.checkbox')}
                </label>
                {form.data.in_talent_search && !profile?.has_guardian && (ageFrom(form.data.date_of_birth) ?? ADULT_AGE) < ADULT_AGE && (
                    <p className="text-mute -mt-2 text-[13px] sm:col-span-2">{t('talent.mine.needs_guardian')}</p>
                )}
                <FieldError message={errors.in_talent_search} />
            </div>
            {confirmAge !== null ? (
                <MinorConfirm age={confirmAge} processing={form.processing} onBack={() => setConfirmAge(null)} />
            ) : (
                <Buttons processing={form.processing} />
            )}
        </form>
    );
}

type CoachForm = {
    name: string;
    speciality: string;
    declared_licence: string;
    languages: string[];
    availability: string;
    availability_status: string;
    listed: boolean;
    womens_football: boolean;
    date_of_birth: string;
    origin_country: string;
    residence_country: string;
    current_club: string;
    bio: string;
};

/** Coach version of the popup: the licence is declared here and checked by Contactfoot (never by the coach). */
export function CoachEditDialog({
    open,
    onClose,
    profile,
    fallbackName,
    options,
}: {
    open: boolean;
    onClose: () => void;
    profile: CoachPassport | null;
    fallbackName: string;
    options: PassportOptions;
}) {
    return (
        <Shell open={open} onClose={onClose}>
            {open && <CoachFormBody profile={profile} fallbackName={fallbackName} options={options} onClose={onClose} />}
        </Shell>
    );
}

function CoachFormBody({
    profile,
    fallbackName,
    options,
    onClose,
}: {
    profile: CoachPassport | null;
    fallbackName: string;
    options: PassportOptions;
    onClose: () => void;
}) {
    const t = useT();
    const label = useLabels();
    const languageName = useLanguageName();
    const form = useForm<CoachForm>({
        name: profile?.name ?? fallbackName,
        speciality: profile?.speciality ?? '',
        declared_licence: profile?.declared_licence ?? '',
        languages: profile?.languages ?? [],
        availability: profile?.availability ?? '',
        availability_status: profile?.availability_status ?? '',
        listed: profile?.listed ?? false,
        womens_football: profile?.womens_football ?? false,
        date_of_birth: profile?.date_of_birth ?? '',
        origin_country: profile?.origin_country ?? '',
        residence_country: profile?.residence_country ?? '',
        current_club: profile?.current_club ?? '',
        bio: profile?.bio ?? '',
    });
    const errors = form.errors as Record<string, string | undefined>;
    const languagesError = errors.languages ?? Object.entries(errors).find(([k]) => k.startsWith('languages.'))?.[1];

    const [confirmAge, setConfirmAge] = useState<number | null>(null);

    const submit = (e: FormEvent) => {
        e.preventDefault();
        const age = minorConfirmAge(profile, form.data.date_of_birth);
        if (age !== null && confirmAge === null) {
            setConfirmAge(age);
            return;
        }
        form.put(route('passport.update'), {
            preserveScroll: true,
            preserveState: true,
            onSuccess: onClose,
            onFinish: () => setConfirmAge(null),
        });
    };
    const toggleLanguage = (code: string, on: boolean) =>
        form.setData('languages', on ? [...form.data.languages, code] : form.data.languages.filter((l) => l !== code));

    return (
        <form onSubmit={submit} noValidate>
            <Dialog.Title className={title}>{t('passport.edit.title')}</Dialog.Title>
            <div className="mt-4 grid gap-3 sm:grid-cols-2">
                <label className={`${fieldLabel} sm:col-span-2`}>
                    {t('passport.edit.name')}
                    <input
                        value={form.data.name}
                        onChange={(e) => form.setData('name', e.target.value)}
                        maxLength={100}
                        required
                        className={inputClass}
                    />
                    <FieldError message={errors.name} />
                </label>
                <label className={fieldLabel}>
                    {t('passport.edit.speciality')}
                    <select value={form.data.speciality} onChange={(e) => form.setData('speciality', e.target.value)} className={inputClass}>
                        <option value="">{t('passport.edit.choose')}</option>
                        {options.positions.map((p) => (
                            <option key={p} value={p}>
                                {label.position(p)}
                            </option>
                        ))}
                    </select>
                    <FieldError message={errors.speciality} />
                </label>
                <label className={fieldLabel}>
                    {t('passport.edit.licence')}
                    <input
                        value={form.data.declared_licence}
                        onChange={(e) => form.setData('declared_licence', e.target.value)}
                        maxLength={60}
                        placeholder={t('passport.edit.licence_placeholder')}
                        className={inputClass}
                    />
                    <FieldError message={errors.declared_licence} />
                </label>
                <p className="text-mute text-[13px] sm:col-span-2">{t('passport.edit.licence_note')}</p>
                {/* Football › Women's football: declared by the coach, shown on Network › Coaches and the women's football page. */}
                <label className="flex min-h-11 items-center gap-3 text-[15px] sm:col-span-2">
                    <input
                        type="checkbox"
                        className="size-5"
                        checked={form.data.womens_football}
                        onChange={(e) => form.setData('womens_football', e.target.checked)}
                    />
                    {t('passport.edit.womens_football')}
                </label>
                <FieldError message={errors.womens_football} />
                <fieldset className="sm:col-span-2">
                    <legend className="text-sm font-semibold">{t('passport.edit.languages')}</legend>
                    <div className="mt-1 flex flex-wrap gap-x-4 gap-y-1">
                        {options.languages.map((code) => (
                            <label key={code} className="flex min-h-11 items-center gap-2 text-sm">
                                <input
                                    type="checkbox"
                                    className="size-5"
                                    checked={form.data.languages.includes(code)}
                                    onChange={(e) => toggleLanguage(code, e.target.checked)}
                                />
                                {languageName(code)}
                            </label>
                        ))}
                    </div>
                    <FieldError message={languagesError} />
                </fieldset>
                <label className={fieldLabel}>
                    {t('passport.edit.availability_status')}
                    <select
                        value={form.data.availability_status}
                        onChange={(e) => form.setData('availability_status', e.target.value)}
                        className={inputClass}
                    >
                        <option value="">{t('passport.edit.availability_status_none')}</option>
                        {(options.coachAvailability ?? []).map((code) => (
                            <option key={code} value={code}>
                                {t(`coach_availability.${code}`)}
                            </option>
                        ))}
                    </select>
                    <FieldError message={errors.availability_status} />
                </label>
                <label className={fieldLabel}>
                    {t('passport.edit.availability')}
                    <input
                        value={form.data.availability}
                        onChange={(e) => form.setData('availability', e.target.value)}
                        maxLength={120}
                        placeholder={t('passport.edit.availability_placeholder')}
                        className={inputClass}
                    />
                    <FieldError message={errors.availability} />
                </label>
                <BirthDate
                    value={form.data.date_of_birth}
                    onChange={(v) => {
                        form.setData('date_of_birth', v);
                        setConfirmAge(null);
                    }}
                    error={errors.date_of_birth}
                    options={options}
                    minor={!!profile?.is_minor}
                />
                <label className={fieldLabel}>
                    {t('passport.edit.origin')}
                    <select value={form.data.origin_country} onChange={(e) => form.setData('origin_country', e.target.value)} className={inputClass}>
                        <option value="">{t('passport.edit.choose')}</option>
                        <CountryOptions options={options} />
                    </select>
                    <FieldError message={errors.origin_country} />
                </label>
                <label className={`${fieldLabel} sm:col-span-2`}>
                    {t('passport.edit.residence')}
                    <select
                        value={form.data.residence_country}
                        onChange={(e) => form.setData('residence_country', e.target.value)}
                        className={inputClass}
                    >
                        <option value="">{t('passport.edit.choose')}</option>
                        <CountryOptions options={options} />
                    </select>
                    <FieldError message={errors.residence_country} />
                </label>
                <label className={`${fieldLabel} sm:col-span-2`}>
                    {t('passport.edit.current_club')}
                    <input
                        value={form.data.current_club}
                        onChange={(e) => form.setData('current_club', e.target.value)}
                        maxLength={120}
                        className={inputClass}
                    />
                    <FieldError message={errors.current_club} />
                </label>
                <label className={`${fieldLabel} sm:col-span-2`}>
                    {t('passport.edit.bio')}
                    <textarea
                        value={form.data.bio}
                        onChange={(e) => form.setData('bio', e.target.value)}
                        rows={4}
                        maxLength={600}
                        placeholder={t('passport.edit.bio_placeholder_coach')}
                        className={inputClass}
                    />
                    <FieldError message={errors.bio} />
                </label>
                {/* Network › Coaches: never for under-18s (the server refuses it too). */}
                {profile?.is_minor ? (
                    <p className="text-mute text-[13px] sm:col-span-2">{t('coaches.mine.minor')}</p>
                ) : (
                    <label className="flex min-h-11 items-center gap-3 text-[15px] sm:col-span-2">
                        <input
                            type="checkbox"
                            className="size-5"
                            checked={form.data.listed}
                            onChange={(e) => form.setData('listed', e.target.checked)}
                        />
                        {t('passport.edit.listed')}
                    </label>
                )}
                <FieldError message={errors.listed} />
            </div>
            {confirmAge !== null ? (
                <MinorConfirm age={confirmAge} processing={form.processing} onBack={() => setConfirmAge(null)} />
            ) : (
                <Buttons processing={form.processing} />
            )}
        </form>
    );
}
