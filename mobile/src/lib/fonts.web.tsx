// Browser version of fonts.tsx (Expo web): the website's fonts come from Google Fonts (global.css) with the Noto
// fallbacks of the font stacks in constants/theme.ts, so nothing is loaded here and styles stay as they are.

import { StyleSheet, type StyleProp, type TextStyle } from 'react-native';
import { createContext } from 'react';

export const FontsLoadedProvider = createContext(true).Provider;

export function useAppFonts(): { ready: boolean; loaded: boolean } {
  return { ready: true, loaded: true };
}

export function useBrandFont(): (style: StyleProp<TextStyle>) => TextStyle {
  return (style) => StyleSheet.flatten(style) ?? {};
}
