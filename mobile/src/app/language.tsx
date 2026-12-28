// Language picker: the website's 8 languages by their own names; the choice is saved on the phone. Arabic is laid
// out right-to-left: on phones React Native reads the direction at start-up, so the app restarts by itself when the
// direction changes (lib/i18n.tsx); if it cannot, a message asks to close and reopen the app.

import { LOCALE_NAMES, LOCALES, localeDir } from '@shared/i18n';
import { useRouter } from 'expo-router';
import { Pressable, StyleSheet, View } from 'react-native';

import { AppText, Panel, Screen } from '@/components/ui';
import { Brand, MinTouch, Radius, Spacing } from '@/constants/theme';
import { useColors } from '@/hooks/use-colors';
import { useI18n } from '@/lib/i18n';

export default function LanguageScreen() {
  const { t, locale, setLocale, restartNeeded } = useI18n();
  const colors = useColors();
  const router = useRouter();
  return (
    <Screen>
      <View style={{ height: 2 }} />
      {restartNeeded ? (
        <Panel style={{ borderColor: Brand.sun }}>
          <AppText accessibilityRole="alert">{t('app.restart')}</AppText>
        </Panel>
      ) : null}
      <View accessibilityRole="radiogroup" style={[styles.list, { borderColor: colors.line, backgroundColor: colors.card }]}>
        {LOCALES.map((code, i) => {
          const selected = code === locale;
          return (
            <Pressable
              key={code}
              accessibilityRole="radio"
              accessibilityState={{ checked: selected }}
              accessibilityLanguage={code}
              onPress={() => {
                // Back to the screen before, unless the app restarts (or must be reopened) for the new direction.
                if (!setLocale(code) && router.canGoBack()) router.back();
              }}
              style={({ pressed }) => [
                styles.row,
                i > 0 && { borderTopWidth: 1, borderTopColor: colors.line },
                (selected || pressed) && { backgroundColor: colors.soft },
              ]}>
              <AppText style={[styles.name, { writingDirection: localeDir(code) }]}>{LOCALE_NAMES[code]}</AppText>
              {selected ? <View style={styles.dot} /> : null}
            </Pressable>
          );
        })}
      </View>
      <AppText variant="small" mute>
        {t('app.language_saved')}
      </AppText>
    </Screen>
  );
}

const styles = StyleSheet.create({
  list: { borderWidth: 1, borderRadius: Radius.panel, overflow: 'hidden' },
  row: {
    minHeight: MinTouch + 4,
    paddingHorizontal: Spacing.three,
    flexDirection: 'row',
    alignItems: 'center',
    justifyContent: 'space-between',
  },
  name: { fontSize: 17, fontWeight: '600' },
  dot: { width: 12, height: 12, borderRadius: 6, backgroundColor: Brand.sun },
});
