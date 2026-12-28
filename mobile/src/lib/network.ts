// Which error text to show when Contactfoot could not be loaded (phone app part 4, decisions.md 2026-12-28): "check
// your connection" only when the phone itself has no network (expo-network); when it is online and the website
// answered with an error or not at all, "Contactfoot is not available right now" (packages/shared/src/appUi.ts).

import { loadProblem, type LoadProblem, type PhoneNetwork } from '@shared/appUi';
import { getNetworkStateAsync } from 'expo-network';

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
