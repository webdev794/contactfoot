import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { HTMLAttributes, useEffect, useId, useRef } from 'react';

const FIELDS = 'input:not([type=hidden]), select, textarea, [role=checkbox], [role=combobox], [role=radiogroup]';

/** The field an error belongs to: the last field before it in the same block (label + field + error). */
function fieldForError(error: HTMLElement): HTMLElement | null {
    const fields = Array.from(error.parentElement?.querySelectorAll<HTMLElement>(FIELDS) ?? []);
    const before = fields.filter((f) => f.compareDocumentPosition(error) & Node.DOCUMENT_POSITION_FOLLOWING);
    return before[before.length - 1] ?? null;
}

/**
 * A field's error. The server answers with translation keys (B103: sign-in, sign-up, Settings; other pages too),
 * shown in the visitor's language; a text that is not a key (already translated) is shown as it is.
 * Accessibility pass (decisions.md 2026-12-30): the field before it gets aria-invalid and aria-describedby pointing at
 * the error, so a screen reader reads the error with the field; both are taken off when the error goes.
 */
export default function InputError({ message, className = '', id, ...props }: HTMLAttributes<HTMLParagraphElement> & { message?: string }) {
    const t = useT();
    const ref = useRef<HTMLParagraphElement>(null);
    const ownId = useId();
    const errorId = id ?? `error-${ownId.replace(/:/g, '')}`;

    useEffect(() => {
        const error = ref.current;
        const field = error ? fieldForError(error) : null;
        if (!message || !field) return;
        const before = field.getAttribute('aria-describedby');
        field.setAttribute('aria-invalid', 'true');
        field.setAttribute('aria-describedby', [before, errorId].filter(Boolean).join(' '));
        return () => {
            field.removeAttribute('aria-invalid');
            if (before) field.setAttribute('aria-describedby', before);
            else field.removeAttribute('aria-describedby');
        };
    }, [message, errorId]);

    return message ? (
        <p {...props} ref={ref} id={errorId} className={cn('text-alert text-sm', className)}>
            {t(message)}
        </p>
    ) : null;
}
