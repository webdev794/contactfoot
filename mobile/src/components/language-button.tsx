// Header button that opens the language picker, showing the current language (as the website's header).

import { useRouter } from 'expo-router';
import { Pressable, StyleSheet } from 'react-native';

import { FontText } from '@/components/ui';
import { Brand, MinTouch } from '@/constants/theme';
import { useI18n } from '@/lib/i18n';

export function LanguageButton() {
  const { locale, t } = useI18n();
  const router = useRouter();
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityLabel={`${t('header.language')}: ${locale.toUpperCase()}`}
      onPress={() => router.push('/language')}
      style={({ pressed }) => [styles.button, pressed && { opacity: 0.8 }]}>
      <FontText style={styles.text}>{locale.toUpperCase()}</FontText>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  button: {
    minWidth: MinTouch,
    minHeight: MinTouch,
    marginHorizontal: 12,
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
