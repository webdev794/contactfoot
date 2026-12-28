// Lighter on 2 GB phones (phone app part 4, decisions.md 2026-12-28): every website page in the app is a WebView, and
// the tabs (Opportunities, My space, Network) and the Menu's pages stay mounted. At most two keep their WebView: the
// one on screen and the one used just before it (packages/shared/src/appUi.ts poolFocus); the others are released and
// open again at the same address when the member comes back. A memory warning (AppState "memoryWarning": iPhone; on
// Android, React Native sends none, so a page process killed by the system counts as one, site-view.tsx) keeps only
// the one on screen.

import { EMPTY_POOL, isLive, poolBlur, poolFocus, poolRemove, poolTrim, type WebViewPool } from '@shared/appUi';
import { useFocusEffect } from 'expo-router';
import { useCallback, useEffect, useId, useSyncExternalStore } from 'react';
import { AppState } from 'react-native';

let pool: WebViewPool = EMPTY_POOL;
const listeners = new Set<() => void>();

function update(next: WebViewPool) {
  if (next === pool) return;
  pool = next;
  listeners.forEach((listener) => listener());
}

function subscribe(listener: () => void) {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}

/** Releases every WebView but the one on screen (memory warning). */
export function releaseHiddenWebViews() {
  update(poolTrim(pool));
}

try {
  AppState.addEventListener('memoryWarning', releaseHiddenWebViews);
} catch {
  // No memory warnings on this platform.
}

/** For a screen with a WebView: whether it may keep its WebView now (false: released, show nothing). */
export function useWebViewSlot(): boolean {
  const id = useId();
  useFocusEffect(
    useCallback(() => {
      update(poolFocus(pool, id));
      return () => update(poolBlur(pool, id));
    }, [id]),
  );
  useEffect(() => () => update(poolRemove(pool, id)), [id]);
  return useSyncExternalStore(
    subscribe,
    () => isLive(pool, id),
    () => true,
  );
}
