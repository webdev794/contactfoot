// A website page that has no screen in the app yet (/page/<page id>): title and "Open on the website".

import { PAGES, type PageId } from '@shared/nav';
import { Stack, useLocalSearchParams } from 'expo-router';

import { PagePlaceholder } from '@/components/page-placeholder';
import { useT } from '@/lib/i18n';

export default function PageScreen() {
  const t = useT();
  const { id } = useLocalSearchParams<{ id: string }>();
  // An unknown id (an old or typed link) shows Home's page instead of an error.
  const page = PAGES.find((p) => p.id === id && !p.adminOnly && !p.clubOnly)?.id ?? ('home' as PageId);
  return (
    <>
      <Stack.Screen options={{ title: t(`nav.${page}`) }} />
      <PagePlaceholder id={page} />
    </>
  );
}
