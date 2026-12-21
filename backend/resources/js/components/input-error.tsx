import { useT } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { HTMLAttributes } from 'react';

/**
 * A field's error. The server answers with translation keys (B103: sign-in, sign-up, Settings; other pages too),
 * shown in the visitor's language; a text that is not a key (already translated) is shown as it is.
 */
export default function InputError({ message, className = '', ...props }: HTMLAttributes<HTMLParagraphElement> & { message?: string }) {
    const t = useT();
    return message ? (
        <p {...props} className={cn('text-sm text-red-600 dark:text-red-400', className)}>
            {t(message)}
        </p>
    ) : null;
}
