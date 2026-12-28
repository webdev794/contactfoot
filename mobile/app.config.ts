// Dynamic part of the app's config (app.json holds the rest). Phone app part 5 (decisions.md 2026-12-28): links to the
// website tapped in WhatsApp, SMS or the browser may open in the app: an Android intent filter for the build's site
// address (EXPO_PUBLIC_API_URL, as src/lib/config.ts; eas.json sets it per build): https (the address's scheme) on its
// host, the folder itself ("/ContactFoot") and everything under it ("/ContactFoot/…", not "/ContactFootX"); the whole
// host when the website is at the domain root. autoVerify is off (no assetlinks.json on the server): on Android 8 to
// 11 the phone offers the app for such links; on Android 12+ the member turns them on once in the app's settings
// ("Open by default"). Verified links on the client's domain: decisions.md 2026-12-28. Checked by
// packages/shared/src/appUi.part5.test.ts.

import type { ConfigContext, ExpoConfig } from 'expo/config';

/** The test server, until the client's domain exists (same default as src/lib/config.ts). */
const DEFAULT_SITE = 'https://testcaresortwork.co.in/ContactFoot';

interface LinkData {
  scheme: string;
  host: string;
  path?: string;
  pathPrefix?: string;
}

/** The intent filter's `data` entries for a site address, or [] when the address is not usable. */
export function linkFilterData(site: string): LinkData[] {
  const m = /^(https?):\/\/([^/?#\s:]+)(?::\d+)?(\/[^?#\s]*)?$/i.exec(site.trim().replace(/\/+$/, ''));
  if (!m) return [];
  const scheme = m[1].toLowerCase();
  const host = m[2].toLowerCase();
  const folder = (m[3] ?? '').replace(/\/+$/, '');
  if (folder === '') return [{ scheme, host, pathPrefix: '/' }];
  return [
    { scheme, host, path: folder },
    { scheme, host, pathPrefix: `${folder}/` },
  ];
}

export default ({ config }: ConfigContext): ExpoConfig => {
  const value = (process.env.EXPO_PUBLIC_API_URL ?? '').trim().replace(/\/+$/, '');
  const site = /^https?:\/\/[^\s/]+/i.test(value) ? value : DEFAULT_SITE;
  const data = linkFilterData(site);
  return {
    ...config,
    name: config.name ?? 'Contactfoot',
    slug: config.slug ?? 'contactfoot',
    android: {
      ...config.android,
      intentFilters: data.length ? [{ action: 'VIEW', autoVerify: false, data, category: ['BROWSABLE', 'DEFAULT'] }] : [],
    },
  };
};
