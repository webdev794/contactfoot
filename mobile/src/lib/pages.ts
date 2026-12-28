// The website's menu and pages (packages/shared/src/nav.ts) as the app shows them (phone app part 2, decisions.md
// 2026-12-24): Home is the app's own screen; Opportunities, My space and Network are tabs that show the website's pages
// in a WebView; the other pages (Football, Data, Plans and the account pages) open above the tabs, also in a WebView.

import { bestPagePath } from '@shared/appWeb';
import { MENU, pageById, PAGES, type MenuGroupId, type PageId } from '@shared/nav';
import type { useRouter } from 'expo-router';
import * as WebBrowser from 'expo-web-browser';

/** Website pages that are not in the menu but open in the app: sign-in, sign-up, the bell, the account, sign-out. */
export const EXTRA_PAGES = {
  login: { path: '/login', title: 'account.sign_in_title' },
  register: { path: '/register', title: 'account.create_title' },
  // The website's notifications page for the app (/notifications is the header bell's JSON feed, B251).
  notifications: { path: '/app/notifications', title: 'notifications.title' },
  account: { path: '/settings/profile', title: 'header.account' },
  sign_out: { path: '/settings/profile', title: 'header.sign_out' },
} as const;

export type ExtraPageId = keyof typeof EXTRA_PAGES;
export type AppPageId = PageId | ExtraPageId;

const isExtra = (id: string): id is ExtraPageId => Object.prototype.hasOwnProperty.call(EXTRA_PAGES, id);

/** Path and title key of a page the app can open, or null for an unknown id (an old or typed link). */
export function appPage(id: string | undefined): { id: AppPageId; path: string; title: string } | null {
  if (!id) return null;
  if (isExtra(id)) {
    const extra = EXTRA_PAGES[id];
    return { id, path: extra.path, title: extra.title };
  }
  const page = PAGES.find((p) => p.id === id);
  return page ? { id: page.id, path: page.path, title: `nav.${page.id}` } : null;
}

/**
 * Title key of the page a Contactfoot link opens above the tabs (part 5): its menu page's ("/news/12" -> nav.news) or
 * one of EXTRA_PAGES (sign-in…); "" when the app doesn't know the address (the header then says Contactfoot).
 */
export function linkedPageTitle(address: string): string {
  const path = address.replace(/[?#].*$/, '') || '/';
  const extra = Object.values(EXTRA_PAGES).find((p) => p.path === path && p.title !== 'header.sign_out');
  if (extra) return extra.title;
  const best = bestPagePath(path, PAGES.map((p) => p.path));
  const page = best ? PAGES.find((p) => p.path === best) : undefined;
  return page ? `nav.${page.id}` : '';
}

const CLUB_ROLES = ['club', 'academy'];

/**
 * The pages of a menu group that the member sees, as the website's menu: Administration for admin accounts only,
 * My posted offers for club and academy accounts only; a guest (or a role not known) sees neither.
 */
export function groupPages(group: MenuGroupId, role: string | null = null): PageId[] {
  const entry = MENU.find((e) => e.type === 'group' && e.id === group);
  if (!entry || entry.type !== 'group') return [];
  return entry.pages.filter((id) => {
    const page = pageById(id);
    if (page.adminOnly) return role === 'admin';
    if (page.clubOnly) return role !== null && CLUB_ROLES.includes(role);
    return true;
  });
}

/** The tab a page belongs to: its own (Home, Opportunities) or its menu group's (My space, Network); else none. */
export function tabOf(id: PageId): '/' | '/opportunities' | '/my-space' | '/network' | null {
  if (id === 'home') return '/';
  if (id === 'opportunities') return '/opportunities';
  const group = MENU.find((e) => e.type === 'group' && e.pages.includes(id));
  if (group?.type === 'group' && group.id === 'my_space') return '/my-space';
  if (group?.type === 'group' && group.id === 'network') return '/network';
  return null;
}

/**
 * Opens a page in the app: in its tab (My space and Network open the page in the tab), else above the tabs. `open` is
 * emptied: an address a Contactfoot link opened earlier (lib/links.ts) must not win over the page chosen now.
 */
export function openPage(router: ReturnType<typeof useRouter>, id: AppPageId): void {
  const tab = isExtra(id) ? null : tabOf(id);
  if (tab === '/my-space' || tab === '/network') router.navigate({ pathname: tab, params: { page: id, open: '', n: String(Date.now()) } });
  else if (tab) router.navigate(tab);
  else router.push({ pathname: '/page/[id]', params: { id } });
}

/** Opens an address in the phone's browser (another website; a new tab on Expo web). */
export function openWebsite(url: string): void {
  void WebBrowser.openBrowserAsync(url).catch(() => undefined);
}

/** "Contactfoot Protect" -> "CP" (the website's initials circles). */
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
