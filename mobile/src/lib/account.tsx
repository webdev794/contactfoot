// The member's state as the website knows it (phone app part 2, decisions.md 2026-12-24): GET <site>/app/badge with the
// website's session cookie (shared by the app's WebViews and fetch: sharedCookiesEnabled on iPhone, Android's
// CookieManager) gives { signed_in, bells, messages }. Read when the app starts or comes back to the front, every few
// minutes, and shortly after each page the WebViews load (sign-in and sign-out happen there).
// While the website has no /app/badge yet (404), or in the browser version (the site sends no CORS headers for it),
// the answer is "unknown": no badge, and the app shows the guest's screens.

import { parseBadge, type AppBadge } from '@shared/appWeb';
import { createContext, useCallback, useContext, useEffect, useMemo, useRef, useState, type ReactNode } from 'react';
import { AppState, Platform } from 'react-native';

import { siteUrl } from '@/lib/config';

/** Every few minutes while the app is in front. */
const POLL_MS = 3 * 60 * 1000;
/** After a page load, at most one call in this time. */
const SOON_MS = 1500;
const MIN_GAP_MS = 10 * 1000;
const TIMEOUT_MS = 15 * 1000;

export async function fetchBadge(): Promise<AppBadge | null> {
  // The browser version: another site's /app/badge can't be read (no CORS headers for it), so no call at all.
  if (Platform.OS === 'web') return null;
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), TIMEOUT_MS);
  try {
    const response = await fetch(siteUrl('/app/badge'), {
      credentials: 'include',
      headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
      signal: controller.signal,
    });
    if (!response.ok) return null;
    return parseBadge(await response.json());
  } catch {
    return null;
  } finally {
    clearTimeout(timer);
  }
}

interface AccountValue {
  /** null: not known (no answer yet, or no /app/badge on the server). */
  badge: AppBadge | null;
  signedIn: boolean;
  role: string | null;
  /** Reads /app/badge now. */
  refresh: () => Promise<void>;
  /** Reads /app/badge in a moment (after a page load), not more than once every 10 seconds. */
  refreshSoon: () => void;
}

const AccountContext = createContext<AccountValue | null>(null);

export function AccountProvider({ children }: { children: ReactNode }) {
  const [badge, setBadge] = useState<AppBadge | null>(null);
  const last = useRef(0);
  const soon = useRef<ReturnType<typeof setTimeout> | null>(null);

  const refresh = useCallback(async () => {
    last.current = Date.now();
    const next = await fetchBadge();
    setBadge((prev) =>
      prev &&
      next &&
      prev.signedIn === next.signedIn &&
      prev.bells === next.bells &&
      prev.messages === next.messages &&
      prev.role === next.role
        ? prev
        : next,
    );
  }, []);

  const refreshSoon = useCallback(() => {
    if (soon.current) return;
    const wait = Math.max(SOON_MS, MIN_GAP_MS - (Date.now() - last.current));
    soon.current = setTimeout(() => {
      soon.current = null;
      void refresh();
    }, wait);
  }, [refresh]);

  useEffect(() => {
    // Reads the website's /app/badge (an outside system) now, then every few minutes.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void refresh();
    let timer: ReturnType<typeof setInterval> | null = setInterval(() => void refresh(), POLL_MS);
    const sub = AppState.addEventListener('change', (state) => {
      if (state === 'active') {
        void refresh();
        if (!timer) timer = setInterval(() => void refresh(), POLL_MS);
      } else if (timer) {
        clearInterval(timer);
        timer = null;
      }
    });
    return () => {
      sub.remove();
      if (timer) clearInterval(timer);
      if (soon.current) clearTimeout(soon.current);
    };
  }, [refresh]);

  const value = useMemo<AccountValue>(
    () => ({
      badge,
      signedIn: badge?.signedIn ?? false,
      role: badge?.role ?? null,
      refresh,
      refreshSoon,
    }),
    [badge, refresh, refreshSoon],
  );

  return <AccountContext.Provider value={value}>{children}</AccountContext.Provider>;
}

export function useAccount(): AccountValue {
  const value = useContext(AccountContext);
  if (!value) throw new Error('useAccount() outside <AccountProvider>');
  return value;
}
