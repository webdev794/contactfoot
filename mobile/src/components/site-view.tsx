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
// - hands "Copy my data" (a JSON file the page makes in the browser) to the phone's share sheet, and other downloads to
//   Android's download manager or, on iPhone, to the browser.
// The browser version (Expo web, for testing) is site-view.web.tsx.

import {
  APP_USER_AGENT_MARKER,
  linkAction,
  nextOfflineView,
  ONLINE_VIEW,
  showsSavedCopyBar,
  sitePath,
  webCacheMode,
  withLang,
  type OfflineEvent,
  type OfflineView,
} from '@shared/appWeb';
import { isServerError, LOAD_PROBLEM_TEXT, SAVED_COPY_TEXT, type LoadProblem } from '@shared/appUi';
import { useFocusEffect } from 'expo-router';
import { useCallback, useEffect, useRef, useState, type ComponentType, type Ref } from 'react';
import { ActivityIndicator, BackHandler, Linking, Platform, Share, StyleSheet, View } from 'react-native';
import { WebView, type WebViewMessageEvent, type WebViewNavigation, type WebViewProps } from 'react-native-webview';

import type { SiteViewProps } from '@/components/site-view-props';
import { AppText, Button, FontText, Panel, TextLink } from '@/components/ui';
import { Brand, Spacing } from '@/constants/theme';
import { useColors } from '@/hooks/use-colors';
import { useAccount } from '@/lib/account';
import { pageUrl, SITE_URL } from '@/lib/config';
import { useI18n } from '@/lib/i18n';
import { problemOf } from '@/lib/network';
import { openWebsite } from '@/lib/pages';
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
    var r = new FileReader();
    r.onload = function () {
      window.ReactNativeWebView.postMessage(JSON.stringify({ type: 'download', name: String(a.download || 'contactfoot.txt'), text: String(r.result) }));
    };
    r.readAsText(b);
    return true;
  }
  // The website changes pages without reloading (Inertia: history.pushState): tell the app each new address.
  function moved() {
    if (window.ReactNativeWebView) window.ReactNativeWebView.postMessage(JSON.stringify({ type: 'path', url: String(location.href) }));
  }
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

/** Opens an address outside the app: other websites in the browser, other links (tel:, mailto:…) in their app. */
function openOutside(url: string) {
  if (/^https?:\/\//i.test(url)) openWebsite(url);
  else void Linking.openURL(url).catch(() => undefined);
}

export function SiteView({ path, nonce = 0, onPathChange, onSiteHome, injectOnLoad, coverText }: SiteViewProps) {
  const { t, locale } = useI18n();
  const colors = useColors();
  const { signedIn, refresh, refreshSoon, online, webEpoch } = useAccount();
  const ref = useRef<WebViewHandle>(null);
  const [uri, setUri] = useState(() => pageUrl(path, locale));
  const [progress, setProgress] = useState(0);
  const [view, setView] = useState<OfflineView>(ONLINE_VIEW);
  const viewRef = useRef<OfflineView>(ONLINE_VIEW);
  /** A new number opens the page in a new WebView (with the new cache mode, or without the old history). */
  const [mount, setMount] = useState(0);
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

  /** Opens an address in a new WebView (new cache mode, or a fresh start), without the old history. */
  const reopen = (url: string) => {
    clearServerError();
    canGoBack.current = false;
    loaded.current = false;
    current.current = url;
    setUri(url);
    setMount((m) => m + 1);
    setProgress(0.05);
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
    if (next.reopen) reopen(url);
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
    const failedBefore = viewRef.current.failed;
    if (failedBefore) {
      // The panel goes; the page loads from the same source (the network, or the saved copies while offline).
      viewRef.current = { source: viewRef.current.source, failed: false };
      setView(viewRef.current);
    }
    if (target === current.current && (failedBefore || loaded.current)) ref.current?.reload();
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
    if (live) reopen(withLang(current.current, locale));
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
  const lastEpoch = useRef(webEpoch);
  useEffect(() => {
    if (lastEpoch.current === webEpoch) return;
    lastEpoch.current = webEpoch;
    viewRef.current = ONLINE_VIEW;
    setView(ONLINE_VIEW);
    reopen(pageUrl(path, locale));
    // Only a new clearing starts again.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [webEpoch]);

  // The website answers the app again after failing to: pages load normally again (saved copy or panel replaced).
  const lastOnline = useRef(online);
  useEffect(() => {
    const was = lastOnline.current;
    lastOnline.current = online;
    if (online === true && was === false) step('back-online');
    // Only the change from offline to online counts.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [online]);

  // Signed in or out in another screen: this page shows the member's state again.
  const lastSignedIn = useRef(signedIn);
  useEffect(() => {
    if (lastSignedIn.current === signedIn) return;
    lastSignedIn.current = signedIn;
    ref.current?.reload();
  }, [signedIn]);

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
    onPathChange?.(inside);
  };

  const onNavigation = (nav: WebViewNavigation) => {
    canGoBack.current = nav.canGoBack;
    if (nav.url && nav.url !== 'about:blank') onUrl(nav.url);
  };

  const onMessage = (event: WebViewMessageEvent) => {
    let data: unknown;
    try {
      data = JSON.parse(event.nativeEvent.data);
    } catch {
      return;
    }
    if (!data || typeof data !== 'object') return;
    const d = data as { type?: unknown; name?: unknown; text?: unknown; url?: unknown };
    if (d.type === 'path' && typeof d.url === 'string') {
      onUrl(d.url);
      return;
    }
    if (d.type !== 'download' || typeof d.text !== 'string' || d.text.length > MAX_SHARE_CHARS) return;
    const title = typeof d.name === 'string' ? d.name.slice(0, 100) : 'contactfoot.txt';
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
          onLoad={() => step('loaded')}
          onError={({ nativeEvent }) => {
            // The saved copy of the page that failed (a page of the website), else of the page on screen.
            const failedUrl =
              nativeEvent.url && sitePath(SITE_URL, nativeEvent.url) !== null ? nativeEvent.url : current.current;
            // The text depends on the phone's network (read first, so the panel shows the right one at once).
            void problemOf(false).then((p) => {
              setProblem(p);
              step('load-error', failedUrl);
            });
            // Tells the app it is offline, so it notices when the network comes back.
            void refresh();
          }}
          onRenderProcessGone={({ nativeEvent }) => {
            // Android: the page's process is gone, so this WebView can't be used again: a new one at the same address.
            // Killed by the system (not a crash) = low memory: the WebViews not on screen are released too.
            if (!nativeEvent.didCrash) releaseHiddenWebViews();
            reopen(withLang(current.current, locale));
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
