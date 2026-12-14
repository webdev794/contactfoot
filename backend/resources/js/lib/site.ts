import { MENU, PAGES, pageById, type MenuEntry, type PageId } from '@shared/nav';

export { MENU, PAGES, pageById };
export type { MenuEntry, PageId };

// TODO(owner): real contact details (these are the prototype's).
export const CONTACT = { email: 'contact@contactfoot.app', phone: '+225 07 00 00 00 00' };

export const pagePath = (id: PageId) => pageById(id).path;

/** Path part of an Inertia page URL ("/news?x=1" -> "/news"). */
export const pathOf = (url: string) => url.split(/[?#]/)[0] || '/';

export const isActivePage = (url: string, id: PageId) => pathOf(url) === pagePath(id);

/** Menu entries visible to this user (admin-only pages hidden for others). */
export function visibleMenu(isAdmin: boolean): MenuEntry[] {
    return MENU.map((entry) =>
        entry.type === 'group' ? { ...entry, pages: entry.pages.filter((p) => isAdmin || !pageById(p).adminOnly) } : entry,
    ).filter((entry) => entry.type === 'link' || entry.pages.length > 0);
}

/** "Yaya Kouamé" -> "YK" (first letters of the first two words). */
export function initials(name: string): string {
    return (
        name
            .trim()
            .split(/\s+/)
            .map((w) => Array.from(w)[0] ?? '')
            .join('')
            .slice(0, 2)
            .toUpperCase() || '?'
    );
}

export const firstName = (name: string) => name.trim().split(/\s+/)[0] ?? name;
