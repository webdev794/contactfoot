// Which error text to show when Contactfoot could not be loaded (phone app part 4, decisions.md 2026-12-28): "check
// your connection" only when the phone itself has no network (expo-network); when it is online and the website
// answered with an error or not at all, "Contactfoot is not available right now" (packages/shared/src/appUi.ts).
// B269 (2026-12-31): the app also follows the phone's network as it changes, so that a page chosen without network opens
// straight from its saved copy (site-view.tsx) and the app asks the website again when the network changes
// (lib/account.tsx).

import { loadProblem, type LoadProblem, type PhoneNetwork } from '@shared/appUi';
import { addNetworkStateListener, getNetworkStateAsync } from 'expo-network';
import { Platform } from 'react-native';

/** The phone's network now (null: it could not be read). */
export async function phoneNetwork(): Promise<PhoneNetwork | null> {
  try {
    return await getNetworkStateAsync();
  } catch {
    return null;
  }
}

/** answered: the website sent an answer (an error status); else the phone's network decides. */
export async function problemOf(answered: boolean): Promise<LoadProblem> {
  return answered ? 'unavailable' : loadProblem(false, await phoneNetwork());
}

/** True only when the phone says it has no network at all (not "connected without internet": that may be wrong). */
let offline = false;
const changeListeners = new Set<() => void>();

function noteNetwork(state: PhoneNetwork | null) {
  const next = state?.isConnected === false;
  if (next === offline) return;
  offline = next;
  // B269 diagnostics (adb logcat -s ReactNativeJS).
  console.log(`CF-OFFLINE net phone=${next ? 'offline' : 'online'}`);
  changeListeners.forEach((listener) => listener());
}

if (Platform.OS !== 'web') {
  try {
    addNetworkStateListener((state) => noteNetwork(state));
    void phoneNetwork().then(noteNetwork);
  } catch {
    // No network events: the app finds out from failed loads, as before.
  }
}

/** Whether the phone has no network now (as last reported by the phone; false when not known). */
export const phoneOffline = (): boolean => offline;

/** Calls `listener` each time the phone goes offline or comes back. */
export function onPhoneNetworkChange(listener: () => void): () => void {
  changeListeners.add(listener);
  return () => {
    changeListeners.delete(listener);
  };
}
