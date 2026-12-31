// A website page inside the app (phone app part 2, decisions.md 2026-12-24): a WebView that
// - tells the website it is the app (User-Agent "ContactfootApp/1": the site hides its own header and footer) and opens
//   pages in the app's language (?lang=);
// - keeps the website's session cookie between WebViews and app restarts (iPhone: sharedCookiesEnabled; Android: the
//   app-wide CookieManager), so the member stays signed in;
// - goes back in the page's history with Android's back button, then lets the tab or screen handle it (this handler runs
//   before expo-router's: Android asks the newest first); the pages chosen in a tab's list are loaded by the WebView
//   itself, as a page changed by script without a tap is skipped by Android's back (B254);
// - shows a loading bar, and an error panel with "Try again" when the page can't be loaded (offline);
// - offline on Android (phone app part 3, decisions.md 2026-12-28): a page that fails to load opens again from the
//   WebView's saved copy (cache mode LOAD_CACHE_ELSE_NETWORK only then), under a thin bar "You are offline: saved
//   copy" + Try again; a page never opened before shows the error panel; "Try again" or the website answering the
//   app again (lib/account.tsx) loads pages normally. Saved pages and cookies are cleared when the member is no longer
//   signed in (web-data-cleaner.tsx), and every WebView then starts again without its history;
// - error texts (phone app part 4): "check your connection" only when the phone has no network (expo-network), else
//   "Contactfoot is not available right now" (no answer while online, or a server error 5xx on the page);
// - lighter on 2 GB phones (part 4, lib/webview-pool.ts): only the WebView on screen and the one used before it stay;
//   a released one opens again at the same address when it comes back on screen (a reload, without its history);
// - opens other websites in the phone's browser and phone / email / WhatsApp links in their app;
// - lets file inputs pick photos, videos and documents (camera permission in app.json);
// - hands "Copy my data" (a JSON file the page makes in the browser) to the phone's share sheet as text, a picture it
//   makes (the QR code PNG or SVG, B310) as a file, and other downloads to
//   Android's download manager or, on iPhone, to the browser;
// - Share (phone app part 5, lib/share.ts): while on screen, tells the header's Share button its page; a tap asks the
//   page for its address and title (else the last address known) and opens the share sheet;
// - offline copies of pages reached through links inside a page (part 5; Android): the website changes such pages
//   without loading them, so the WebView has no saved copy of them; 2 s after such a change the page loads its full
//   address once in the background (a fetch inside the page fills the WebView's cache; packages/shared/src/appWeb.ts
//   pageToSave), never while offline or while member data is being cleared (a fetch still running is stopped then);
// - B269 (decisions.md 2026-12-29): the website's own requests (X-Inertia) carry INERTIA_NO_CACHE_HEADER, so they never
//   replace a saved page with their JSON answer; a page changed by such a request (a sign-in, a form sent) is saved
//   again in the background; no /app/badge answer (offline) reloads nothing; a page chosen again while a saved copy
//   shows opens again from it (a reload would ask the network).
// - B269 again (2026-12-31, phone check of 12-30): when the app knows Contactfoot can't be reached (the phone has no
//   network, lib/network.ts, or the website did not answer the app's last call), a page chosen in the tab's list opens
//   straight from its saved copy in the WebView on screen (cache mode set in the same update as the new address),
//   never first from the network (appWeb.ts choosePage); a WebView made to show a saved copy whose first load fails
//   asks once more (a reload). Diagnostics for phone checks: one "CF-OFFLINE" line per page chosen / load / failure /
//   reopen / retry / background save, and a cache-only probe of the pages loaded before (adb logcat -s ReactNativeJS),
//   with no personal data (appWeb.ts logAddress).
// The browser version (Expo web, for testing) is site-view.web.tsx.

import {
  APP_USER_AGENT_MARKER,
  choosePage,
  INERTIA_NO_CACHE_HEADER,
  linkAction,
  logAddress,
  memberReload,
  nextOfflineView,
  MAX_SAVED_IN_BACKGROUND,
  ONLINE_VIEW,
  pageToSave,
  resaveDue,
  SAVED_RETRY_MS,
  showsSavedCopyBar,
  sitePath,
  webCacheMode,
  withLang,
  type OfflineEvent,
  type OfflineView,
} from '@shared/appWeb';
import { isServerError, LOAD_PROBLEM_TEXT, SAVED_COPY_TEXT, type LoadProblem } from '@shared/appUi';
import { File, Paths } from 'expo-file-system';
import { useFocusEffect } from 'expo-router';
import * as Sharing from 'expo-sharing';
import { useCallback, useEffect, useId, useRef, useState, type ComponentType, type Ref } from 'react';
import { ActivityIndicator, BackHandler, Linking, Platform, Share, StyleSheet, View } from 'react-native';
import { WebView, type WebViewMessageEvent, type WebViewNavigation, type WebViewProps } from 'react-native-webview';

import type { SiteViewProps } from '@/components/site-view-props';
import { AppText, Button, FontText, Panel, TextLink } from '@/components/ui';
import { Brand, Spacing } from '@/constants/theme';
import { useColors } from '@/hooks/use-colors';
import { useAccount } from '@/lib/account';
import { pageUrl, SITE_URL } from '@/lib/config';
import { useI18n } from '@/lib/i18n';
import { phoneOffline, problemOf } from '@/lib/network';
import { openWebsite } from '@/lib/pages';
import { clearShareTarget, setShareTarget, sharePage } from '@/lib/share';
import { releaseHiddenWebViews, useWebViewSlot } from '@/lib/webview-pool';

/** The WebView's methods the app uses. */
type WebViewHandle = Pick<WebView<object>, 'goBack' | 'reload' | 'stopLoading' | 'injectJavaScript'>;

// The package types its class as WebView<P = undefined> with props `WebViewProps & P`, which TypeScript reads as never.
const AppWebView = WebView as unknown as ComponentType<WebViewProps & { ref?: Ref<WebViewHandle> }>;

/** Saved copies for offline reading: Android only (WKWebView on iPhone has no "cache, else network" mode). */
const SAVED_COPIES = Platform.OS === 'android';

/**
 * Android: the WebView wrapper always sends cacheEnabled (true = cache mode LOAD_DEFAULT) next to cacheMode, and native
 * props are applied in no fixed order; without it (undefined props are not sent), cacheMode alone decides.
 */
const NATIVE_CONFIG = SAVED_COPIES ? { props: { cacheEnabled: undefined } } : undefined;

/** Sent with a page the app opens again (the number of the choice), so that the WebView loads it even at the same address. */
const OPENED_HEADER = 'X-Contactfoot-Open';

/** Largest file a page may hand to the share sheet (the "Copy my data" JSON is far smaller). */
const MAX_SHARE_CHARS = 2_000_000;

/**
 * Runs before each page's own scripts: a file the page builds in the browser and "downloads" through a blob: link
 * (Copy my data, when the clipboard is not available) is sent to the app, which offers it in the share sheet
 * (a WebView can't save blob: links itself); and page changes made without a reload are reported to the app.
 */
const DOWNLOAD_BRIDGE = `(function () {
  if (window.__cfAppBridge) return;
  window.__cfAppBridge = true;
  var blobs = {};
  var create = URL.createObjectURL.bind(URL);
  var revoke = URL.revokeObjectURL.bind(URL);
  URL.createObjectURL = function (o) {
    var u = create(o);
    try { if (o instanceof Blob) blobs[u] = o; } catch (e) {}
    return u;
  };
  URL.revokeObjectURL = function (u) {
    setTimeout(function () { delete blobs[u]; revoke(u); }, 30000);
  };
  function send(a) {
    var b = blobs[a.href];
    if (!b || b.size > ${MAX_SHARE_CHARS} || !window.ReactNativeWebView) return false;
    var name = String(a.download || 'contactfoot.txt');
    var type = String(b.type || '');
    // B310: a picture (the QR code PNG, and its SVG "for printing") is sent as data, not read as text.
    // Backslashes are doubled: this script is a template literal, which would turn \\/ into / and break the whole bridge.
    var asText = /^(text\\/|application\\/(json|xml))/i.test(type) || (!type && !/\\.(png|jpe?g|gif|webp|svg|pdf)$/i.test(name));
    var r = new FileReader();
    r.onload = function () {
      window.ReactNativeWebView.postMessage(JSON.stringify(asText
        ? { type: 'download', name: name, text: String(r.result) }
        : { type: 'download', name: name, data: String(r.result), mime: type }));
    };
    if (asText) r.readAsText(b); else r.readAsDataURL(b);
    return true;
  }
  // The website changes pages without reloading (Inertia: history.pushState): tell the app each new address, and the
  // address this page was loaded at (the one the WebView saved). visit: the page was changed by a request of the
  // website (a link, a form sent; not a partial reload): the app saves it again (B269).
  var loadedAt = String(location.href);
  function moved(visit) {
    if (window.ReactNativeWebView) window.ReactNativeWebView.postMessage(JSON.stringify({ type: 'path', url: String(location.href), doc: loadedAt, visit: visit === true }));
  }
  var partial = false;
  document.addEventListener('inertia:start', function (e) {
    var v = e.detail && e.detail.visit;
    partial = !!(v && ((v.only && v.only.length) || (v.except && v.except.length)));
  });
  document.addEventListener('inertia:success', function () {
    if (!partial) setTimeout(function () { moved(true); }, 0);
  });
  // B269: the website's own requests skip the WebView's cache, so they never replace the page saved for offline.
  var setHeader = XMLHttpRequest.prototype.setRequestHeader;
  XMLHttpRequest.prototype.setRequestHeader = function (name, value) {
    setHeader.apply(this, arguments);
    if (!this.__cfNoCache && String(name).toLowerCase() === 'x-inertia') {
      this.__cfNoCache = true;
      setHeader.call(this, ${JSON.stringify(INERTIA_NO_CACHE_HEADER[0])}, ${JSON.stringify(INERTIA_NO_CACHE_HEADER[1])});
    }
  };
  ['pushState', 'replaceState'].forEach(function (name) {
    var original = history[name];
    history[name] = function () {
      var result = original.apply(this, arguments);
      setTimeout(moved, 0);
      return result;
    };
  });
  window.addEventListener('popstate', moved);
  var click = HTMLAnchorElement.prototype.click;
  HTMLAnchorElement.prototype.click = function () {
    if (this.hasAttribute('download') && /^blob:/.test(this.href) && send(this)) return;
    return click.apply(this, arguments);
  };
  document.addEventListener('click', function (e) {
    var a = e.target && e.target.closest ? e.target.closest('a[download]') : null;
    if (a && /^blob:/.test(a.href) && send(a)) e.preventDefault();
  }, true);
})();
true;`;

/** Asks the page for its address and title (Share). */
const SHARE_SCRIPT = `(function () {
  if (window.ReactNativeWebView) window.ReactNativeWebView.postMessage(JSON.stringify({ type: 'share', url: String(location.href), title: String(document.title || '') }));
})();
true;`;

/** How long Share waits for the page's answer before sharing the last address known. */
const SHARE_WAIT_MS = 800;

/** A page reached through a link stays this long before it is loaded in the background (quick passes cost nothing). */
const SAVE_DELAY_MS = 2000;

/**
 * Loads a page's full address once inside the page (same site, with the member's cookies), so the WebView's cache
 * keeps a copy for offline (`cache: 'reload'`: from the network, stored in the cache; the body is read to the end).
 * One load at a time; window.__cfSaveStop() stops it.
 */
const saveScript = (url: string) => `(function () {
  try {
    if (window.__cfSaveStop) window.__cfSaveStop();
    var c = typeof AbortController === 'function' ? new AbortController() : null;
    window.__cfSaveStop = function () { if (c) c.abort(); window.__cfSaveStop = null; };
    fetch(${JSON.stringify(url)}, { credentials: 'same-origin', cache: 'reload', signal: c ? c.signal : undefined, headers: { Accept: 'text/html,application/xhtml+xml' } })
      .then(function (r) { return r.text(); })
      .catch(function () {})
      .then(function () { window.__cfSaveStop = null; });
  } catch (e) {}
})();
true;`;

const STOP_SAVE_SCRIPT = `(function () { if (window.__cfSaveStop) window.__cfSaveStop(); })();
true;`;

/**
 * B269 diagnostics for phone checks (`adb logcat -s ReactNativeJS`, lines starting "CF-OFFLINE"; release builds too):
 * one short line per event, with the page's address reduced to its page name, `lang` and parameter names
 * (appWeb.ts logAddress): no personal data. Android only (saved copies).
 */
function offlineLog(event: string, url: string | null, details: string) {
  if (!SAVED_COPIES) return;
  console.log(`CF-OFFLINE ${event} ${url === null ? '-' : logAddress(SITE_URL, url)} ${details}`);
}

/** Pages whose saved copy is checked after each page loaded from the network (diagnostics). */
const MAX_PROBED = 6;

/**
 * B269 diagnostics: asks the WebView's cache (only the cache, never the network: `only-if-cached`) whether it holds a
 * usable copy of each address, as an offline page load would; answers 200 (a copy) or 0 (none, or one that does not
 * match). Run only while the WebView loads normally (in cache mode Android would ask the network for a missing copy).
 */
const probeScript = (urls: string[]) => `(function () {
  try {
    var urls = ${JSON.stringify(urls)};
    if (!window.ReactNativeWebView || typeof fetch !== 'function') return;
    Promise.all(urls.map(function (u) {
      return fetch(u, { cache: 'only-if-cached', mode: 'same-origin', credentials: 'same-origin', headers: { Accept: 'text/html,application/xhtml+xml' } })
        .then(function (r) { try { if (r.body) r.body.cancel(); } catch (e) {} return r.status; })
        .catch(function () { return 0; });
    })).then(function (status) {
      window.ReactNativeWebView.postMessage(JSON.stringify({ type: 'probe', urls: urls, status: status }));
    });
  } catch (e) {}
})();
true;`;

/**
 * B310: a file the page made (a picture such as the QR code PNG, as a data: address) is saved in the app's cache and
 * offered in the share sheet as that file (save it, or send it in a chat app).
 */
async function shareFile(dataUrl: string, name: string, mime: string) {
  try {
    const m = /^data:([^;,]*)(;base64)?,(.*)$/s.exec(dataUrl);
    if (!m || !m[2] || !(await Sharing.isAvailableAsync())) return;
    const bin = atob(m[3]);
    const bytes = new Uint8Array(bin.length);
    for (let i = 0; i < bin.length; i++) bytes[i] = bin.charCodeAt(i);
    const safe = name.replace(/[^\w.-]+/g, '-').replace(/^[.-]+/, '').slice(0, 80) || 'contactfoot-file';
    const file = new File(Paths.cache, safe);
    if (file.exists) file.delete();
    file.create();
    file.write(bytes);
    await Sharing.shareAsync(file.uri, { mimeType: mime || m[1] || undefined, dialogTitle: name });
  } catch {
    // Nothing to share (no share sheet, or the file could not be written).
  }
}

/** Opens an address outside the app: other websites in the browser, other links (tel:, mailto:…) in their app. */
function openOutside(url: string) {
  if (/^https?:\/\//i.test(url)) openWebsite(url);
  else void Linking.openURL(url).catch(() => undefined);
}

export function SiteView({ path, nonce = 0, onPathChange, onSiteHome, injectOnLoad, coverText }: SiteViewProps) {
  const { t, locale } = useI18n();
  const colors = useColors();
  const { badge, refresh, refreshSoon, online, webEpoch, clearing } = useAccount();
  const ref = useRef<WebViewHandle>(null);
  const [uri, setUri] = useState(() => pageUrl(path, locale));
  const [progress, setProgress] = useState(0);
  const [view, setView] = useState<OfflineView>(ONLINE_VIEW);
  const viewRef = useRef<OfflineView>(ONLINE_VIEW);
  /** A new number opens the page in a new WebView (with the new cache mode, or without the old history). */
  const [mount, setMount] = useState(0);
  const mountRef = useRef(0);
  /** A new number loads `uri` again (a page chosen in the tab's list), in the same WebView: its history is kept. */
  const [opened, setOpened] = useState(0);
  const failed = view.failed;
  /** Why the page failed (the panel's and the saved-copy bar's text). */
  const [problem, setProblem] = useState<LoadProblem>('offline');
  /** The page answered with a server error (5xx): covered by the "not available" panel until another page loads. */
  const [serverError, setServerError] = useState(false);
  const serverErrorUrl = useRef<string | null>(null);
  /** False: released to save memory (lib/webview-pool.ts); the page opens again when the screen comes back. */
  const live = useWebViewSlot();
  const canGoBack = useRef(false);
  const current = useRef(uri);
  const loaded = useRef(false);
  const leftHome = useRef(false);
  /** Share (part 5): this screen's id for the header's button (also in the diagnostics), whether it is on screen, the
   * Share waiting for the page. */
  const owner = useId();
  const focused = useRef(false);
  const shareWait = useRef<ReturnType<typeof setTimeout> | null>(null);
  /** Pages reached through links that this WebView loaded in the background (part 5), oldest first. */
  const savedInBackground = useRef<string[]>([]);
  const saveTimer = useRef<ReturnType<typeof setTimeout> | null>(null);
  /** When each address was last saved again after a request of the website (B269). */
  const resavedAt = useRef(new Map<string, number>());
  const clearingRef = useRef(clearing);
  /** The website answered the app's last call (lib/account.tsx; null: not known yet). */
  const lastOnline = useRef(online);
  const lastEpoch = useRef(webEpoch);
  /** B269: a WebView just made to show a saved copy: if its first load fails, it asks once more (a reload). */
  const retrySaved = useRef(false);
  const retryTimer = useRef<ReturnType<typeof setTimeout> | null>(null);
  /** B269 diagnostics: addresses this screen loaded in full (newest last), and the page whose copies were probed. */
  const fullLoads = useRef<string[]>([]);
  const probedDoc = useRef<string | null>(null);

  /** For the diagnostics: this screen, its WebView, the cache mode in use. */
  const logTag = () => `v=${owner} w=${lastEpoch.current}-${mountRef.current} mode=${webCacheMode(viewRef.current.source)}`;

  /** Opens an address in a new WebView (new cache mode, or a fresh start), without the old history. */
  const reopen = (url: string, why: string) => {
    clearServerError();
    stopRetry();
    canGoBack.current = false;
    loaded.current = false;
    current.current = url;
    mountRef.current += 1;
    retrySaved.current = viewRef.current.source === 'saved';
    offlineLog('reopen', url, `why=${why} ${logTag()}`);
    setUri(url);
    setMount(mountRef.current);
    setProgress(0.05);
  };

  function stopRetry() {
    if (retryTimer.current) clearTimeout(retryTimer.current);
    retryTimer.current = null;
  }

  /**
   * B269: whether the app knows Contactfoot can't be reached now: the phone has no network ('phone'), or the website
   * did not answer the app's last call ('site'); null: not known (pages load normally).
   */
  const offlineNow = (): 'phone' | 'site' | null =>
    phoneOffline() ? 'phone' : lastOnline.current === false ? 'site' : null;

  /** B269: offline known, a WebView about to load its page again takes it from the saved copies (Android). */
  const savedIfOffline = () => {
    if (!SAVED_COPIES || viewRef.current.source === 'saved' || offlineNow() === null) return;
    viewRef.current = { source: 'saved', failed: false };
    setView(viewRef.current);
    void problemOf(false).then(setProblem);
  };

  /**
   * B269: the first load of a WebView made to show a saved copy failed: asked once more in the same WebView, which
   * has read saved copies since it was made (a reload in cache mode reads the copy).
   */
  const retryFromSaved = (url: string) => {
    stopRetry();
    retryTimer.current = setTimeout(() => {
      retryTimer.current = null;
      if (viewRef.current.source !== 'saved' || current.current !== url) return;
      offlineLog('retry', url, logTag());
      ref.current?.reload();
    }, SAVED_RETRY_MS);
  };

  function clearServerError() {
    serverErrorUrl.current = null;
    setServerError(false);
  }

  /** Applies an offline event (packages/shared/src/appWeb.ts nextOfflineView). */
  const step = (event: OfflineEvent, url: string = current.current) => {
    const next = nextOfflineView(viewRef.current, event, SAVED_COPIES);
    viewRef.current = next.view;
    setView(next.view);
    if (next.reopen) reopen(url, event);
  };

  // A page of the tab's list was chosen (or chosen again): open it, keeping the history.
  const first = useRef(true);
  useEffect(() => {
    if (first.current) {
      first.current = false;
      return;
    }
    const target = pageUrl(path, locale);
    clearServerError();
    stopRetry();
    retrySaved.current = false;
    // The panel goes. B269: offline known, the page opens straight from its saved copy (cache mode set with the new
    // address, in the WebView on screen), never first from the network (packages/shared/src/appWeb.ts choosePage).
    const before = viewRef.current;
    const offline = offlineNow();
    const choice = choosePage(before, {
      same: target === current.current && (before.failed || loaded.current),
      offline: offline !== null,
      savedCopies: SAVED_COPIES,
    });
    offlineLog(
      'choose',
      target,
      `action=${choice.action} offline=${offline ?? 'no'} ${logTag()} next=${webCacheMode(choice.view.source)}`,
    );
    if (choice.view.source !== before.source || choice.view.failed !== before.failed) {
      viewRef.current = choice.view;
      setView(choice.view);
      if (choice.view.source === 'saved' && before.source !== 'saved') void problemOf(false).then(setProblem);
    }
    if (choice.action === 'reopen') reopen(target, 'choose');
    else if (choice.action === 'reload') ref.current?.reload();
    else {
      // B254: the app opens the page itself (the WebView's loadUrl, through a new source), never by the page's
      // script: Android's WebView skips on back a page that changed address by script without a tap in it, so the
      // page before was lost and back left the tab. A new number loads it even when the source's address is the same.
      current.current = target;
      setUri(target);
      setOpened((n) => n + 1);
    }
    // Only a new choice re-opens the page (not a language change or a reload).
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [path, nonce]);

  // Released to save memory, now on screen again: a new WebView at the last address (in the app's language).
  const wasLive = useRef(live);
  useEffect(() => {
    if (wasLive.current === live) return;
    wasLive.current = live;
    if (live) {
      // B269: offline known, it opens from the saved copy at once (not first from the network).
      savedIfOffline();
      reopen(withLang(current.current, locale), 'return');
    }
    // Only the change from released to alive opens the page.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [live]);

  // The app's language changed: the same page again in the new language.
  const lastLocale = useRef(locale);
  useEffect(() => {
    if (lastLocale.current === locale) return;
    lastLocale.current = locale;
    setUri(withLang(current.current, locale));
  }, [locale]);

  // The saved pages and cookies were cleared (a member signed out): a new WebView, without history, at the tab's page.
  useEffect(() => {
    if (lastEpoch.current === webEpoch) return;
    lastEpoch.current = webEpoch;
    viewRef.current = ONLINE_VIEW;
    setView(ONLINE_VIEW);
    savedInBackground.current = [];
    resavedAt.current.clear();
    fullLoads.current = [];
    reopen(pageUrl(path, locale), 'cleared');
    // Only a new clearing starts again.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [webEpoch]);

  /** Stops a page waiting to be loaded in the background, and a background load still running. */
  function stopSaving() {
    if (saveTimer.current) clearTimeout(saveTimer.current);
    saveTimer.current = null;
    ref.current?.injectJavaScript(STOP_SAVE_SCRIPT);
  }

  // The member's data is being cleared (a member signed out, part 3): no page is loaded in the background now, and a
  // load still running stops (its answer could be a member page saved after the clearing).
  useEffect(() => {
    clearingRef.current = clearing;
    if (clearing) stopSaving();
  }, [clearing]);

  // Timers end with the screen.
  useEffect(
    () => () => {
      if (saveTimer.current) clearTimeout(saveTimer.current);
      if (shareWait.current) clearTimeout(shareWait.current);
      if (retryTimer.current) clearTimeout(retryTimer.current);
    },
    [],
  );

  /**
   * The page changed without loading (`url`; `documentUrl`: the address it was loaded at): once it has stayed on
   * screen SAVE_DELAY_MS, its full address is loaded once in the background so that it has a saved copy for offline
   * (Android; not while a saved copy is shown or the page failed, not while member data is cleared).
   */
  const scheduleSave = (documentUrl: string, url: string, afterVisit: boolean) => {
    if (!SAVED_COPIES) return;
    if (saveTimer.current) clearTimeout(saveTimer.current);
    saveTimer.current = setTimeout(() => {
      saveTimer.current = null;
      const shown = viewRef.current;
      if (clearingRef.current || shown.source !== 'network' || shown.failed || current.current !== url) return;
      const saved = new Set(savedInBackground.current);
      const target = pageToSave(SITE_URL, documentUrl, url, lastLocale.current, saved, afterVisit);
      if (!target || !ref.current) return;
      if (afterVisit) {
        // B269: saved again after the website's own request, at most once per RESAVE_GAP_MS for the same address.
        const now = Date.now();
        if (!resaveDue(resavedAt.current.get(target), now)) return;
        resavedAt.current.set(target, now);
        if (resavedAt.current.size > MAX_SAVED_IN_BACKGROUND) resavedAt.current.clear();
      }
      if (!saved.has(target))
        savedInBackground.current = [...savedInBackground.current, target].slice(-MAX_SAVED_IN_BACKGROUND);
      offlineLog('save', target, `visit=${afterVisit} ${logTag()}`);
      ref.current.injectJavaScript(saveScript(target));
    }, SAVE_DELAY_MS);
  };

  /** Share: asks the page for its address and title; without an answer in time (or no page), the last address known. */
  const shareNow = () => {
    if (shareWait.current) return;
    const fallback = () => {
      shareWait.current = null;
      sharePage(current.current, null);
    };
    if (!ref.current || !loaded.current || viewRef.current.failed) {
      fallback();
      return;
    }
    shareWait.current = setTimeout(fallback, SHARE_WAIT_MS);
    ref.current.injectJavaScript(SHARE_SCRIPT);
  };

  /** Tells the header's Share button the page on screen (only while this screen is on screen). */
  const publishShare = () => {
    if (!focused.current) return;
    setShareTarget(owner, { address: current.current, path: sitePath(SITE_URL, current.current), share: shareNow });
  };

  useFocusEffect(
    useCallback(() => {
      focused.current = true;
      publishShare();
      return () => {
        focused.current = false;
        clearShareTarget(owner);
      };
      // publishShare only reads refs.
      // eslint-disable-next-line react-hooks/exhaustive-deps
    }, [owner]),
  );

  // The website answers the app again after failing to: pages load normally again (saved copy or panel replaced).
  useEffect(() => {
    const was = lastOnline.current;
    lastOnline.current = online;
    if (online === true && was === false) step('back-online');
    // Only the change from offline to online counts.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [online]);

  // Signed in or out in another screen: this page shows the member's state again. B269: no answer (offline) is no
  // change, and a saved copy or the offline panel loads again when the website answers (back-online), not now.
  const knownSignedIn = useRef<boolean | null>(badge ? badge.signedIn : null);
  useEffect(() => {
    const next = memberReload(knownSignedIn.current, badge, viewRef.current);
    knownSignedIn.current = next.known;
    if (!next.reload) return;
    stopSaving();
    ref.current?.reload();
  }, [badge]);

  // Android's back button: back in the page's history first, then the tab or screen goes back.
  useFocusEffect(
    useCallback(() => {
      const sub = BackHandler.addEventListener('hardwareBackPress', () => {
        if (!canGoBack.current || failed) return false;
        ref.current?.goBack();
        return true;
      });
      return () => sub.remove();
    }, [failed]),
  );

  const goHome = useCallback(() => {
    if (leftHome.current) return;
    leftHome.current = true;
    refreshSoon();
    onSiteHome();
    // The tab stays usable when the member comes back to it.
    setTimeout(() => {
      leftHome.current = false;
    }, 1000);
  }, [onSiteHome, refreshSoon]);

  /** A new address in the page (a load, or a change without reload). The website's Home is the app's own screen. */
  const onUrl = (url: string) => {
    const inside = sitePath(SITE_URL, url);
    if (inside === null) return;
    current.current = url;
    if (inside === '/') {
      ref.current?.stopLoading();
      if (canGoBack.current) ref.current?.goBack();
      goHome();
      return;
    }
    publishShare();
    onPathChange?.(inside);
  };

  const onNavigation = (nav: WebViewNavigation) => {
    canGoBack.current = nav.canGoBack;
    if (nav.url && nav.url !== 'about:blank') onUrl(nav.url);
  };

  /**
   * A page's own script ran (its first address message): the page really loaded (no second try needed). B269
   * diagnostics: while pages load normally, the cache is asked whether the pages this screen loaded before still have a
   * usable saved copy (cache only, never the network).
   */
  const noteDocument = (documentUrl: string) => {
    retrySaved.current = false;
    if (probedDoc.current === documentUrl) return;
    probedDoc.current = documentUrl;
    if (!SAVED_COPIES || sitePath(SITE_URL, documentUrl) === null) return;
    // The address exactly as loaded (the cache's key), without its #part.
    const doc = documentUrl.replace(/#.*$/, '');
    fullLoads.current = [...fullLoads.current.filter((u) => u !== doc), doc].slice(-MAX_PROBED);
    if (viewRef.current.source !== 'network' || !ref.current) return;
    const background = savedInBackground.current.slice(-2).filter((u) => !fullLoads.current.includes(u));
    ref.current.injectJavaScript(probeScript([...fullLoads.current, ...background]));
  };

  const onMessage = (event: WebViewMessageEvent) => {
    let data: unknown;
    try {
      data = JSON.parse(event.nativeEvent.data);
    } catch {
      return;
    }
    if (!data || typeof data !== 'object') return;
    const d = data as {
      type?: unknown;
      name?: unknown;
      text?: unknown;
      data?: unknown;
      mime?: unknown;
      url?: unknown;
      doc?: unknown;
      title?: unknown;
      visit?: unknown;
      urls?: unknown;
      status?: unknown;
    };
    if (d.type === 'path' && typeof d.url === 'string') {
      onUrl(d.url);
      if (typeof d.doc === 'string') {
        noteDocument(d.doc);
        scheduleSave(d.doc, d.url, d.visit === true);
      }
      return;
    }
    if (d.type === 'probe' && Array.isArray(d.urls) && Array.isArray(d.status)) {
      const status = d.status;
      d.urls.slice(0, MAX_PROBED + 2).forEach((u, i) => {
        if (typeof u === 'string') offlineLog('probe', u, `cached=${status[i] === 200 ? 'yes' : 'no'} status=${Number(status[i]) || 0} ${logTag()}`);
      });
      return;
    }
    if (d.type === 'share') {
      // Only the answer to the app's own question (SHARE_SCRIPT).
      if (!shareWait.current) return;
      clearTimeout(shareWait.current);
      shareWait.current = null;
      const url = typeof d.url === 'string' && sitePath(SITE_URL, d.url) !== null ? d.url : current.current;
      sharePage(url, d.title);
      return;
    }
    if (d.type !== 'download') return;
    const title = typeof d.name === 'string' ? d.name.slice(0, 100) : 'contactfoot.txt';
    if (typeof d.data === 'string' && d.data.length <= MAX_SHARE_CHARS) {
      void shareFile(d.data, title, typeof d.mime === 'string' ? d.mime : '');
      return;
    }
    if (typeof d.text !== 'string' || d.text.length > MAX_SHARE_CHARS) return;
    void Share.share({ message: d.text, title }).catch(() => undefined);
  };

  return (
    <View style={[styles.fill, { backgroundColor: colors.page }]}>
      {showsSavedCopyBar(view) ? (
        <View
          accessibilityLiveRegion="polite"
          style={[styles.offlineBar, { backgroundColor: colors.soft, borderBottomColor: colors.line }]}>
          <FontText style={[styles.offlineText, { color: colors.ink }]}>{t(SAVED_COPY_TEXT[problem])}</FontText>
          <TextLink label={t('app.retry')} onPress={() => step('retry')} />
        </View>
      ) : null}
      {live ? (
        <AppWebView
          key={`${webEpoch}-${mount}`}
          ref={ref}
          source={opened ? { uri, headers: { [OPENED_HEADER]: String(opened) } } : { uri }}
          cacheMode={webCacheMode(view.source)}
          nativeConfig={NATIVE_CONFIG}
          style={[styles.fill, { backgroundColor: colors.page }]}
          applicationNameForUserAgent={APP_USER_AGENT_MARKER}
          sharedCookiesEnabled
          thirdPartyCookiesEnabled={false}
          domStorageEnabled
          javaScriptEnabled
          originWhitelist={['*']}
          setSupportMultipleWindows={false}
          allowsBackForwardNavigationGestures
          allowsInlineMediaPlayback
          allowFileAccess={false}
          webviewDebuggingEnabled={__DEV__}
          injectedJavaScriptBeforeContentLoaded={DOWNLOAD_BRIDGE}
          injectedJavaScript={injectOnLoad}
          onShouldStartLoadWithRequest={(req) => {
            // Frames inside a page (a video player…) load as the page wants.
            if (req.isTopFrame === false) return true;
            const action = linkAction(SITE_URL, req.url);
            if (action === 'inside') return true;
            if (action === 'site') {
              if (sitePath(SITE_URL, req.url) === '/') {
                goHome();
                return false;
              }
              return true;
            }
            openOutside(req.url);
            return false;
          }}
          onNavigationStateChange={onNavigation}
          onLoadStart={({ nativeEvent }) => {
            offlineLog('start', nativeEvent.url, logTag());
            // Another page loads: the server error panel of the page before goes.
            if (serverErrorUrl.current !== null && nativeEvent.url !== serverErrorUrl.current) clearServerError();
            setProgress((p) => (p >= 1 ? 0.05 : p));
          }}
          onHttpError={({ nativeEvent }) => {
            // The page itself (not its images) answered with a server error: "not available right now" + Try again.
            if (!isServerError(nativeEvent.statusCode)) return;
            serverErrorUrl.current = nativeEvent.url;
            setServerError(true);
          }}
          onLoadProgress={({ nativeEvent }) => setProgress(nativeEvent.progress)}
          onLoadEnd={() => {
            setProgress(1);
            loaded.current = true;
            refreshSoon();
          }}
          onLoad={({ nativeEvent }) => {
            // Android also sends this just before a failure (then an "error" line follows).
            offlineLog('finish', nativeEvent.url, logTag());
            step('loaded');
          }}
          onError={({ nativeEvent }) => {
            // The saved copy of the page that failed (a page of the website), else of the page on screen.
            const failedUrl =
              nativeEvent.url && sitePath(SITE_URL, nativeEvent.url) !== null ? nativeEvent.url : current.current;
            offlineLog(
              'error',
              failedUrl,
              `code=${nativeEvent.code} ${String(nativeEvent.description).replace(/\s+/g, '_').slice(0, 60)} ${logTag()}`,
            );
            // B269: the first load of a WebView made to show a saved copy failed: one more try in it (a reload).
            const retry = viewRef.current.source === 'saved' && retrySaved.current;
            retrySaved.current = false;
            // The text depends on the phone's network (read first, so the panel shows the right one at once).
            void problemOf(false).then((p) => {
              setProblem(p);
              step('load-error', failedUrl);
              if (retry) retryFromSaved(failedUrl);
            });
            // Tells the app it is offline, so it notices when the network comes back.
            void refresh();
          }}
          onRenderProcessGone={({ nativeEvent }) => {
            // Android: the page's process is gone, so this WebView can't be used again: a new one at the same address.
            // Killed by the system (not a crash) = low memory: the WebViews not on screen are released too.
            if (!nativeEvent.didCrash) releaseHiddenWebViews();
            savedIfOffline();
            reopen(withLang(current.current, locale), 'process-gone');
          }}
          onContentProcessDidTerminate={() => {
            // iPhone: the page's process ended (most often for memory): release the others, reload this one.
            releaseHiddenWebViews();
            ref.current?.reload();
          }}
          onFileDownload={({ nativeEvent }) => openOutside(nativeEvent.downloadUrl)}
          onMessage={onMessage}
        />
      ) : null}

      {progress > 0 && progress < 1 ? (
        <View
          accessibilityRole="progressbar"
          accessibilityLabel={t('app.loading')}
          accessibilityValue={{ min: 0, max: 100, now: Math.round(progress * 100) }}
          style={[styles.track, { backgroundColor: colors.soft }]}>
          <View style={[styles.bar, { width: `${Math.max(5, Math.round(progress * 100))}%` }]} />
        </View>
      ) : null}

      {failed || serverError ? (
        <View style={[styles.cover, { backgroundColor: colors.page }]}>
          <Panel style={{ gap: 12, borderColor: Brand.alert }}>
            <AppText accessibilityRole="alert">{t(LOAD_PROBLEM_TEXT[failed ? problem : 'unavailable'])}</AppText>
            <Button
              label={t('app.retry')}
              onPress={() => {
                if (failed) {
                  step('retry');
                  return;
                }
                clearServerError();
                ref.current?.reload();
              }}
            />
          </Panel>
        </View>
      ) : null}

      {coverText ? (
        <View style={[styles.cover, styles.center, { backgroundColor: colors.page }]}>
          <ActivityIndicator color={colors.accent} size="large" />
          <AppText accessibilityLiveRegion="polite">{coverText}</AppText>
        </View>
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  fill: { flex: 1 },
  track: { position: 'absolute', top: 0, left: 0, right: 0, height: 3 },
  bar: { height: 3, backgroundColor: Brand.sun },
  cover: { ...StyleSheet.absoluteFill, padding: Spacing.three, justifyContent: 'center' },
  offlineBar: {
    flexDirection: 'row',
    alignItems: 'center',
    gap: Spacing.two,
    paddingHorizontal: Spacing.three,
    borderBottomWidth: 1,
  },
  offlineText: { flex: 1, fontSize: 13, fontWeight: '600', paddingVertical: 6 },
  center: { alignItems: 'center', gap: 12 },
});
