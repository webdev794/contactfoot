// Translations for the app: the 8 locale files shared with the website (packages/shared/src/i18n/locales, built by
// scripts/i18n/build-locales.mjs), the same keys, fallbacks (English, then French) and plural rules as the website.
//
// The language is the one saved on the phone (Language picker), else the phone's language when it is one of the 8,
// else French (the site's default). Arabic is laid out right-to-left (lib/direction.ts); when the picker changes the
// direction on a phone, the app restarts by itself, at most once a minute (packages/shared/src/appUi.ts), else the
// picker asks to close and reopen it.

import { mayRestartForDirection } from '@shared/appUi';
import {
  DEFAULT_LOCALE,
  INTL_LOCALES,
  isLocale,
  loadCatalog,
  localeDir,
  translate,
  type Locale,
  type Messages,
  type TranslateParams,
} from '@shared/i18n';
import { createContext, useCallback, useContext, useEffect, useMemo, useState, type ReactNode } from 'react';

import { applyDirection, isLayoutRtl, restartApp } from '@/lib/direction';
import { getSetting, setSetting } from '@/lib/storage';

const SETTING = 'locale';
/** When the app last restarted by itself for a direction (ISO time). */
const RESTART_SETTING = 'direction_restart';

/** The phone's (or browser's) language when it is one of the site's 8, else null. */
export function deviceLocale(): Locale | null {
  try {
    const tag = Intl.DateTimeFormat().resolvedOptions().locale ?? '';
    const code = tag.slice(0, 2).toLowerCase();
    return isLocale(code) ? code : null;
  } catch {
    return null;
  }
}

/** Saved choice, else the phone's language, else French. */
export function startLocale(saved: string | null = getSetting(SETTING), device: Locale | null = deviceLocale()): Locale {
  if (isLocale(saved)) return saved;
  return device ?? DEFAULT_LOCALE;
}

interface I18nValue {
  locale: Locale;
  /** BCP 47 tag for Intl (numbers, dates). */
  intl: string;
  /** The language reads right-to-left (Arabic). */
  rtl: boolean;
  /** The screens are laid out right-to-left now (on phones only after a restart, see lib/direction.ts). */
  layoutRtl: boolean;
  /** The direction changes after the app is closed and opened again (phones). */
  restartNeeded: boolean;
  ready: boolean;
  t: (key: string, params?: TranslateParams) => string;
  number: (value: number) => string;
  /** Saves the language; true when the app restarts (or must be opened again) for its direction (phones). */
  setLocale: (locale: Locale) => boolean;
}

const I18nContext = createContext<I18nValue | null>(null);

const initial = startLocale();
// Before the first screen: React Native reads the direction when the app starts.
const initialRestart = applyDirection(localeDir(initial) === 'rtl', initial);

export function I18nProvider({ children }: { children: ReactNode }) {
  const [locale, setLocaleState] = useState<Locale>(initial);
  const [catalog, setCatalog] = useState<Messages[] | null>(null);
  const [restartNeeded, setRestartNeeded] = useState(initialRestart);

  useEffect(() => {
    let live = true;
    loadCatalog(locale).then(
      (c) => live && setCatalog(c),
      () => live && setCatalog([]),
    );
    return () => {
      live = false;
    };
  }, [locale]);

  const setLocale = useCallback((next: Locale) => {
    setSetting(SETTING, next);
    const restart = applyDirection(localeDir(next) === 'rtl', next);
    if (restart && mayRestartForDirection(getSetting(RESTART_SETTING))) {
      // Restart by itself; the "close and reopen" message only if the phone did not restart the app.
      setSetting(RESTART_SETTING, new Date().toISOString());
      setRestartNeeded(false);
      restartApp().catch(() => setRestartNeeded(true));
    } else {
      setRestartNeeded(restart);
    }
    setLocaleState(next);
    return restart;
  }, []);

  const value = useMemo<I18nValue>(() => {
    const intl = INTL_LOCALES[locale];
    const rtl = localeDir(locale) === 'rtl';
    const numberFormat = new Intl.NumberFormat(intl);
    return {
      locale,
      intl,
      rtl,
      layoutRtl: isLayoutRtl(rtl),
      restartNeeded,
      ready: catalog !== null,
      t: (key, params) => translate(catalog ?? [], key, params, locale),
      number: (n) => numberFormat.format(n),
      setLocale,
    };
  }, [locale, catalog, restartNeeded, setLocale]);

  return <I18nContext.Provider value={value}>{children}</I18nContext.Provider>;
}

export function useI18n(): I18nValue {
  const value = useContext(I18nContext);
  if (!value) throw new Error('useI18n() outside <I18nProvider>');
  return value;
}

export const useT = () => useI18n().t;
