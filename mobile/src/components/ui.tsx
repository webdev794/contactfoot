// Small building blocks in the website's style: text in the brand fonts, panels, buttons and the page scroller.

import type { ReactNode } from 'react';
import {
  Pressable,
  ScrollView,
  StyleSheet,
  Text,
  View,
  type RefreshControlProps,
  type StyleProp,
  type TextProps,
  type TextStyle,
  type ViewStyle,
} from 'react-native';

import { Brand, Fonts, MaxContentWidth, MinTouch, Radius, Spacing } from '@/constants/theme';
import { useColors } from '@/hooks/use-colors';

type Variant = 'body' | 'small' | 'title' | 'heading' | 'display';

const variants: Record<Variant, TextStyle> = {
  body: { fontSize: 16, lineHeight: 22 },
  small: { fontSize: 14, lineHeight: 19 },
  heading: { fontSize: 24, lineHeight: 28, fontWeight: '800', fontFamily: Fonts.display },
  title: { fontSize: 32, lineHeight: 36, fontWeight: '800', fontFamily: Fonts.display },
  display: { fontSize: 34, lineHeight: 36, fontWeight: '800', fontFamily: Fonts.display },
};

/** Text in the brand font and the theme's ink (or muted) colour. */
export function AppText({
  variant = 'body',
  mute,
  style,
  ...props
}: TextProps & { variant?: Variant; mute?: boolean }) {
  const colors = useColors();
  return (
    <Text
      {...props}
      style={[{ fontFamily: Fonts.sans, color: mute ? colors.mute : colors.ink }, variants[variant], style]}
    />
  );
}

/** A white (dark: deep green) card with the website's border and corners. */
export function Panel({ children, style }: { children: ReactNode; style?: StyleProp<ViewStyle> }) {
  const colors = useColors();
  return (
    <View style={[styles.panel, { backgroundColor: colors.card, borderColor: colors.line }, style]}>{children}</View>
  );
}

type ButtonKind = 'sun' | 'pitch' | 'outline';

/** The website's buttons: sun yellow (main action), pitch green, or outlined. At least 44 px high. */
export function Button({
  label,
  onPress,
  kind = 'sun',
  accessibilityHint,
}: {
  label: string;
  onPress: () => void;
  kind?: ButtonKind;
  accessibilityHint?: string;
}) {
  const colors = useColors();
  const look: Record<ButtonKind, { box: ViewStyle; text: TextStyle }> = {
    sun: { box: { backgroundColor: Brand.sun }, text: { color: Brand.onSun } },
    pitch: { box: { backgroundColor: Brand.pitch }, text: { color: '#ffffff' } },
    outline: { box: { borderWidth: 1, borderColor: colors.line }, text: { color: colors.ink } },
  };
  return (
    <Pressable
      accessibilityRole="button"
      accessibilityHint={accessibilityHint}
      onPress={onPress}
      style={({ pressed }) => [styles.button, look[kind].box, pressed && { opacity: 0.8 }]}>
      <Text style={[styles.buttonText, { fontFamily: Fonts.sans }, look[kind].text]}>{label}</Text>
    </Pressable>
  );
}

/** A link-looking button (green, underlined; sun yellow in dark mode). */
export function TextLink({ label, onPress }: { label: string; onPress: () => void }) {
  const colors = useColors();
  return (
    <Pressable accessibilityRole="link" onPress={onPress} style={styles.link}>
      <Text style={[styles.linkText, { color: colors.accent, fontFamily: Fonts.sans }]}>{label}</Text>
    </Pressable>
  );
}

/** Scrolling page on the theme's background, centred and limited in width on large screens. */
export function Screen({
  children,
  refreshControl,
}: {
  children: ReactNode;
  refreshControl?: React.ReactElement<RefreshControlProps>;
}) {
  const colors = useColors();
  return (
    <ScrollView
      style={{ backgroundColor: colors.page }}
      contentContainerStyle={styles.screen}
      refreshControl={refreshControl}>
      <View style={styles.inner}>{children}</View>
    </ScrollView>
  );
}

export const styles = StyleSheet.create({
  panel: {
    borderWidth: 1,
    borderRadius: Radius.panel,
    padding: 18,
  },
  button: {
    minHeight: MinTouch,
    borderRadius: Radius.button,
    paddingHorizontal: Spacing.three,
    paddingVertical: 10,
    alignItems: 'center',
    justifyContent: 'center',
  },
  buttonText: { fontSize: 16, fontWeight: '600', textAlign: 'center' },
  link: { minHeight: MinTouch, justifyContent: 'center', alignSelf: 'flex-start' },
  linkText: { fontSize: 15, fontWeight: '600', textDecorationLine: 'underline' },
  screen: { paddingBottom: Spacing.five },
  inner: { width: '100%', maxWidth: MaxContentWidth, alignSelf: 'center', paddingHorizontal: Spacing.three, gap: 18 },
});
