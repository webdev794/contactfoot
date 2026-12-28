// Header button that opens the language picker, showing the current language (as the website's header). Its side
// margins shrink on a small phone (part 6: headerLayout); the label grows with the phone's text size up to 1.4×.

import { HEADER } from '@shared/appUi';
import { useRouter } from 'expo-router';
import { Pressable, StyleSheet } from 'react-native';

import { FontText } from '@/components/ui';
import { Brand, MinTouch } from '@/constants/theme';
import { useI18n } from '@/lib/i18n';

export function LanguageButton({ margin = HEADER.languageMargin }: { margin?: number }) {
  const { locale, t } = useI18n();
  const router = useRouter();
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={`${t('header.language')}: ${locale.toUpperCase()}`}
      onPress={() => router.push('/language')}
      style={({ pressed }) => [styles.button, { marginHorizontal: margin }, pressed && { opacity: 0.8 }]}>
      <FontText style={styles.text} maxFontSizeMultiplier={HEADER.maxFontScale}>
        {locale.toUpperCase()}
      </FontText>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  button: {
    minWidth: MinTouch,
    minHeight: MinTouch,
    alignItems: 'center',
    justifyContent: 'center',
  },
  text: {
    color: Brand.onSun,
    backgroundColor: Brand.sun,
    fontWeight: '700',
    fontSize: 14,
    paddingHorizontal: 10,
    paddingVertical: 6,
    borderRadius: 8,
    overflow: 'hidden',
  },
});
