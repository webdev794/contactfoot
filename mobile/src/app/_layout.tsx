// App frame: translations (8 languages, Arabic right-to-left), the brand theme in light and dark mode, the tabs
// ((tabs)/_layout.tsx) and, above them, the website pages opened from the Menu, the bell or the account buttons
// (page/[id], in a WebView) and the language picker. AccountProvider reads the website's /app/badge (signed in, counts);
// WebDataCleaner clears the WebViews' saved pages and cookies when a member is no longer signed in (part 3).

import { DarkTheme, DefaultTheme, LocaleProvider, Stack, ThemeProvider, type Theme } from 'expo-router';
import * as SplashScreen from 'expo-splash-screen';
import { StatusBar } from 'expo-status-bar';
import { useEffect } from 'react';

import { DirectionRoot } from '@/components/direction-root';
import { useHeaderStyle } from '@/components/ui';
import { WebDataCleaner } from '@/components/web-data-cleaner';
import { AccountProvider } from '@/lib/account';
import { Colors } from '@/constants/theme';
import { useColorScheme } from '@/hooks/use-color-scheme';
import { FontsLoadedProvider, useAppFonts } from '@/lib/fonts';
import { I18nProvider, useI18n } from '@/lib/i18n';

void SplashScreen.preventAutoHideAsync().catch(() => undefined);

/** A Contactfoot link that opens a page above the tabs (part 5, +native-intent.ts) keeps the tabs under it: back shows them. */
export const unstable_settings = { anchor: '(tabs)' };

function Frame() {
  const scheme = useColorScheme() === 'dark' ? 'dark' : 'light';
  const { t, ready: textsReady, locale, rtl, layoutRtl } = useI18n();
  const fonts = useAppFonts();
  const ready = textsReady && fonts.ready;

  useEffect(() => {
    if (ready) void SplashScreen.hideAsync().catch(() => undefined);
  }, [ready]);

  const base = scheme === 'dark' ? DarkTheme : DefaultTheme;
  const colors = Colors[scheme];
  const theme = {
    ...base,
    colors: { ...base.colors, primary: colors.accent, background: colors.page, card: colors.card, text: colors.ink, border: colors.line },
  };

  // Keep the splash screen until the language's texts and the fonts are loaded (no flash of translation keys or of
  // the phone's font).
  if (!ready) return null;

  return (
    <FontsLoadedProvider value={fonts.loaded}>
      <Screens rtl={rtl} lang={locale} layoutRtl={layoutRtl} theme={theme} homeTitle={t('nav.home')} languageTitle={t('header.language')} />
    </FontsLoadedProvider>
  );
}

function Screens(props: {
  rtl: boolean;
  lang: string;
  layoutRtl: boolean;
  theme: Theme;
  homeTitle: string;
  languageTitle: string;
}) {
  const { rtl, lang, layoutRtl, theme, homeTitle, languageTitle } = props;
  // Inside FontsLoadedProvider: the header titles get the brand font once it is loaded.
  const header = useHeaderStyle();
  return (
    <DirectionRoot rtl={rtl} lang={lang}>
      <LocaleProvider direction={layoutRtl ? 'rtl' : 'ltr'}>
        <ThemeProvider value={theme}>
          <StatusBar style="light" />
          <Stack screenOptions={header}>
            <Stack.Screen name="(tabs)" options={{ headerShown: false, title: homeTitle }} />
            <Stack.Screen name="page/[id]" options={{ title: '' }} />
            <Stack.Screen name="language" options={{ title: languageTitle, presentation: 'modal' }} />
          </Stack>
        </ThemeProvider>
      </LocaleProvider>
    </DirectionRoot>
  );
}

export default function RootLayout() {
  return (
    <I18nProvider>
      <AccountProvider>
        <Frame />
        <WebDataCleaner />
      </AccountProvider>
    </I18nProvider>
  );
}
