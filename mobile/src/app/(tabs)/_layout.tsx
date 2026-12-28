// Bottom tabs, matching the website's menu (decisions.md 2026-12-24): Home, Opportunities, My space, Network, and
// "Menu" with Football, Data, Plans, the account and the language. Each tab's header carries the logo, the bell (signed
// in) and the language button; My space shows the unread messages (phone app part 2: /app/badge). The bar is high
// enough for a full label line under the icons, also with bigger text on the phone (B249, packages/shared/src/appUi.ts).

import { TAB_BAR, tabBarHeight } from '@shared/appUi';
import { badgeText } from '@shared/appWeb';
import { Image } from 'expo-image';
import { Tabs } from 'expo-router';
import { SymbolView, type SymbolViewProps } from 'expo-symbols';
import { View, useWindowDimensions, type ColorValue } from 'react-native';
import { useSafeAreaInsets } from 'react-native-safe-area-context';

import { BellButton } from '@/components/bell-button';
import { LanguageButton } from '@/components/language-button';
import { FontText, useHeaderStyle } from '@/components/ui';
import { Brand } from '@/constants/theme';
import { useColors } from '@/hooks/use-colors';
import { useAccount } from '@/lib/account';
import { useT } from '@/lib/i18n';

type Icon = SymbolViewProps['name'];

const icon = (name: Icon) =>
  function TabIcon({ color }: { color: ColorValue }) {
    return <SymbolView name={name} tintColor={color} size={24} />;
  };

function Logo() {
  const t = useT();
  return (
    <Image
      source={require('@/assets/images/contactfoot-logo.webp')}
      accessibilityLabel={t('header.logo_alt')}
      style={{ width: 150, height: 27, borderRadius: 6 }}
      contentFit="contain"
    />
  );
}

function HeaderButtons() {
  return (
    <View style={{ flexDirection: 'row', alignItems: 'center' }}>
      <BellButton />
      <LanguageButton />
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
  const { fontScale } = useWindowDimensions();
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
            maxFontSizeMultiplier={TAB_BAR.maxFontScale}
            style={[
              { color, fontSize: TAB_BAR.labelFontSize, lineHeight: TAB_BAR.labelLineHeight, textAlign: 'center' },
              position === 'beside-icon' && { marginStart: 5 },
            ]}>
            {children}
          </FontText>
        ),
        tabBarActiveBackgroundColor: colors.soft,
      }}>
      <Tabs.Screen
        name="index"
        options={{ title: t('nav.home'), tabBarIcon: icon({ ios: 'house.fill', android: 'home', web: 'home' }) }}
      />
      <Tabs.Screen
        name="opportunities"
        options={{ title: t('nav.opportunities'), tabBarIcon: icon({ ios: 'briefcase.fill', android: 'work', web: 'work' }) }}
      />
      <Tabs.Screen
        name="my-space"
        options={{
          title: t('nav.my_space'),
          tabBarIcon: icon({ ios: 'person.crop.circle', android: 'person', web: 'person' }),
          tabBarBadge: messages || undefined,
          tabBarBadgeStyle: { backgroundColor: Brand.alert, color: '#ffffff' },
          tabBarAccessibilityLabel: messages
            ? `${t('nav.my_space')}, ${t('nav.messages')}: ${messages}`
            : t('nav.my_space'),
        }}
      />
      <Tabs.Screen
        name="network"
        options={{ title: t('nav.network'), tabBarIcon: icon({ ios: 'person.3.fill', android: 'groups', web: 'groups' }) }}
      />
      <Tabs.Screen
        name="menu"
        options={{
          title: t('header.menu'),
          tabBarIcon: icon({ ios: 'line.3.horizontal', android: 'menu', web: 'menu' }),
        }}
      />
    </Tabs>
  );
}
