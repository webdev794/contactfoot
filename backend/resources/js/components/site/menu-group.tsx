import { useDismiss } from '@/hooks/use-dismiss';
import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/react';
import { ChevronDown } from 'lucide-react';
import { KeyboardEvent, useCallback, useId, useRef } from 'react';

export interface MenuLink {
    href: string;
    label: string;
    active: boolean;
}

interface Props {
    label: string;
    links: MenuLink[];
    open: boolean;
    onOpenChange: (open: boolean) => void;
}

/**
 * Header dropdown (disclosure pattern): click or Enter/Space/ArrowDown opens it, Escape or a click
 * outside closes it, arrow keys move between its links. Highlighted when it contains the current page.
 */
export function MenuGroup({ label, links, open, onOpenChange }: Props) {
    const id = useId();
    const wrapper = useRef<HTMLDivElement>(null);
    const button = useRef<HTMLButtonElement>(null);
    const active = links.some((l) => l.active);

    const close = useCallback(
        (reason: 'outside' | 'escape') => {
            onOpenChange(false);
            if (reason === 'escape') button.current?.focus();
        },
        [onOpenChange],
    );
    useDismiss(wrapper, open, close);

    const items = () => Array.from(wrapper.current?.querySelectorAll<HTMLAnchorElement>('[data-menu-link]') ?? []);

    const focusItem = (index: number) => {
        const list = items();
        if (!list.length) return;
        list[(index + list.length) % list.length].focus();
    };

    const onButtonKey = (e: KeyboardEvent) => {
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            onOpenChange(true);
            requestAnimationFrame(() => focusItem(0));
        }
    };

    const onMenuKey = (e: KeyboardEvent) => {
        const list = items();
        const current = list.indexOf(document.activeElement as HTMLAnchorElement);
        if (e.key === 'ArrowDown') {
            e.preventDefault();
            focusItem(current + 1);
        } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            focusItem(current - 1);
        } else if (e.key === 'Home') {
            e.preventDefault();
            focusItem(0);
        } else if (e.key === 'End') {
            e.preventDefault();
            focusItem(list.length - 1);
        }
    };

    return (
        <div
            ref={wrapper}
            className="relative"
            onBlur={(e) => {
                if (open && !wrapper.current?.contains(e.relatedTarget as Node)) onOpenChange(false);
            }}
        >
            <button
                ref={button}
                type="button"
                aria-expanded={open}
                aria-controls={id}
                onClick={() => onOpenChange(!open)}
                onKeyDown={onButtonKey}
                className={cn(
                    'text-mint hover:bg-pitch-2 flex min-h-11 items-center gap-1.5 rounded-lg px-3 py-2.5 font-semibold whitespace-nowrap hover:text-white xl:px-2 2xl:px-3',
                    (open || active) && 'bg-pitch-2 text-white',
                )}
            >
                {label}
                <ChevronDown aria-hidden className={cn('size-3.5 transition-transform', open && 'rotate-180')} strokeWidth={2.5} />
            </button>
            <div
                id={id}
                hidden={!open}
                onKeyDown={onMenuKey}
                className="border-line bg-surface text-ink absolute start-0 top-[calc(100%+6px)] z-50 max-w-[calc(100vw-32px)] min-w-[250px] rounded-xl border p-1.5 shadow-[0_14px_34px_rgba(0,0,0,.22)]"
            >
                <ul>
                    {links.map((link) => (
                        <li key={link.href}>
                            <Link
                                data-menu-link
                                href={link.href}
                                aria-current={link.active ? 'page' : undefined}
                                onClick={() => onOpenChange(false)}
                                className={cn(
                                    'hover:bg-soft flex min-h-11 items-center rounded-lg px-3 py-2.5 font-semibold',
                                    link.active && 'bg-pitch hover:bg-pitch text-white',
                                )}
                            >
                                {link.label}
                            </Link>
                        </li>
                    ))}
                </ul>
            </div>
        </div>
    );
}
