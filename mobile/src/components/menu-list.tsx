// A menu group of the website (My space, Network, Football, Data) as a list of its pages, each with the "All services"
// card subtitle of the Home page.

import type { PageId } from '@shared/nav';
import { useRouter } from 'expo-router';
import { Pressable, StyleSheet, View } from 'react-native';

import { AppText } from '@/components/ui';
import { MinTouch, Radius, Spacing } from '@/constants/theme';
import { useColors } from '@/hooks/use-colors';
import { useT } from '@/lib/i18n';
import { openPage } from '@/lib/pages';

export function MenuList({ title, pages }: { title: string; pages: PageId[] }) {
  const t = useT();
  const colors = useColors();
  const router = useRouter();
  return (
    <View style={{ gap: Spacing.two }}>
      <AppText variant="heading" accessibilityRole="header">
        {title}
      </AppText>
      <View style={[styles.list, { borderColor: colors.line, backgroundColor: colors.card }]}>
        {pages.map((id, i) => (
          <Pressable
            key={id}
            accessibilityRole="link"
            onPress={() => openPage(router, id)}
            style={({ pressed }) => [
              styles.row,
              i > 0 && { borderTopWidth: 1, borderTopColor: colors.line },
              pressed && { backgroundColor: colors.soft },
            ]}>
            <AppText style={styles.label}>{t(`nav.${id}`)}</AppText>
            <AppText variant="small" mute>
              {t(`services.${id}`)}
            </AppText>
          </Pressable>
        ))}
      </View>
    </View>
  );
}

const styles = StyleSheet.create({
  list: { borderWidth: 1, borderRadius: Radius.panel, overflow: 'hidden' },
  row: { minHeight: MinTouch, paddingHorizontal: Spacing.three, paddingVertical: 10, justifyContent: 'center' },
  label: { fontWeight: '600' },
});
