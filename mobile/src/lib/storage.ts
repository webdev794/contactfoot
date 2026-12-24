// Small settings saved on the phone (the chosen language), in one JSON file in the app's document folder.
// Read synchronously at start-up, so the first screen is already in the right language and direction.
// The browser version (Expo web) is storage.web.ts.

import { File, Paths } from 'expo-file-system';

type Settings = Record<string, string>;

const file = () => new File(Paths.document, 'contactfoot-settings.json');

function readAll(): Settings {
  try {
    const f = file();
    if (!f.exists) return {};
    const parsed: unknown = JSON.parse(f.textSync());
    return parsed && typeof parsed === 'object' ? (parsed as Settings) : {};
  } catch {
    return {};
  }
}

export function getSetting(key: string): string | null {
  return readAll()[key] ?? null;
}

export function setSetting(key: string, value: string): void {
  try {
    const f = file();
    if (!f.exists) f.create();
    f.writeSync(JSON.stringify({ ...readAll(), [key]: value }));
  } catch {
    // Not saved: the app keeps the choice until it is closed.
  }
}
