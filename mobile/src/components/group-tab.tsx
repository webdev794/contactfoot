// A tab for a website menu group (My space, Network): the group's pages as a row of buttons above one WebView, which
// keeps its history (Android's back button goes back in it). The member's role from /app/badge adds My posted offers
// (clubs, academies) and Administration (admins), as the website's menu. Messages shows the unread count.
// Opened from elsewhere (Home's "All services", Next steps) with ?page=<page id>&n=<a new number each time>, or by a
// Contactfoot link (part 5, lib/links.ts) with ?open=<website address>&n=… (that exact address, e.g. a conversation).

import { badgeText, bestPagePath } from '@shared/appWeb';
import { pageById, type MenuGroupId, type PageId } from '@shared/nav';
import { useLocalSearchParams, useRouter } from 'expo-router';
import { useEffect, useMemo, useRef, useState } from 'react';
import { Pressable, ScrollView, StyleSheet, View } from 'react-native';

import { SiteView } from '@/components/site-view';
import { FontText } from '@/components/ui';
import { Brand, MinTouch, Spacing } from '@/constants/theme';
import { useColors } from '@/hooks/use-colors';
import { useAccount } from '@/lib/account';
import { useI18n } from '@/lib/i18n';
import { openParam } from '@/lib/links';
import { groupPages } from '@/lib/pages';

export function GroupTab({ group }: { group: MenuGroupId }) {
  const { t } = useI18n();
  const colors = useColors();
  const router = useRouter();
  const { role, badge } = useAccount();
  const { page, open, n } = useLocalSearchParams<{ page?: string; open?: string; n?: string }>();
  const pages = useMemo(() => groupPages(group, role), [group, role]);
  const paths = useMemo(() => pages.map((id) => pageById(id).path), [pages]);

  // Clubs see My posted offers first (as the website's menu); players their passport.
  const first = pages.find((id) => id !== 'admin') ?? pages[0];
  const [target, setTarget] = useState<{ path: string; n: number }>(() => ({
    path: openParam(open) ?? pageById(pages.includes(page as PageId) ? (page as PageId) : first).path,
    n: 0,
  }));
  const [current, setCurrent] = useState<string | null>(target.path);
  /** The ?n= already opened (the first one by the initial state: the page loads once). */
  const openedN = useRef(n);

  // Opened again with another page (Home's "All services", a link of the app).
  useEffect(() => {
    if (openedN.current === n) return;
    openedN.current = n;
    // A new ?open= (a Contactfoot link) or ?page= from the router (outside this screen) opens that page.
    const linked = openParam(open);
    // eslint-disable-next-line react-hooks/set-state-in-effect
    if (linked) setTarget((prev) => ({ path: linked, n: prev.n + 1 }));
    else if (page && pages.includes(page as PageId)) setTarget((prev) => ({ path: pageById(page as PageId).path, n: prev.n + 1 }));
    // Only a new ?page= opens a page; the list changing with the role keeps the open page.
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [page, open, n]);

  const selected = current ? bestPagePath(current.replace(/[?#].*$/, ''), paths) : null;
  const unread = badge?.signedIn ? badgeText(badge.messages) : '';

  return (
    <View style={{ flex: 1, backgroundColor: colors.page }}>
      <ScrollView
        horizontal
        showsHorizontalScrollIndicator={false}
        accessibilityRole="tablist"
        style={[styles.bar, { backgroundColor: colors.card, borderBottomColor: colors.line }]}
        contentContainerStyle={styles.barInner}>
        {pages.map((id) => {
          const on = selected === pageById(id).path;
          const count = id === 'messages' ? unread : '';
          return (
            <Pressable
              key={id}
              accessibilityRole="tab"
              accessibilityState={{ selected: on }}
              aria-selected={on}
              accessibilityLabel={count ? `${t(`nav.${id}`)}: ${count}` : t(`nav.${id}`)}
              onPress={() => setTarget((prev) => ({ path: pageById(id).path, n: prev.n + 1 }))}
              style={({ pressed }) => [
                styles.chip,
                { borderColor: on ? Brand.pitch2 : colors.line },
                on && { backgroundColor: Brand.pitch },
                pressed && !on && { backgroundColor: colors.soft },
              ]}>
              <FontText style={[styles.chipText, { color: on ? '#ffffff' : colors.ink }]}>
                {t(`nav.${id}`)}
              </FontText>
              {count ? (
                <View style={styles.count}>
                  <FontText style={styles.countText}>{count}</FontText>
                </View>
              ) : null}
            </Pressable>
          );
        })}
      </ScrollView>
      <SiteView
        path={target.path}
        nonce={target.n}
        onPathChange={setCurrent}
        onSiteHome={() => router.navigate('/')}
      />
    </View>
  );
}

const styles = StyleSheet.create({
  bar: { flexGrow: 0, borderBottomWidth: 1 },
  barInner: { paddingHorizontal: Spacing.two, paddingVertical: 6, gap: 6 },
  chip: {
    minHeight: MinTouch,
    paddingHorizontal: 14,
    borderWidth: 1,
    borderRadius: 999,
    flexDirection: 'row',
    alignItems: 'center',
    gap: 6,
  },
  chipText: { fontSize: 15, fontWeight: '600' },
  count: {
    minWidth: 20,
    height: 20,
    borderRadius: 10,
    paddingHorizontal: 5,
    backgroundColor: Brand.alert,
    alignItems: 'center',
    justifyContent: 'center',
  },
  countText: { color: '#ffffff', fontSize: 12, fontWeight: '700' },
});
