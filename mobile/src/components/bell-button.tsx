// Header bell for a signed-in member (as the website's header): the number of unread notifications from /app/badge;
// it opens the website's Notifications page in the app.

import { badgeText } from '@shared/appWeb';
import { useRouter } from 'expo-router';
import { SymbolView } from 'expo-symbols';
import { Pressable, StyleSheet, View } from 'react-native';

import { FontText } from '@/components/ui';
import { Brand, MinTouch } from '@/constants/theme';
import { useAccount } from '@/lib/account';
import { useI18n } from '@/lib/i18n';
import { openPage } from '@/lib/pages';

export function BellButton() {
  const { t, number } = useI18n();
  const { badge } = useAccount();
  const router = useRouter();
  if (!badge?.signedIn) return null;
  const count = badgeText(badge.bells);
  const label = count
    ? `${t('notifications.title')}, ${t('notifications.unread', { count: number(badge.bells) })}`
    : t('notifications.title');
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={label}
      onPress={() => openPage(router, 'notifications')}
      style={({ pressed }) => [styles.button, pressed && { opacity: 0.8 }]}>
      <SymbolView
        name={{ ios: 'bell.fill', android: 'notifications', web: 'notifications' }}
        tintColor="#ffffff"
        size={24}
      />
      {count ? (
        <View style={styles.badge} pointerEvents="none">
          <FontText style={styles.badgeText}>{count}</FontText>
        </View>
      ) : null}
    </Pressable>
  );
}

const styles = StyleSheet.create({
  button: { minWidth: MinTouch, minHeight: MinTouch, alignItems: 'center', justifyContent: 'center' },
  badge: {
    position: 'absolute',
    top: 4,
    end: 2,
    minWidth: 18,
    height: 18,
    borderRadius: 9,
    paddingHorizontal: 4,
    backgroundColor: Brand.alert,
    alignItems: 'center',
    justifyContent: 'center',
  },
  badgeText: { color: '#ffffff', fontSize: 11, fontWeight: '700' },
});
