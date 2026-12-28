// Opportunities: its own tab (as the website's menu), the website's Opportunities page in the app (phone app part 2).
// A Contactfoot link to an offer (part 5, lib/links.ts) opens here with ?open=<website address>&n=<a new number>.

import { pageById } from '@shared/nav';
import { useLocalSearchParams, useRouter } from 'expo-router';
import { useState } from 'react';

import { SiteView } from '@/components/site-view';
import { openParam } from '@/lib/links';

export default function OpportunitiesScreen() {
  const router = useRouter();
  const { open, n } = useLocalSearchParams<{ open?: string; n?: string }>();
  const [target, setTarget] = useState(() => ({ path: openParam(open) ?? pageById('opportunities').path, n: 0 }));

  // A link opened the tab again with another address.
  const [lastLink, setLastLink] = useState(n);
  if (lastLink !== n) {
    setLastLink(n);
    const path = openParam(open);
    if (path) setTarget((prev) => ({ path, n: prev.n + 1 }));
  }

  return <SiteView path={target.path} nonce={target.n} onSiteHome={() => router.navigate('/')} />;
}
