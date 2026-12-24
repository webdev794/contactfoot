// Browser version of direction.ts (Expo web): the page's dir and lang attributes, as on the website. The browser
// lays out rows and text right-to-left at once, so nothing waits for a restart.

export function applyDirection(rtl: boolean, lang: string): boolean {
  if (typeof document !== 'undefined') {
    document.documentElement.dir = rtl ? 'rtl' : 'ltr';
    document.documentElement.lang = lang;
  }
  return false;
}

export const isLayoutRtl = (rtl: boolean): boolean => rtl;
