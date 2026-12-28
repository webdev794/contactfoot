// Where the app finds Contactfoot: the website and its JSON API share one address (the API is under /api).
// Set EXPO_PUBLIC_API_URL to use another server, e.g. a local copy:
//   EXPO_PUBLIC_API_URL=http://127.0.0.1:8000 npx expo start --web
// Expo reads EXPO_PUBLIC_* variables at build time (also from mobile/.env.local, git-ignored).

import { sitePageUrl } from '@shared/appWeb';
import Constants from 'expo-constants';

/** The test server, until the client's domain exists (notes/requirements.md). */
export const DEFAULT_API_URL = 'https://testcaresortwork.co.in/ContactFoot';

/** "https://host/Sub/" -> "https://host/Sub"; an empty or unusable value gives the default. */
export function siteBase(value: string | undefined): string {
  const trimmed = (value ?? '').trim().replace(/\/+$/, '');
  return /^https?:\/\/[^\s/]+/i.test(trimmed) ? trimmed : DEFAULT_API_URL;
}

export const SITE_URL = siteBase(process.env.EXPO_PUBLIC_API_URL);

/** Full URL of a website path: siteUrl('/register') -> "https://…/ContactFoot/register". */
export function siteUrl(path: string): string {
  return SITE_URL + (path.startsWith('/') ? path : `/${path}`);
}

/** A website page in the app's language, as the app's WebViews open it: "https://…/ContactFoot/news?lang=fr". */
export const pageUrl = (path: string, locale: string): string => sitePageUrl(SITE_URL, path, locale);

/** URL of a JSON API endpoint: apiUrl('home') -> "https://…/ContactFoot/api/v1/home". */
export function apiUrl(endpoint: string): string {
  return siteUrl(`/api/v1/${endpoint.replace(/^\/+/, '')}`);
}

/**
 * This app's own version ("version" in app.json, built into the APK), compared with the newest one the website names
 * (GET /api/v1/home `app`, phone app part 6); "" when not known (then no new-version notice).
 */
export const APP_VERSION: string = Constants.expoConfig?.version ?? '';
