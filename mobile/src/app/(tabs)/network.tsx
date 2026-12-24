import { MenuList } from '@/components/menu-list';
import { Screen } from '@/components/ui';
import { useT } from '@/lib/i18n';
import { guestGroupPages } from '@/lib/pages';

export default function NetworkScreen() {
  const t = useT();
  return (
    <Screen>
      <MenuList title={t('nav.network')} pages={guestGroupPages('network')} />
    </Screen>
  );
}
