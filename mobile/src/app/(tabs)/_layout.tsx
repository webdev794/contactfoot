// Bottom tabs, matching the website's menu (decisions.md 2026-12-24): Home, Opportunities, My space, Network, and
// "Menu" with Football, Data, Plans, the account and the language. Each tab's header carries the logo, the bell (signed
// in) and the language button; My space shows the unread messages (phone app part 2: /app/badge). The bar is high
// enough for a full label line under the icons, also with bigger text on the phone (B249, packages/shared/src/appUi.ts),
// and the five labels share one size that fits the narrowest tab (B253: shorter app labels app.tab_*, full names for
// screen readers). The header's Share button (part 5) shows on the pages that may be shared (lib/share.ts). On a small
// phone (below 340 dp) the logo is smaller and the language button's margins shrink, so the logo, Share, the bell and
// the language never overlap at 320 dp (part 6, packages/shared/src/appUi.ts headerLayout).

import { headerLayout, tabBarHeight, tabLabelFont } from '@shared/appUi';
import { badgeText } from '@shared/appWeb';
import { Tabs } from 'expo-router';
import { Image, View, useWindowDimensions, type ColorValue } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { BellButton } from '@/components/bell-button';
import { Icon, type IconName } from '@/components/icon';
import { LanguageButton } from '@/components/language-button';
import { ShareButton } from '@/components/share-button';
import { FontText, useHeaderStyle } from '@/components/ui';
import { Brand } from '@/constants/theme';
import { useColors } from '@/hooks/use-colors';
import { useAccount } from '@/lib/account';
import { useBrandFont } from '@/lib/fonts';
import { useT } from '@/lib/i18n';

const icon = (name: IconName) =>
  function TabIcon({ color }: { color: ColorValue }) {
    return <Icon name={name} color={color} />;
  };

function Logo() {
  const t = useT();
  const { width, fontScale } = useWindowDimensions();
  const { logoWidth, logoHeight } = headerLayout(width, fontScale);
  return (
    <Image
      source={require('@/assets/images/contactfoot-logo.webp')}
      accessibilityLabel={t('header.logo_alt')}
      style={{ width: logoWidth, height: logoHeight, borderRadius: 6 }}
      resizeMode="contain"
    />
  );
}

function HeaderButtons() {
  const { width, fontScale } = useWindowDimensions();
  return (
    <View style={{ flexDirection: 'row', alignItems: 'center' }}>
      <ShareButton />
      <BellButton />
      <LanguageButton margin={headerLayout(width, fontScale).languageMargin} />
    </View>
  );
}

export default function TabLayout() {
  const t = useT();
  const colors = useColors();
  const { badge } = useAccount();
  const messages = badge?.signedIn ? badgeText(badge.messages) : '';
  const insets = useSafeAreaInsets();
  const header = useHeaderStyle();
  const { fontScale, width } = useWindowDimensions();
  const brandFont = useBrandFont();
  const titles = {
    index: t('nav.home'),
    opportunities: t('app.tab_opportunities'),
    mySpace: t('app.tab_my_space'),
    network: t('nav.network'),
    menu: t('header.menu'),
  };
  const label = tabLabelFont(Object.values(titles), width, fontScale, brandFont({}).fontFamily !== undefined);
  return (
    <Tabs
      screenOptions={{
        ...header,
        headerTitle: () => <Logo />,
        headerTitleAlign: 'left',
        headerRight: () => <HeaderButtons />,
        tabBarActiveTintColor: colors.accent,
        tabBarInactiveTintColor: colors.mute,
        tabBarStyle: {
          backgroundColor: colors.card,
          borderTopColor: colors.line,
          height: tabBarHeight(insets.bottom, fontScale),
        },
        tabBarLabel: ({ color, children, position }) => (
          <FontText
            numberOfLines={1}
            allowFontScaling={false}
            style={[
              { color, fontSize: label.fontSize, lineHeight: label.lineHeight, textAlign: 'center' },
              position === 'beside-icon' && { marginStart: 5 },
            ]}>
            {children}
          </FontText>
        ),
        tabBarActiveBackgroundColor: colors.soft,
      }}>
      <Tabs.Screen
        name="index"
        options={{ title: titles.index, tabBarIcon: icon('home') }}
      />
      <Tabs.Screen
        name="opportunities"
        options={{
          title: titles.opportunities,
          tabBarIcon: icon('work'),
          tabBarAccessibilityLabel: t('nav.opportunities'),
        }}
      />
      <Tabs.Screen
        name="my-space"
        options={{
          title: titles.mySpace,
          tabBarIcon: icon('person'),
          tabBarBadge: messages || undefined,
          tabBarBadgeStyle: { backgroundColor: Brand.alert, color: '#ffffff' },
          tabBarAccessibilityLabel: messages
            ? `${t('nav.my_space')}, ${t('nav.messages')}: ${messages}`
            : t('nav.my_space'),
        }}
      />
      <Tabs.Screen
        name="network"
        options={{ title: titles.network, tabBarIcon: icon('groups') }}
      />
      <Tabs.Screen
        name="menu"
        options={{
          title: titles.menu,
          tabBarIcon: icon('menu'),
        }}
      />
    </Tabs>
  );
}
