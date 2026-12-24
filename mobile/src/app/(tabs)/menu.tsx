// "Menu": the website menu's other entries (Football, Data, Plans) and the language.

import { LOCALE_NAMES } from '@shared/i18n';
import { useRouter } from 'expo-router';
import { View } from 'react-native';

import { MenuList } from '@/components/menu-list';
import { AppText, Button, Panel, Screen } from '@/components/ui';
import { useI18n } from '@/lib/i18n';
import { guestGroupPages } from '@/lib/pages';

export default function MenuScreen() {
  const { t, locale } = useI18n();
  const router = useRouter();
  return (
    <Screen>
      <View style={{ height: 2 }} />
      <MenuList title={t('nav.football')} pages={guestGroupPages('football')} />
      <MenuList title={t('nav.data')} pages={guestGroupPages('data')} />
      <MenuList title={t('nav.plans')} pages={['plans']} />
      <Panel style={{ gap: 10 }}>
        <AppText variant="heading" accessibilityRole="header">
          {t('header.language')}
        </AppText>
        <AppText>{LOCALE_NAMES[locale]}</AppText>
        <Button kind="outline" label={t('header.language')} onPress={() => router.push('/language')} />
      </Panel>
    </Screen>
  );
}
