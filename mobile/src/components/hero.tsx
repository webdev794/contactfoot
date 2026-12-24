// The website's green band under the header with the page title (prototype "hero"), and its headline numbers.

import type { ReactNode } from 'react';
import { StyleSheet, Text, View } from 'react-native';

import { AppText } from '@/components/ui';
import { Brand, Fonts, Spacing } from '@/constants/theme';

export function Hero({ title, subtitle, children }: { title: string; subtitle?: string; children?: ReactNode }) {
  return (
    <View style={styles.hero}>
      <AppText variant="title" accessibilityRole="header" style={styles.title}>
        {title}
      </AppText>
      {subtitle ? <AppText style={styles.subtitle}>{subtitle}</AppText> : null}
      {children}
    </View>
  );
}

export function HeroStat({ value, label }: { value: string; label: string }) {
  return (
    <View style={styles.stat}>
      <Text style={[styles.statValue, { fontFamily: Fonts.display }]}>{value}</Text>
      <Text style={[styles.statLabel, { fontFamily: Fonts.sans }]}>{label}</Text>
    </View>
  );
}

const styles = StyleSheet.create({
  hero: {
    backgroundColor: Brand.pitch,
    borderBottomWidth: 4,
    borderBottomColor: '#ffffff',
    paddingHorizontal: Spacing.three,
    paddingTop: Spacing.three,
    paddingBottom: 18,
    gap: 6,
  },
  title: { color: '#ffffff' },
  subtitle: { color: Brand.chalk },
  stat: { flexShrink: 1 },
  statValue: { color: Brand.sun, fontSize: 26, lineHeight: 28, fontWeight: '800' },
  statLabel: { color: Brand.chalk, fontSize: 13 },
});
