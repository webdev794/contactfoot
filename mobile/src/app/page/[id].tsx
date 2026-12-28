// A website page above the tabs (/page/<id>), in a WebView (phone app part 2): Football, Data and Plans pages, the bell's
// Notifications, sign-in and sign-up, My account (Settings) and sign-out. The website's access rules apply (a page a
// member may not open answers as on the website). An unknown id (an old or typed link) goes back to Home.
// /page/link?path=<website address> (part 5, lib/links.ts): a Contactfoot link to a page that is not in a tab (a news
// article, a trial day, sign-in, an address the app doesn't know), with the title of its menu page if it has one.

import { Redirect, Stack, useLocalSearchParams, useRouter } from 'expo-router';
import { useCallback } from 'react';

import { ShareButton } from '@/components/share-button';
import { SiteView } from '@/components/site-view';
import { useAccount } from '@/lib/account';
import { siteUrl } from '@/lib/config';
import { useT } from '@/lib/i18n';
import { openParam } from '@/lib/links';
import { appPage, linkedPageTitle } from '@/lib/pages';

/**
 * Sign-out (phones): run in the website's own page, as its "Sign out" button: POST /logout with the page's
 * XSRF-TOKEN cookie, then the website's Home, which the app turns into its own Home.
 */
const signOutScript = (logout: string, home: string) => `(function () {
  if (window.__cfSignOut) return;
  window.__cfSignOut = true;
  var m = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);
  fetch(${JSON.stringify(logout)}, {
    method: 'POST',
    credentials: 'same-origin',
    headers: { 'X-XSRF-TOKEN': m ? decodeURIComponent(m[1]) : '', 'X-Requested-With': 'XMLHttpRequest', Accept: 'text/html' }
  }).catch(function () {}).then(function () { window.location.replace(${JSON.stringify(home)}); });
})();
true;`;

export default function PageScreen() {
  const t = useT();
  const router = useRouter();
  const { refresh } = useAccount();
  const { id, path: linkPath } = useLocalSearchParams<{ id: string; path?: string }>();
  const linked = id === 'link' ? openParam(linkPath) : null;
  const page = linked ? { id: 'link', path: linked, title: linkedPageTitle(linked) } : appPage(id);
  const signOut = page?.id === 'sign_out';

  const onSiteHome = useCallback(() => {
    void refresh();
    if (router.canGoBack()) router.back();
    else router.replace('/');
  }, [refresh, router]);

  if (!page || page.id === 'home') return <Redirect href="/" />;
  return (
    <>
      <Stack.Screen options={{ title: page.title ? t(page.title) : 'Contactfoot', headerRight: () => <ShareButton /> }} />
      <SiteView
        path={page.path}
        onSiteHome={onSiteHome}
        injectOnLoad={signOut ? signOutScript(siteUrl('/logout'), siteUrl('/')) : undefined}
        coverText={signOut ? t('app.signing_out') : undefined}
      />
    </>
  );
}
