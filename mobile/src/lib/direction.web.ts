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

/** Never needed in the browser (applyDirection never asks for a restart). */
export async function restartApp(): Promise<void> {
  throw new Error('No restart in the browser');
}
