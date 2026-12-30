import type { Role } from '@shared';
import type { Locale } from '@shared/i18n';
import { LucideIcon } from 'lucide-react';

export interface Auth {
    user: User | null;
    isAdmin: boolean;
}

export interface BreadcrumbItem {
    title: string;
    href: string;
}

export interface NavGroup {
    title: string;
    items: NavItem[];
}

export interface NavItem {
    title: string;
    url: string;
    icon?: LucideIcon | null;
    isActive?: boolean;
}

export interface SharedData {
    name: string;
    /** Site folder on the host: "" at the domain root, "/ContactFoot" in a subfolder. */
    basePath: string;
    quote?: { message: string; author: string };
    auth: Auth;
    locale: Locale;
    dir: 'ltr' | 'rtl';
    locales: { code: Locale; name: string }[];
    /** unread: bell notifications · messages: unread conversations (My space › Messages). */
    notifications: { unread: number; messages: number };
    /** Website app mode: the page is shown inside the phone app (header, footer and floating buttons hidden). */
    appMode: boolean;
    /** Data saver: the signed-in account's own choice (auto / on / off), null for guests (automatic). */
    dataSaver: 'auto' | 'on' | 'off' | null;
    [key: string]: unknown;
}

export interface User {
    id: number;
    name: string;
    email: string;
    role?: Role;
    language?: string;
    avatar?: string;
    email_verified_at: string | null;
    created_at: string;
    updated_at: string;
    [key: string]: unknown; // This allows for additional properties...
}
