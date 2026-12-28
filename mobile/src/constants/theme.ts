/**
 * Contactfoot brand, the same as the website (backend/resources/css/app.css, from the prototype): page, card, ink,
 * muted text, lines and the soft green of light and dark mode, plus the fixed brand colours (pitch green, sun yellow,
 * alert red, chalk and mint).
 */

import '@/global.css';

import { Platform } from 'react-native';

/** Fixed brand colours (the same in light and dark mode). */
export const Brand = {
  pitch: '#0b5d3b',
  pitch2: '#0f7349',
  sun: '#ffc531',
  /** Text on a sun-yellow background. */
  onSun: '#2b2000',
  alert: '#d93a2b',
  chalk: '#cfe6d8',
  mint: '#e3f1e8',
  /** Background behind the Home poster while it loads (as the website). */
  posterBg: '#06311f',
} as const;

export const Colors = {
  light: {
    page: '#f4f6f2',
    card: '#ffffff',
    ink: '#10201a',
    mute: '#566a60',
    line: '#dbe3dc',
    soft: '#e7f2ea',
    /** Links and big numbers: pitch green in light mode, sun yellow in dark mode (as the website). */
    accent: Brand.pitch2,
  },
  dark: {
    page: '#0b1410',
    card: '#13211a',
    ink: '#e8efe9',
    mute: '#9db1a6',
    line: '#24372d',
    soft: '#173026',
    accent: Brand.sun,
  },
} as const;

export type Palette = (typeof Colors)['light' | 'dark'];

/**
 * The website's fonts: Barlow for text, Barlow Condensed 800 for headings, Noto for Arabic, Chinese and Cyrillic.
 * In the browser they come from Google Fonts (src/global.css, as the website). On phones these two names only mark the
 * role: text drawn with FontText or AppText (components/ui.tsx) gets the bundled Barlow file of its weight, or the
 * phone's font for Russian, Chinese and Arabic (lib/fonts.tsx).
 */
export const Fonts = Platform.select({
  web: {
    sans: "Barlow, 'Noto Sans', 'Noto Sans Arabic', 'Noto Sans SC', ui-sans-serif, system-ui, sans-serif",
    display: "'Barlow Condensed', Barlow, 'Noto Sans', 'Noto Sans Arabic', 'Noto Sans SC', sans-serif",
  },
  default: {
    sans: 'Barlow',
    display: 'BarlowCondensed',
  },
}) as { sans: string; display: string };

export const Spacing = {
  half: 2,
  one: 4,
  two: 8,
  three: 16,
  four: 24,
  five: 32,
  six: 64,
} as const;

/** Cards and panels (the website's 14 px corners). */
export const Radius = { panel: 14, button: 10, chip: 999 } as const;

/** Touch targets of at least 44 px (spec: accessibility). */
export const MinTouch = 44;

export const MaxContentWidth = 900;

/** Headers of the tabs and screens: the website's pitch-green header with white text. */
export const headerStyle = {
  headerStyle: { backgroundColor: Brand.pitch },
  headerTintColor: '#ffffff',
  headerTitleStyle: { fontFamily: Fonts.sans, fontWeight: '700' as const },
};
