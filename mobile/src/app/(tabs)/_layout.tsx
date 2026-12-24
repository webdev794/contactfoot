// Bottom tabs, matching the website's menu (decisions.md 2026-12-24): Home, Opportunities, My space, Network, and
// "Menu" with Football, Data, Plans and the language. Each tab's header carries the logo and the language button.

import { Image } from 'expo-image';
import { Tabs } from 'expo-router';
import { SymbolView, type SymbolViewProps } from 'expo-symbols';
import type { ColorValue } from 'react-native';

import { LanguageButton } from '@/components/language-button';
import { headerStyle } from '@/constants/theme';
import { useColors } from '@/hooks/use-colors';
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
      style={{ width: 170, height: 30, borderRadius: 6 }}
      contentFit="contain"
    />
  );
}

export default function TabLayout() {
  const t = useT();
  const colors = useColors();
  return (
    <Tabs
      screenOptions={{
        ...headerStyle,
        headerTitle: () => <Logo />,
        headerTitleAlign: 'left',
        headerRight: () => <LanguageButton />,
        tabBarActiveTintColor: colors.accent,
        tabBarInactiveTintColor: colors.mute,
        tabBarStyle: { backgroundColor: colors.card, borderTopColor: colors.line },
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
        options={{ title: t('nav.my_space'), tabBarIcon: icon({ ios: 'person.crop.circle', android: 'person', web: 'person' }) }}
      />
      <Tabs.Screen
        name="network"
        options={{ title: t('nav.network'), tabBarIcon: icon({ ios: 'person.3.fill', android: 'groups', web: 'groups' }) }}
      />
      <Tabs.Screen
        name="menu"
        options={{
          title: t('header.menu'),
          tabBarIcon: icon({ ios: 'line.3.horizontal', android: 'menu', web: 'menu' })
        }}
      />
    </Tabs>
  );
}
