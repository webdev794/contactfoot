// Header Share button (phone app part 5, decisions.md 2026-12-28): shown when the page on screen may be shared
// (lib/share.ts); opens the phone's share sheet with the page's title and public address, e.g. to send an offer or a
// trial day to a friend on WhatsApp.

import { Pressable, StyleSheet } from 'react-native';

import { Icon } from '@/components/icon';
import { MinTouch } from '@/constants/theme';
import { useT } from '@/lib/i18n';
import { useShareTarget } from '@/lib/share';

export function ShareButton() {
  const t = useT();
  const target = useShareTarget();
  if (!target) return null;
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={t('app.share')}
      onPress={target.share}
      style={({ pressed }) => [styles.button, pressed && { opacity: 0.8 }]}>
      <Icon name="share" color="#ffffff" />
    </Pressable>
  );
}

const styles = StyleSheet.create({
  button: { minWidth: MinTouch, minHeight: MinTouch, alignItems: 'center', justifyContent: 'center' },
});
