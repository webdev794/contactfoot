import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/react';
import { ComponentProps } from 'react';

type LinkProps = ComponentProps<typeof Link>;

/** A standalone link (not inside a sentence): `hit-area` gives it the 44 px tap area on phones (app.css, accessibility pass). */
export default function TextLink({ className = '', children, ...props }: LinkProps) {
    return (
        <Link className={cn('hit-area text-pitch-2 dark:text-sun font-semibold underline underline-offset-4', className)} {...props}>
            {children}
        </Link>
    );
}
