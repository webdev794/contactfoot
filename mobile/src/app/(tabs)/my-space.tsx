import { MenuList } from '@/components/menu-list';
import { Screen } from '@/components/ui';
import { useT } from '@/lib/i18n';
import { guestGroupPages } from '@/lib/pages';

export default function MySpaceScreen() {
  const t = useT();
  return (
    <Screen>
      <MenuList title={t('nav.my_space')} pages={guestGroupPages('my_space')} />
    </Screen>
  );
}
