import { MENU, PAGES, appUrl, getBasePath, pageById, pagePath, setBasePath, stripBasePath, type MenuEntry, type PageId } from '@shared/nav';

// Base-aware URLs: use appUrl('/path') for every internal link or request (never a bare "/path" string),
// pagePath(id) for menu pages, or Ziggy's route('name'). See packages/shared/src/nav.ts.
export { MENU, PAGES, appUrl, getBasePath, pageById, pagePath, setBasePath, stripBasePath };
export type { MenuEntry, PageId };

// TODO(owner): real contact details (these are the prototype's). Set CONTACT_IS_DEMO to false with the real ones:
// Contactfoot Protect then stops saying they are demo details.
export const CONTACT = { email: 'contact@contactfoot.app', phone: '+225 07 00 00 00 00' };
export const CONTACT_IS_DEMO = true;

/** Path part of an Inertia page URL without the subfolder ("/ContactFoot/news?x=1" -> "/news"). */
export const pathOf = (url: string) => {
    const path = stripBasePath(url.split(/[?#]/)[0] || '/');
    return path.length > 1 ? path.replace(/\/+$/, '') : '/';
};

export const isActivePage = (url: string, id: PageId) => pathOf(url) === pageById(id).path;

/** Club and academy accounts (and their staff) manage offers: My space › My posted offers. */
export const isClubRole = (role: string | null | undefined) => role === 'club' || role === 'academy';

/** Menu entries visible to this user (admin-only pages hidden for others, club-only pages for non-clubs). */
export function visibleMenu(isAdmin: boolean, role?: string | null): MenuEntry[] {
    const shown = (id: PageId) => {
        const page = pageById(id);
        return (isAdmin || !page.adminOnly) && (!page.clubOnly || isClubRole(role));
    };
    return MENU.map((entry) => (entry.type === 'group' ? { ...entry, pages: entry.pages.filter(shown) } : entry)).filter(
        (entry) => entry.type === 'link' || entry.pages.length > 0,
    );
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
