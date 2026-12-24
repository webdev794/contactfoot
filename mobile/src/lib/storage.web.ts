// Browser version of storage.ts (Expo web): the browser's localStorage.

const PREFIX = 'contactfoot.';

export function getSetting(key: string): string | null {
  try {
    return typeof localStorage === 'undefined' ? null : localStorage.getItem(PREFIX + key);
  } catch {
    return null;
  }
}

export function setSetting(key: string, value: string): void {
  try {
    if (typeof localStorage !== 'undefined') localStorage.setItem(PREFIX + key, value);
  } catch {
    // Private mode or storage full: the choice lasts until the page is closed.
  }
}
