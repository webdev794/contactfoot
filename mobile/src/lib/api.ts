// Calls to Contactfoot's JSON API (backend/routes/api.php). Part 1: public data only, no sign-in.

import { apiUrl } from '@/lib/config';

export interface HomeStats {
  open_offers: number;
  countries_covered: number;
  new_today: number;
}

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

/** The website Home's hero numbers (open offers, countries covered, new today). */
export async function fetchHomeStats(): Promise<HomeStats> {
  const data = await getJson<{ stats?: Partial<HomeStats> } | null>('home');
  const n = (v: unknown) => (typeof v === 'number' && Number.isFinite(v) && v >= 0 ? v : 0);
  return {
    open_offers: n(data?.stats?.open_offers),
    countries_covered: n(data?.stats?.countries_covered),
    new_today: n(data?.stats?.new_today),
  };
}
