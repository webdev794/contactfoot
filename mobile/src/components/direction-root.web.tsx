// Browser (Expo web): react-native-web lays out a view and everything inside it right-to-left when the view has
// dir="rtl" (it gives its children the direction through its locale context), so the root view carries the
// language's direction and code, as the website's <html dir lang>.

import { createElement, type ReactNode } from 'react';
import { View } from 'react-native';

export function DirectionRoot({ rtl, lang, children }: { rtl: boolean; lang: string; children: ReactNode }) {
  // dir and lang are react-native-web props that React Native's View types don't list.
  const props = { dir: rtl ? 'rtl' : 'ltr', lang, style: { flex: 1 }, children } as unknown as React.ComponentProps<typeof View>;
  return createElement(View, props);
}
