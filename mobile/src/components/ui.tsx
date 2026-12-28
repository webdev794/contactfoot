// Small building blocks in the website's style: text in the brand fonts, panels, buttons and the page scroller.
// Every brand text goes through FontText, which picks the bundled Barlow file of the weight on phones (lib/fonts.tsx).

import type { ReactNode } from 'react';
import {
  Pressable,
  ScrollView,
  StyleSheet,
  Text,
  View,
  type ColorValue,
  type RefreshControlProps,
  type StyleProp,
  type TextProps,
  type TextStyle,
  type ViewStyle,
} from 'react-native';

import { Brand, Fonts, MaxContentWidth, MinTouch, Radius, Spacing, headerStyle } from '@/constants/theme';
import { useColors } from '@/hooks/use-colors';
import { useBrandFont } from '@/lib/fonts';

type Variant = 'body' | 'small' | 'title' | 'heading' | 'display';

const variants: Record<Variant, TextStyle> = {
  body: { fontSize: 16, lineHeight: 22 },
  small: { fontSize: 14, lineHeight: 19 },
  heading: { fontSize: 24, lineHeight: 28, fontWeight: '800', fontFamily: Fonts.display },
  title: { fontSize: 32, lineHeight: 36, fontWeight: '800', fontFamily: Fonts.display },
  display: { fontSize: 34, lineHeight: 36, fontWeight: '800', fontFamily: Fonts.display },
};

/** Text in the brand font of its weight (Fonts.sans unless the style says Fonts.display), no colour of its own. */
export function FontText({ style, ...props }: TextProps) {
  const brand = useBrandFont();
  return <Text {...props} style={brand([{ fontFamily: Fonts.sans }, style])} />;
}

/**
 * A screen's title in the header, drawn by React Native in the brand font: Android's own title bar (Notifications,
 * Language) kept the phone's font although headerTitleStyle named Barlow.
 */
function HeaderTitle({ children, tintColor }: { children: string; tintColor?: ColorValue }) {
  return (
    <FontText
      accessibilityRole="header"
      numberOfLines={1}
      style={[headerStyle.headerTitleStyle, styles.headerTitle, { color: tintColor ?? headerStyle.headerTintColor }]}>
      {children}
    </FontText>
  );
}

/** Header options of the tabs and screens, with the title in the brand font. */
export function useHeaderStyle() {
  const brand = useBrandFont();
  return { ...headerStyle, headerTitleStyle: brand(headerStyle.headerTitleStyle), headerTitle: HeaderTitle };
}

/** Text in the brand font and the theme's ink (or muted) colour. */
export function AppText({
  variant = 'body',
  mute,
  style,
  ...props
}: TextProps & { variant?: Variant; mute?: boolean }) {
  const colors = useColors();
  return (
    <FontText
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
      <FontText style={[styles.buttonText, look[kind].text]}>{label}</FontText>
    </Pressable>
  );
}

/** A link-looking button (green, underlined; sun yellow in dark mode). */
export function TextLink({ label, onPress }: { label: string; onPress: () => void }) {
  const colors = useColors();
  return (
    <Pressable accessibilityRole="link" onPress={onPress} style={styles.link}>
      <FontText style={[styles.linkText, { color: colors.accent }]}>{label}</FontText>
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
  headerTitle: { fontSize: 20 },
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
