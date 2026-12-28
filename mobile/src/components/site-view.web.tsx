// Browser version of SiteView (Expo web, for testing the app's frame and navigation in a browser): the website page in
// an <iframe>, in the app's language, with the same loading bar. A browser can't read or steer a page of another site
// inside a frame, so here there is no page history, no Home detection and no badge; and the browser sends no
// "ContactfootApp/1" marker, so the website shows its own header unless the browser's User-Agent is set to include it
// (mobile/README.md, "Run in a browser"). Share (part 5) shares the page chosen in the app (the frame's own links can't
// be read).

import { sitePath } from '@shared/appWeb';
import { useFocusEffect } from 'expo-router';
import { createElement, useCallback, useEffect, useId, useRef, useState } from 'react';
import { StyleSheet, View } from 'react-native';

import type { SiteViewProps } from '@/components/site-view-props';
import { AppText } from '@/components/ui';
import { Brand, Spacing } from '@/constants/theme';
import { useColors } from '@/hooks/use-colors';
import { pageUrl, SITE_URL } from '@/lib/config';
import { useI18n } from '@/lib/i18n';
import { clearShareTarget, setShareTarget, sharePage } from '@/lib/share';

export function SiteView({ path, nonce = 0, onPathChange, coverText }: SiteViewProps) {
  const { t, locale } = useI18n();
  const colors = useColors();
  const src = pageUrl(path, locale);
  const [loading, setLoading] = useState(true);
  const owner = useId();

  // Share: the page chosen in the app, while this screen is on screen.
  useFocusEffect(
    useCallback(() => {
      setShareTarget(owner, { address: src, path: sitePath(SITE_URL, src), share: () => sharePage(src, null) });
      return () => clearShareTarget(owner);
    }, [owner, src]),
  );
  // A new choice of the same page (nonce) loads it again: a new frame.
  const key = `${src}#${nonce}`;
  const lastKey = useRef(key);
  useEffect(() => {
    if (lastKey.current !== key) {
      lastKey.current = key;
      setLoading(true);
    }
  }, [key]);

  // The frame can't report the pages its links open (another site): the page chosen in the tab's list is the one
  // marked there (B252).
  useEffect(() => {
    onPathChange?.(path);
    // Only a new choice counts, not a new callback.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [path, nonce]);

  return (
    <View style={[styles.fill, { backgroundColor: colors.page }]}>
      {createElement('iframe', {
        key,
        src,
        title: t('app.loading'),
        onLoad: () => setLoading(false),
        style: { border: 0, width: '100%', height: '100%', flex: 1, backgroundColor: colors.page },
        allow: 'camera; microphone; clipboard-write; fullscreen',
      })}
      {loading ? (
        <View
          accessibilityRole="progressbar"
          accessibilityLabel={t('app.loading')}
          style={[styles.track, { backgroundColor: colors.soft }]}>
          <View style={styles.bar} />
        </View>
      ) : null}
      {coverText ? (
        <View style={[styles.cover, { backgroundColor: colors.page }]}>
          <AppText>{coverText}</AppText>
        </View>
      ) : null}
    </View>
  );
}

const styles = StyleSheet.create({
  fill: { flex: 1 },
  track: { position: 'absolute', top: 0, left: 0, right: 0, height: 3 },
  bar: { height: 3, width: '40%', backgroundColor: Brand.sun },
  cover: { ...StyleSheet.absoluteFill, padding: Spacing.three, alignItems: 'center', justifyContent: 'center' },
});
