// "Menu": the website menu's other entries (Football, Data, Plans), the account (sign in / create an account, or My
// account, Notifications and sign out) and the language. Each page opens in the app (page/[id], a WebView).

import { LOCALE_NAMES } from '@shared/i18n';
import { useRouter } from 'expo-router';
import { Platform, View } from 'react-native';

import { MenuList } from '@/components/menu-list';
import { AppText, Button, Panel, Screen } from '@/components/ui';
import { useAccount } from '@/lib/account';
import { useI18n } from '@/lib/i18n';
import { groupPages, openPage } from '@/lib/pages';

export default function MenuScreen() {
  const { t, locale } = useI18n();
  const router = useRouter();
  const { signedIn, role } = useAccount();
  return (
    <Screen>
      <View style={{ height: 2 }} />
      <MenuList title={t('nav.football')} pages={groupPages('football', role)} />
      <MenuList title={t('nav.data')} pages={groupPages('data', role)} />
      <MenuList title={t('nav.plans')} pages={['plans']} />
      <Panel style={{ gap: 10 }}>
        <AppText variant="heading" accessibilityRole="header">
          {t('header.account')}
        </AppText>
        {signedIn ? (
          <>
            <Button kind="outline" label={t('header.account')} onPress={() => openPage(router, 'account')} />
            <Button kind="outline" label={t('notifications.title')} onPress={() => openPage(router, 'notifications')} />
            {/* The browser version can't sign out inside the website's frame (site-view.web.tsx). */}
            {Platform.OS !== 'web' ? (
              <Button kind="outline" label={t('header.sign_out')} onPress={() => openPage(router, 'sign_out')} />
            ) : null}
          </>
        ) : (
          <>
            <Button label={t('header.sign_in')} onPress={() => openPage(router, 'login')} />
            <Button kind="outline" label={t('home.create_account')} onPress={() => openPage(router, 'register')} />
          </>
        )}
      </Panel>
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
