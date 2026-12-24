// Phones: the layout direction comes from I18nManager (lib/direction.ts), so the root is a plain full-size view.
// The browser version is direction-root.web.tsx.

import type { ReactNode } from 'react';
import { View } from 'react-native';

export function DirectionRoot({ children }: { rtl: boolean; lang: string; children: ReactNode }) {
  return <View style={{ flex: 1 }}>{children}</View>;
}
