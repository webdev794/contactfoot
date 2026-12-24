// Screen of a website page that is not in the app yet: its title and subtitle from the website, and a button that opens
// the same page of the website in the browser.

import type { PageId } from '@shared/nav';
import { View } from 'react-native';

import { Hero } from '@/components/hero';
import { AppText, Button, Panel, Screen } from '@/components/ui';
import { websitePageUrl } from '@/lib/config';
import { useT } from '@/lib/i18n';
import { openWebsitePage } from '@/lib/pages';

export function PagePlaceholder({ id }: { id: PageId }) {
  const t = useT();
  return (
    <Screen>
      <View style={{ marginHorizontal: -16 }}>
        <Hero title={t(`pages.${id}.title`)} subtitle={t(`pages.${id}.subtitle`)} />
      </View>
      <Panel style={{ gap: 12 }}>
        <AppText variant="heading">{t(`nav.${id}`)}</AppText>
        <AppText mute>{t('app.not_in_app')}</AppText>
        <Button label={t('app.open_website')} onPress={() => openWebsitePage(id)} accessibilityHint={websitePageUrl(id)} />
      </Panel>
    </Screen>
  );
}
