// The website's fonts on phones (Barlow for text, Barlow Condensed for headings), bundled with the app from
// @expo-google-fonts and loaded before the splash screen hides (app/_layout.tsx). Each weight is its own family
// (packages/shared/src/appUi.ts picks it); Russian, Chinese and Arabic keep the phone's font (Barlow has no letters
// for them). If the files cannot be loaded, the app still opens with the phone's font.
// The browser version (Expo web, fonts from Google Fonts in global.css) is fonts.web.tsx.

import { Barlow_400Regular } from '@expo-google-fonts/barlow/400Regular';
import { Barlow_600SemiBold } from '@expo-google-fonts/barlow/600SemiBold';
import { Barlow_700Bold } from '@expo-google-fonts/barlow/700Bold';
import { BarlowCondensed_600SemiBold } from '@expo-google-fonts/barlow-condensed/600SemiBold';
import { BarlowCondensed_800ExtraBold } from '@expo-google-fonts/barlow-condensed/800ExtraBold';
import { appFontStyle, type FontRole, type FontWeight } from '@shared/appUi';
import { useFonts } from 'expo-font';
import { createContext, useCallback, useContext } from 'react';
import { StyleSheet, type StyleProp, type TextStyle } from 'react-native';

import { Fonts } from '@/constants/theme';
import { useI18n } from '@/lib/i18n';

const FontsLoaded = createContext(false);

/** Gives the screens whether the brand fonts loaded (set once in app/_layout.tsx). */
export const FontsLoadedProvider = FontsLoaded.Provider;

/** Loads the fonts: ready once they loaded or failed (then loaded is false and the phone's font is used). */
export function useAppFonts(): { ready: boolean; loaded: boolean } {
  const [loaded, error] = useFonts({
    Barlow_400Regular,
    Barlow_600SemiBold,
    Barlow_700Bold,
    BarlowCondensed_600SemiBold,
    BarlowCondensed_800ExtraBold,
  });
  return { ready: loaded || error != null, loaded };
}

function toWeight(w: TextStyle['fontWeight']): FontWeight {
  const n = w === 'bold' ? 700 : w === 'normal' || w == null ? 400 : Number(w);
  if (!Number.isFinite(n) || n <= 400) return '400';
  if (n >= 800) return '800';
  return String(Math.round(n / 100) * 100) as FontWeight;
}

/**
 * Turns a style with Fonts.sans or Fonts.display (or no font) into the bundled family of its weight, or the phone's
 * font for Russian, Chinese and Arabic. Other font families are left as they are.
 */
export function useBrandFont(): (style: StyleProp<TextStyle>) => TextStyle {
  const { locale } = useI18n();
  const loaded = useContext(FontsLoaded);
  return useCallback(
    (style) => {
      const { fontFamily: family, ...rest } = StyleSheet.flatten(style) ?? {};
      if (family !== undefined && family !== Fonts.sans && family !== Fonts.display) return { ...rest, fontFamily: family };
      const role: FontRole = family === Fonts.display ? 'display' : 'sans';
      const font = appFontStyle(locale, role, toWeight(rest.fontWeight), loaded);
      return font.fontFamily
        ? { ...rest, fontFamily: font.fontFamily, fontWeight: font.fontWeight }
        : { ...rest, fontWeight: font.fontWeight };
    },
    [locale, loaded],
  );
}
