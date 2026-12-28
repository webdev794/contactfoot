// The app's few icons (tabs, bell, Share): small white PNGs drawn from Google's Material Symbols (Apache 2.0; Share redrawn in
// its shape, 1×, 2×, 3×), tinted here.
// They replace expo-symbols, whose Android version ships the whole 1 MB Material Symbols font (decisions.md
// 2026-12-28, smaller app).

import { Image, type ColorValue } from 'react-native';

const ICONS = {
  home: require('@/assets/images/icons/home.png'),
  work: require('@/assets/images/icons/work.png'),
  person: require('@/assets/images/icons/person.png'),
  groups: require('@/assets/images/icons/groups.png'),
  menu: require('@/assets/images/icons/menu.png'),
  notifications: require('@/assets/images/icons/notifications.png'),
  share: require('@/assets/images/icons/share.png'),
} as const;

export type IconName = keyof typeof ICONS;

export function Icon({ name, color, size = 24 }: { name: IconName; color: ColorValue; size?: number }) {
  return (
    <Image
      source={ICONS[name]}
      style={{ width: size, height: size, tintColor: color }}
      accessible={false}
      importantForAccessibility="no"
    />
  );
}
