// The new-version notice on Home (phone app part 6, decisions.md 2026-12-28): until the app is on the Play Store the
// APK is shared as a file, so the website names the newest version and its download address (GET /api/v1/home `app`,
// env APP_LATEST_VERSION / APP_DOWNLOAD_URL). When this app's version is lower, a small banner says so; "Download" opens
// the address in the phone's browser (which downloads the APK); "Not now" hides it for that version (a newer version
// shows it again). Rules: packages/shared/src/appUi.ts updateNotice.

import { updateNotice, type AppRelease } from '@shared/appUi';
import { useState } from 'react';
import { Linking, StyleSheet, View } from 'react-native';

import { AppText, Button, Panel } from '@/components/ui';
import { Brand } from '@/constants/theme';
import { APP_VERSION } from '@/lib/config';
import { useT } from '@/lib/i18n';
import { openWebsite } from '@/lib/pages';
import { getSetting, setSetting } from '@/lib/storage';

const DISMISSED = 'update_dismissed';

export function UpdateBanner({ release }: { release: AppRelease }) {
  const t = useT();
  const [dismissed, setDismissed] = useState(() => getSetting(DISMISSED));
  const notice = updateNotice(APP_VERSION, release, dismissed);
  if (!notice) return null;
  return (
    <Panel style={[styles.panel, { borderColor: Brand.sun }]}>
      <AppText accessibilityRole="alert" style={{ fontWeight: '600' }}>
        {t('app.update_available')}
      </AppText>
      <View style={styles.buttons}>
        <Button
          label={t('app.update_download')}
          onPress={() => {
            // The phone's own browser (not a tab inside the app), so the file is downloaded and can be installed.
            Linking.openURL(notice.url).catch(() => openWebsite(notice.url));
          }}
        />
        <Button
          kind="outline"
          label={t('app.update_later')}
          onPress={() => {
            setSetting(DISMISSED, notice.version);
            setDismissed(notice.version);
          }}
        />
      </View>
    </Panel>
  );
}

const styles = StyleSheet.create({
  panel: { gap: 10, borderWidth: 2, padding: 14 },
  buttons: { flexDirection: 'row', flexWrap: 'wrap', gap: 10 },
});
