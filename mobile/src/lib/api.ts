// Calls to Contactfoot's JSON API (backend/routes/api.php). Part 1: public data only, no sign-in.

import { apiUrl } from '@/lib/config';

export interface HomeStats {
  open_offers: number;
  countries_covered: number;
  new_today: number;
}

const TIMEOUT_MS = 15_000;

async function getJson<T>(endpoint: string): Promise<T> {
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), TIMEOUT_MS);
  try {
    const response = await fetch(apiUrl(endpoint), { headers: { Accept: 'application/json' }, signal: controller.signal });
    if (!response.ok) throw new Error(`HTTP ${response.status}`);
    return (await response.json()) as T;
  } finally {
    clearTimeout(timer);
  }
}

/** The website Home's hero numbers (open offers, countries covered, new today). */
export async function fetchHomeStats(): Promise<HomeStats> {
  const data = await getJson<{ stats?: Partial<HomeStats> }>('home');
  const n = (v: unknown) => (typeof v === 'number' && Number.isFinite(v) && v >= 0 ? v : 0);
  return {
    open_offers: n(data.stats?.open_offers),
    countries_covered: n(data.stats?.countries_covered),
    new_today: n(data.stats?.new_today),
  };
}
