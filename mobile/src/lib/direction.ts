// Right-to-left layout for Arabic on phones (React Native's I18nManager).
// React Native applies a new direction only when the app starts again, so the app calls this at start-up with the
// saved language (before the first screen) and again when the language changes; it returns true when the screens
// shown now still have the other direction (the language picker then asks to close and reopen the app).
// The browser version (Expo web) is direction.web.ts.

import { I18nManager } from 'react-native';

export function applyDirection(rtl: boolean, _lang: string): boolean {
  I18nManager.allowRTL(true);
  I18nManager.swapLeftAndRightInRTL(true);
  if (I18nManager.isRTL !== rtl) I18nManager.forceRTL(rtl);
  return I18nManager.isRTL !== rtl;
}

/** Whether the screens are laid out right-to-left now. */
export const isLayoutRtl = (_rtl: boolean): boolean => I18nManager.isRTL;
