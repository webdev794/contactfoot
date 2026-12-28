import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/react';
import { ComponentProps } from 'react';

type LinkProps = ComponentProps<typeof Link>;

export default function TextLink({ className = '', children, ...props }: LinkProps) {
    return (
        <Link className={cn('text-pitch-2 dark:text-sun font-semibold underline underline-offset-4', className)} {...props}>
            {children}
        </Link>
    );
}
