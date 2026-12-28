// Share button (phone app part 5, decisions.md 2026-12-28): the screen on screen (a tab's or a Menu page's website
// page, or Home) tells the header what it can share; the header's button (components/share-button.tsx) shows only when
// the page may be shared (packages/shared/src/appUi.ts canSharePath) and opens the phone's share sheet with the page's
// title and its public address on the website (without the app's ?lang=).

import { canSharePath, shareMessage, shareTitle } from '@shared/appUi';
import { publicPageUrl, sitePath, siteRelative } from '@shared/appWeb';
import { useFocusEffect } from 'expo-router';
import { useCallback, useSyncExternalStore } from 'react';
import { Platform, Share } from 'react-native';

import { SITE_URL } from '@/lib/config';

export interface ShareTarget {
  /** The address of the page on screen, as the app opened it. */
  address: string;
  /** Its website path ("/news/12"), or null (nothing to share). */
  path: string | null;
  /** Opens the share sheet for that page. */
  share: () => void;
}

let current: { owner: string; target: ShareTarget } | null = null;
const listeners = new Set<() => void>();

function emit() {
  listeners.forEach((listener) => listener());
}

/** The screen `owner` is on screen with this page (called again when its page changes). */
export function setShareTarget(owner: string, target: ShareTarget) {
  // The same address again (a WebView reports it often): the button stays as it is.
  if (current?.owner === owner && current.target.address === target.address) return;
  current = { owner, target };
  emit();
}

/** The screen `owner` left the screen: nothing to share, unless another screen took over already. */
export function clearShareTarget(owner: string) {
  if (current?.owner !== owner) return;
  current = null;
  emit();
}

function subscribe(listener: () => void) {
  listeners.add(listener);
  return () => {
    listeners.delete(listener);
  };
}

/** The page the header's Share button shares, or null: no button. */
export function useShareTarget(): ShareTarget | null {
  const target = useSyncExternalStore(
    subscribe,
    () => current?.target ?? null,
    () => null,
  );
  return target && canSharePath(target.path) ? target : null;
}

/**
 * Opens the share sheet with the page's title and public address. `url` is the address as the app opened it (with
 * ?lang=); an address that is not on the website, or a page that may not be shared, is not shared.
 */
export function sharePage(url: string, title: unknown) {
  const relative = siteRelative(SITE_URL, url);
  if (relative === null || !canSharePath(sitePath(SITE_URL, url))) return;
  const link = publicPageUrl(SITE_URL, relative);
  const text = shareTitle(title);
  // Android: the message is what WhatsApp or the SMS app receives (title on the first line, then the address); the
  // title is the share sheet's heading. iPhone: the address is passed on its own so apps show its preview.
  const content =
    Platform.OS === 'ios' ? { message: text, url: link, title: text } : { message: shareMessage(text, link), title: text };
  void Share.share(content).catch(() => undefined);
}

/** For a screen without a WebView (Home): shares this website path while the screen is on screen. */
export function useStaticShareTarget(owner: string, path: string, title: string) {
  useFocusEffect(
    useCallback(() => {
      const url = publicPageUrl(SITE_URL, path);
      setShareTarget(owner, { address: url, path, share: () => sharePage(url, title) });
      return () => clearShareTarget(owner);
    }, [owner, path, title]),
  );
}
