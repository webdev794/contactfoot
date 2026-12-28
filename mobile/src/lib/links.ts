// Contactfoot links opened in the app (phone app part 5, decisions.md 2026-12-28): a link to the website (the build's
// site address and folder) tapped in WhatsApp, SMS or the browser opens the app (Android intent filter, app.config.ts);
// app/+native-intent.ts turns it into the app's own place, as the app's navigation: the Home tab for the website's
// Home, the Opportunities, My space or Network tab for their pages (the exact address, e.g. an offer or a
// conversation), anything else above the tabs (packages/shared/src/appUi.ts linkPlace). The app's language is used
// (the link's ?lang= is dropped).

import { linkPlace } from '@shared/appUi';
import { safeSitePath, sitePath, siteRelative } from '@shared/appWeb';
import { MENU, pageById, type MenuGroupId } from '@shared/nav';

import { SITE_URL } from '@/lib/config';

/** The website paths of a menu group's pages (every role's: the website still checks who may open them). */
function groupPaths(group: MenuGroupId): string[] {
  const entry = MENU.find((e) => e.type === 'group' && e.id === group);
  return entry?.type === 'group' ? entry.pages.map((id) => pageById(id).path) : [];
}

const GROUPS = { my_space: groupPaths('my_space'), network: groupPaths('network') };

/** Route parameter value: a new number for each link, so the same link tapped again opens its page again. */
const nextNumber = () => String(Date.now());

/**
 * The app's route for a website address ("/my-space?open=%2Fmessages%2F4&n=…"), or null when the address is not on the
 * website (another site, another folder of the same server, http instead of https).
 */
export function appHrefForSiteUrl(url: string): string | null {
  const relative = siteRelative(SITE_URL, url);
  const path = sitePath(SITE_URL, url);
  if (relative === null || path === null) return null;
  const open = encodeURIComponent(relative);
  switch (linkPlace(path, GROUPS)) {
    case 'home':
      return '/';
    case 'opportunities':
      return `/opportunities?open=${open}&n=${nextNumber()}`;
    case 'my_space':
      return `/my-space?open=${open}&n=${nextNumber()}`;
    case 'network':
      return `/network?open=${open}&n=${nextNumber()}`;
    default:
      return `/page/link?path=${open}&n=${nextNumber()}`;
  }
}

/** A route parameter holding a website address ("/news/12"), checked (appWeb.ts safeSitePath); else null. */
export function openParam(value: string | string[] | undefined): string | null {
  return safeSitePath(Array.isArray(value) ? value[0] : value);
}
