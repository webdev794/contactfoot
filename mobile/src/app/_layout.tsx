// App frame: translations (8 languages, Arabic right-to-left), the brand theme in light and dark mode, the tabs
// ((tabs)/_layout.tsx) and, above them, the website pages opened from the Menu, the bell or the account buttons
// (page/[id], in a WebView) and the language picker. AccountProvider reads the website's /app/badge (signed in, counts).

import { DarkTheme, DefaultTheme, LocaleProvider, Stack, ThemeProvider } from 'expo-router';
import * as SplashScreen from 'expo-splash-screen';
import { StatusBar } from 'expo-status-bar';
import { useEffect } from 'react';

import { DirectionRoot } from '@/components/direction-root';
import { AccountProvider } from '@/lib/account';
import { Colors, headerStyle } from '@/constants/theme';
import { useColorScheme } from '@/hooks/use-color-scheme';
import { I18nProvider, useI18n } from '@/lib/i18n';

void SplashScreen.preventAutoHideAsync().catch(() => undefined);

function Frame() {
  const scheme = useColorScheme() === 'dark' ? 'dark' : 'light';
  const { t, ready, locale, rtl, layoutRtl } = useI18n();

  useEffect(() => {
    if (ready) void SplashScreen.hideAsync().catch(() => undefined);
  }, [ready]);

  const base = scheme === 'dark' ? DarkTheme : DefaultTheme;
  const colors = Colors[scheme];
  const theme = {
    ...base,
    colors: { ...base.colors, primary: colors.accent, background: colors.page, card: colors.card, text: colors.ink, border: colors.line },
  };

  // Keep the splash screen until the language's texts are loaded (no flash of translation keys).
  if (!ready) return null;

  return (
    <DirectionRoot rtl={rtl} lang={locale}>
      <LocaleProvider direction={layoutRtl ? 'rtl' : 'ltr'}>
        <ThemeProvider value={theme}>
          <StatusBar style="light" />
          <Stack screenOptions={headerStyle}>
            <Stack.Screen name="(tabs)" options={{ headerShown: false, title: t('nav.home') }} />
            <Stack.Screen name="page/[id]" options={{ title: '' }} />
            <Stack.Screen name="language" options={{ title: t('header.language'), presentation: 'modal' }} />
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
      </AccountProvider>
    </I18nProvider>
  );
}
