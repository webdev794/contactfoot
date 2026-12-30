import InputError from '@/components/input-error';
import { useLocale } from '@/lib/i18n';
import { useLabels } from '@/lib/labels';
import { useMemo } from 'react';
import type { PassportOptions } from './types';

export const inputClass = 'min-h-11 w-full rounded-[10px] border border-line bg-surface px-3 py-2.5 text-base font-normal text-ink';

/** Age in full years from a Y-m-d date of birth (same rule as Carbon's ->age on the server). */
export function ageFrom(dob: string | null | undefined, today: Date = new Date()): number | null {
    const m = dob?.match(/^(\d{4})-(\d{2})-(\d{2})$/);
    if (!m) return null;
    const [y, mo, d] = [Number(m[1]), Number(m[2]), Number(m[3])];
    let age = today.getFullYear() - y;
    if (today.getMonth() + 1 < mo || (today.getMonth() + 1 === mo && today.getDate() < d)) age--;
    return age >= 0 ? age : null;
}

/** Y-m-d of today minus `years` (bounds of the date of birth field). */
export function yearsAgo(years: number, today: Date = new Date()): string {
    const d = new Date(today.getFullYear() - years, today.getMonth(), today.getDate());
    const pad = (n: number) => String(n).padStart(2, '0');
    return `${d.getFullYear()}-${pad(d.getMonth() + 1)}-${pad(d.getDate())}`;
}

/** Language name in the page language ("fr" -> "French" / "Français"...). */
export function useLanguageName() {
    const { intl } = useLocale();
    return useMemo(() => {
        let names: Intl.DisplayNames | null = null;
        try {
            names = new Intl.DisplayNames([intl], { type: 'language' });
        } catch {
            names = null;
        }
        return (code: string) => {
            try {
                return names?.of(code) ?? code;
            } catch {
                return code;
            }
        };
    }, [intl]);
}

/** <option>s of every country, grouped by continent (Africa first), names in the page language. */
export function CountryOptions({ options }: { options: Pick<PassportOptions, 'countries' | 'continents'> }) {
    const label = useLabels();
    const { intl } = useLocale();
    const groups = useMemo(() => {
        const collator = new Intl.Collator(intl);
        const order = ['africa', ...options.continents.filter((c) => c !== 'africa')];
        return order
            .map((continent) => ({
                continent,
                countries: options.countries
                    .filter((c) => c.continent === continent)
                    .map((c) => ({ code: c.code, name: label.country(c.code) }))
                    .sort((a, b) => collator.compare(a.name, b.name)),
            }))
            .filter((g) => g.countries.length > 0);
    }, [options, label, intl]);

    return (
        <>
            {groups.map((g) => (
                <optgroup key={g.continent} label={label.continent(g.continent)}>
                    {g.countries.map((c) => (
                        <option key={c.code} value={c.code}>
                            {c.name}
                        </option>
                    ))}
                </optgroup>
            ))}
        </>
    );
}

/** Server errors are translation keys (passport.errors.*). B305: drawn by InputError, so the field before it gets aria-invalid and aria-describedby like every other form. */
export function FieldError({ message }: { message?: string }) {
    return <InputError message={message} role="alert" className="font-normal" />;
}
