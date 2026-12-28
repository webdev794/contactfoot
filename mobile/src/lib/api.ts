// Calls to Contactfoot's JSON API (backend/routes/api.php): public data only, no sign-in.

import { readHomeFeed, type HomeFeed } from '@shared/appUi';

import { apiUrl } from '@/lib/config';

const TIMEOUT_MS = 15_000;

/** A failed call: answered = the website sent an answer (an error status, or not the expected data); else no answer
 * (no network, timeout, server unreachable). Phone app part 4: the error text depends on it (lib/network.ts). */
export class ApiError extends Error {
  readonly answered: boolean;
  constructor(message: string, answered: boolean) {
    super(message);
    this.answered = answered;
  }
}

async function getJson<T>(endpoint: string): Promise<T> {
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), TIMEOUT_MS);
  try {
    let response: Response;
    try {
      response = await fetch(apiUrl(endpoint), { headers: { Accept: 'application/json' }, signal: controller.signal });
    } catch {
      throw new ApiError('no answer', false);
    }
    if (!response.ok) throw new ApiError(`HTTP ${response.status}`, true);
    try {
      return (await response.json()) as T;
    } catch {
      // An answer that is not JSON (a host error page, a parking page) or cut off.
      throw new ApiError('not JSON', true);
    }
  } finally {
    clearTimeout(timer);
  }
}

/**
 * Home (parts 1 and 6): the website Home's hero numbers, the 3 newest offers, the next 3 trial days (country names in
 * the app's language) and the newest app version; checked by packages/shared/src/appUi.ts readHomeFeed.
 */
export async function fetchHome(locale: string): Promise<HomeFeed> {
  return readHomeFeed(await getJson<unknown>(`home?lang=${encodeURIComponent(locale)}`));
}
