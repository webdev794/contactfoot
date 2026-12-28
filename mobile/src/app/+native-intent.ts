// Links that open the app (phone app part 5, decisions.md 2026-12-28): Android hands the app the website links its
// intent filter takes (app.config.ts: https, the build's site host and folder); each becomes the app's own place
// (lib/links.ts). The app's own links (contactfoot://…) are kept as they are; a web address that is not the website's
// (it should not reach the app) opens in the phone's browser and the app shows Home.

import { Platform } from 'react-native';

import { appHrefForSiteUrl } from '@/lib/links';
import { openWebsite } from '@/lib/pages';

export function redirectSystemPath({ path }: { path: string; initial: boolean }): string {
  try {
    // The browser version (Expo web) opens at its own address.
    if (Platform.OS === 'web' || !/^https?:\/\//i.test(path)) return path;
    const href = appHrefForSiteUrl(path);
    if (href) return href;
    openWebsite(path);
    return '/';
  } catch {
    return '/';
  }
}
