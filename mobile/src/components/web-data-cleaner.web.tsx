// Browser version of web-data-cleaner.tsx (Expo web, for testers): the browser keeps its own cookies and cache, so
// there is nothing to clear; the frames start again at once (AccountProvider webEpoch).

import { useEffect } from 'react';

import { useAccount } from '@/lib/account';

export function WebDataCleaner() {
  const { clearing, clearDone } = useAccount();
  useEffect(() => {
    if (clearing) clearDone();
  }, [clearing, clearDone]);
  return null;
}
