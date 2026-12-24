// A website page inside the app (phone app part 2, decisions.md 2026-12-24): a WebView that
// - tells the website it is the app (User-Agent "ContactfootApp/1": the site hides its own header and footer) and opens
//   pages in the app's language (?lang=);
// - keeps the website's session cookie between WebViews and app restarts (iPhone: sharedCookiesEnabled; Android: the
//   app-wide CookieManager), so the member stays signed in;
// - goes back in the page's history with Android's back button, then lets the tab or screen handle it;
// - shows a loading bar, and an error panel with "Try again" when the page can't be loaded (offline);
// - opens other websites in the phone's browser and phone / email / WhatsApp links in their app;
// - lets file inputs pick photos, videos and documents (camera permission in app.json);
// - hands "Copy my data" (a JSON file the page makes in the browser) to the phone's share sheet, and other downloads to
//   Android's download manager or, on iPhone, to the browser.
// The browser version (Expo web, for testing) is site-view.web.tsx.

import { APP_USER_AGENT_MARKER, linkAction, sitePath, withLang } from '@shared/appWeb';
import { useFocusEffect } from 'expo-router';
import { useCallback, useEffect, useRef, useState, type ComponentType, type Ref } from 'react';
import { ActivityIndicator, BackHandler, Linking, Share, StyleSheet, View } from 'react-native';
import { WebView, type WebViewMessageEvent, type WebViewNavigation, type WebViewProps } from 'react-native-webview';

import type { SiteViewProps } from '@/components/site-view-props';
import { AppText, Button, Panel } from '@/components/ui';
import { Brand, Spacing } from '@/constants/theme';
import { useColors } from '@/hooks/use-colors';
import { useAccount } from '@/lib/account';
import { pageUrl, SITE_URL } from '@/lib/config';
import { useI18n } from '@/lib/i18n';
import { openWebsite } from '@/lib/pages';

/** The WebView's methods the app uses. */
type WebViewHandle = Pick<WebView<object>, 'goBack' | 'reload' | 'stopLoading' | 'injectJavaScript'>;

// The package types its class as WebView<P = undefined> with props `WebViewProps & P`, which TypeScript reads as never.
const AppWebView = WebView as unknown as ComponentType<WebViewProps & { ref?: Ref<WebViewHandle> }>;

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
  const { signedIn, refreshSoon } = useAccount();
  const ref = useRef<WebViewHandle>(null);
  const [uri, setUri] = useState(() => pageUrl(path, locale));
  const [progress, setProgress] = useState(0);
  const [failed, setFailed] = useState(false);
  const canGoBack = useRef(false);
  const current = useRef(uri);
  const loaded = useRef(false);
  const leftHome = useRef(false);

  // A page of the tab's list was chosen (or chosen again): open it, keeping the history.
  const first = useRef(true);
  useEffect(() => {
    if (first.current) {
      first.current = false;
      return;
    }
    const target = pageUrl(path, locale);
    if (failed || !loaded.current) {
      setFailed(false);
      if (target === uri) ref.current?.reload();
      else {
        // A new page chosen in the tab's list while this one failed or is still loading: start it again.
        // eslint-disable-next-line react-hooks/set-state-in-effect
        setUri(target);
      }
    } else {
      ref.current?.injectJavaScript(`window.location.assign(${JSON.stringify(target)}); true;`);
    }
    // Only a new choice re-opens the page (not a language change or a reload).
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [path, nonce]);

  // The app's language changed: the same page again in the new language.
  const lastLocale = useRef(locale);
  useEffect(() => {
    if (lastLocale.current === locale) return;
    lastLocale.current = locale;
    setUri(withLang(current.current, locale));
  }, [locale]);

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
      <AppWebView
        ref={ref}
        source={{ uri }}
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
        onLoadStart={() => setProgress((p) => (p >= 1 ? 0.05 : p))}
        onLoadProgress={({ nativeEvent }) => setProgress(nativeEvent.progress)}
        onLoadEnd={() => {
          setProgress(1);
          loaded.current = true;
          refreshSoon();
        }}
        onLoad={() => setFailed(false)}
        onError={() => setFailed(true)}
        onRenderProcessGone={() => ref.current?.reload()}
        onContentProcessDidTerminate={() => ref.current?.reload()}
        onFileDownload={({ nativeEvent }) => openOutside(nativeEvent.downloadUrl)}
        onMessage={onMessage}
      />

      {progress > 0 && progress < 1 ? (
        <View
          accessibilityRole="progressbar"
          accessibilityLabel={t('app.loading')}
          accessibilityValue={{ min: 0, max: 100, now: Math.round(progress * 100) }}
          style={[styles.track, { backgroundColor: colors.soft }]}>
          <View style={[styles.bar, { width: `${Math.max(5, Math.round(progress * 100))}%` }]} />
        </View>
      ) : null}

      {failed ? (
        <View style={[styles.cover, { backgroundColor: colors.page }]}>
          <Panel style={{ gap: 12, borderColor: Brand.alert }}>
            <AppText accessibilityRole="alert">{t('app.load_error')}</AppText>
            <Button
              label={t('app.retry')}
              onPress={() => {
                setFailed(false);
                setProgress(0.05);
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
  center: { alignItems: 'center', gap: 12 },
});
