// Clears what the WebViews keep on the phone when a member who was signed in on it no longer is (sign-out, deleted
// account, ended session; lib/account.tsx decides, packages/shared/src/appWeb.ts memberDataStep): a hidden WebView
// in incognito mode removes every cookie and the saved pages (Android: CookieManager.removeAllCookies and the
// app-wide WebView cache), then its clearCache(true) empties the disk cache and stored data (also on iPhone, where
// the website's sign-out has already ended the session cookie). After that every WebView of the app starts again
// without its history (AccountProvider webEpoch), so the next person on the phone never sees the member's pages.
// The browser version (web-data-cleaner.web.tsx) does nothing: the browser keeps its own data.

import { useEffect, useRef, type ComponentType, type Ref } from 'react';
import { Platform, StyleSheet, View } from 'react-native';
import { WebView, type WebViewProps } from 'react-native-webview';

import { useAccount } from '@/lib/account';

/** The WebView's clearCache(includeDiskFiles) command (on its ref on Android and iPhone, not in its public type). */
type CleanerHandle = { clearCache?: (includeDiskFiles: boolean) => void };
const CleanerWebView = WebView as unknown as ComponentType<WebViewProps & { ref?: Ref<CleanerHandle> }>;

/** Longest wait for the hidden WebView; the WebViews then start again anyway. */
const MAX_WAIT_MS = 3000;

export function WebDataCleaner() {
  const { clearing, clearDone } = useAccount();
  const ref = useRef<CleanerHandle>(null);
  const done = useRef(false);

  useEffect(() => {
    if (!clearing) return;
    done.current = false;
    const timer = setTimeout(() => finish(), MAX_WAIT_MS);
    return () => clearTimeout(timer);
    // finish only reads refs and clearDone.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [clearing]);

  function finish() {
    if (done.current) return;
    done.current = true;
    clearDone();
  }

  if (!clearing) return null;
  return (
    <View
      style={styles.hidden}
      pointerEvents="none"
      accessibilityElementsHidden
      importantForAccessibility="no-hide-descendants">
      <CleanerWebView
        ref={ref}
        source={{ html: '<!doctype html><title>.</title>' }}
        incognito={Platform.OS === 'android'}
        cacheEnabled={false}
        javaScriptEnabled={false}
        style={styles.hidden}
        onLoadEnd={() => {
          ref.current?.clearCache?.(true);
          // Cookie removal runs in the background: give it a moment before the WebViews start again.
          setTimeout(() => finish(), 300);
        }}
      />
    </View>
  );
}

const styles = StyleSheet.create({
  hidden: { position: 'absolute', width: 1, height: 1, opacity: 0, top: 0, left: 0 },
});
