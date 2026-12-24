// The website's menu and pages (packages/shared/src/nav.ts) as the app shows them, and links to the website.

import { MENU, pageById, type MenuGroupId, type PageId } from '@shared/nav';
import type { useRouter } from 'expo-router';
import * as WebBrowser from 'expo-web-browser';

import { siteUrl, websitePageUrl } from '@/lib/config';

/** Pages with their own screen in the app (part 1: Home; Opportunities is a tab of its own). Others: /page/<id>. */
const TAB_ROUTES: Partial<Record<PageId, '/' | '/opportunities'>> = { home: '/', opportunities: '/opportunities' };

/**
 * The pages of a menu group that a guest sees, as on the website: Administration (admin accounts only) and
 * My posted offers (club and academy accounts only) are left out until sign-in exists in the app (part 2).
 */
export function guestGroupPages(group: MenuGroupId): PageId[] {
  const entry = MENU.find((e) => e.type === 'group' && e.id === group);
  if (!entry || entry.type !== 'group') return [];
  return entry.pages.filter((id) => {
    const page = pageById(id);
    return !page.adminOnly && !page.clubOnly;
  });
}

/** Opens a page: its tab when it has one, else the page's screen with "Open on the website". */
export function openPage(router: ReturnType<typeof useRouter>, id: PageId): void {
  const tab = TAB_ROUTES[id];
  if (tab) router.navigate(tab);
  else router.push({ pathname: '/page/[id]', params: { id } });
}

/** Opens a website address in the phone's browser (a new tab on Expo web). */
export function openWebsite(url: string): void {
  void WebBrowser.openBrowserAsync(url).catch(() => undefined);
}

export const openWebsitePage = (id: PageId) => openWebsite(websitePageUrl(id));
export const openWebsitePath = (path: string) => openWebsite(siteUrl(path));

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
