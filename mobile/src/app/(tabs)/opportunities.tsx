// Opportunities: its own tab (as the website's menu), the website's Opportunities page in the app (phone app part 2).

import { pageById } from '@shared/nav';
import { useRouter } from 'expo-router';

import { SiteView } from '@/components/site-view';

export default function OpportunitiesScreen() {
  const router = useRouter();
  return <SiteView path={pageById('opportunities').path} onSiteHome={() => router.navigate('/')} />;
}
