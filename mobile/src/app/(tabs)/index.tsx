// Home (phone app parts 1 and 2), with the website Home's public content: the hero and its three numbers (from the API,
// as the website), the poster, the greeting card, "Recommended for you", "Next steps" and "All services" (the 24
// cards of packages/shared/src/nav.ts). A guest gets "Create my account" and "Sign in" (the website's pages, in the
// app); a signed-in member (/app/badge) gets "My space", the unread messages and the passport step. Every page opens
// in the app (lib/pages.ts). The last numbers the app got are kept on the phone: without network, Home shows them with
// their date instead of dashes (packages/shared/src/appUi.ts), and "Try again" stays. The error text says "check your
// connection" only when the phone has no network, else "not available right now" (part 4, lib/network.ts). The header's
// Share button shares the website's Home address (part 5). Under the numbers (part 6): the new-version notice, the 3
// newest offers and the next 3 trial days (components/home-lists.tsx), saved on the phone with the numbers for offline.

import {
  homeFeedToSave,
  LOAD_PROBLEM_TEXT,
  readSavedHomeFeed,
  type HomeFeed,
  type HomeNumbers,
  type LoadProblem,
  type SavedHomeFeed,
} from '@shared/appUi';
import { shortDate } from '@shared/i18n';
import { SERVICES } from '@shared/nav';
import { useRouter } from 'expo-router';
import { useCallback, useEffect, useState } from 'react';
import { Image, Pressable, RefreshControl, StyleSheet, View } from 'react-native';

import { Hero, HeroStat } from '@/components/hero';
import { HomeOffers, HomeTrialDays } from '@/components/home-lists';
import { AppText, Button, Panel, Screen, TextLink } from '@/components/ui';
import { Brand, Fonts, MinTouch, Radius, Spacing } from '@/constants/theme';
import { UpdateBanner } from '@/components/update-banner';
import { useColors } from '@/hooks/use-colors';
import { ApiError, fetchHome } from '@/lib/api';
import { useI18n } from '@/lib/i18n';
import { useAccount } from '@/lib/account';
import { problemOf } from '@/lib/network';
import { initials, openPage } from '@/lib/pages';
import { useStaticShareTarget } from '@/lib/share';
import { getSetting, setSetting } from '@/lib/storage';

const SAVED_NUMBERS = 'home_numbers';

type Load = { state: 'loading' } | { state: 'error'; problem: LoadProblem } | { state: 'done'; feed: HomeFeed };

export default function HomeScreen() {
  const { t, number, intl, locale } = useI18n();
  const { signedIn, badge, refresh: refreshBadge } = useAccount();
  const unread = signedIn ? (badge?.messages ?? 0) : 0;
  const colors = useColors();
  const router = useRouter();
  const [load, setLoad] = useState<Load>({ state: 'loading' });
  const [refreshing, setRefreshing] = useState(false);
  useStaticShareTarget('home', '/', 'Contactfoot');
  // The last numbers and cards the app got (read once from the phone; updated after each answer).
  const [saved, setSaved] = useState<SavedHomeFeed | null>(() => readSavedHomeFeed(getSetting(SAVED_NUMBERS)));

  // Loaded again when the language changes (the API names the countries in the app's language).
  const refresh = useCallback(async () => {
    try {
      const feed = await fetchHome(locale);
      const raw = homeFeedToSave(feed, locale);
      setSetting(SAVED_NUMBERS, raw);
      setSaved(readSavedHomeFeed(raw));
      setLoad({ state: 'done', feed });
    } catch (error) {
      // No network on the phone: "check your connection"; online but the website answered with an error or not at
      // all (404 while the test site has no /api/v1/home, 500, timeout): "not available right now" (part 4).
      const problem = await problemOf(error instanceof ApiError ? error.answered : true);
      setLoad({ state: 'error', problem });
    }
  }, [locale]);

  useEffect(() => {
    // Loads the numbers from the website (an outside system): the state changes after the answer comes.
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void refresh();
  }, [refresh]);

  // Live numbers and cards; while loading or without network the saved ones (with their date), else dashes and no lists.
  const shown = load.state === 'done' ? null : saved;
  const feed = load.state === 'done' ? load.feed : (shown?.feed ?? null);
  const stat = (key: keyof HomeNumbers) =>
    load.state === 'done' ? number(load.feed.stats[key]) : shown ? number(shown.stats[key]) : '—';
  const savedWhen = shown
    ? t('app.saved_numbers', {
        date: shortDate(shown.savedAt, intl),
        time: new Intl.DateTimeFormat(intl, { hour: '2-digit', minute: '2-digit' }).format(new Date(shown.savedAt)),
      })
    : '';

  return (
    <Screen
      refreshControl={
        <RefreshControl
          refreshing={refreshing}
          onRefresh={() => {
            setRefreshing(true);
            void Promise.all([refresh(), refreshBadge()]).finally(() => setRefreshing(false));
          }}
        />
      }>
      <View style={styles.bleed}>
        <Hero title={t('pages.home.title')} subtitle={t('pages.home.subtitle')}>
          <View style={styles.stats} accessibilityLiveRegion="polite">
            <HeroStat value={stat('open_offers')} label={t('home.stats.open_offers')} />
            <HeroStat value={stat('countries_covered')} label={t('home.stats.countries_covered')} />
            <HeroStat value={stat('new_today')} label={t('home.stats.new_today')} />
          </View>
          {savedWhen ? <AppText style={styles.savedWhen}>{savedWhen}</AppText> : null}
        </Hero>
      </View>

      {load.state === 'error' ? (
        <Panel style={{ borderColor: Brand.alert, gap: 4 }}>
          <AppText accessibilityRole="alert">{t(LOAD_PROBLEM_TEXT[load.problem])}</AppText>
          <TextLink
            label={t('app.retry')}
            onPress={() => {
              setLoad({ state: 'loading' });
              void refresh();
            }}
          />
        </Panel>
      ) : null}

      {feed ? <UpdateBanner release={feed.app} /> : null}
      {feed?.offers ? <HomeOffers offers={feed.offers} /> : null}
      {feed?.trialDays ? <HomeTrialDays days={feed.trialDays} /> : null}

      <Image
        source={require('@/assets/images/home-poster.webp')}
        accessibilityLabel={t('home.poster_alt')}
        style={styles.poster}
        resizeMode="cover"
      />

      {/* Greeting card */}
      <Panel style={{ gap: 14, padding: 14 }}>
        <View style={styles.greeting}>
          <View style={styles.avatar}>
            <AppText style={styles.avatarText}>CF</AppText>
          </View>
          <View style={{ flex: 1 }}>
            <AppText variant="title" accessibilityRole="header">
              {t('home.hello')}
            </AppText>
            <AppText variant="small" mute>
              {t('home.poster_alt')}
            </AppText>
          </View>
        </View>
        <View style={styles.buttons}>
          <Button label={t('home.see_offers')} onPress={() => openPage(router, 'opportunities')} />
          {signedIn ? (
            <Button kind="outline" label={t('nav.my_space')} onPress={() => router.navigate('/my-space')} />
          ) : (
            <Button kind="outline" label={t('home.create_account')} onPress={() => openPage(router, 'register')} />
          )}
        </View>
      </Panel>

      {/* Recommended for you: for a guest, the website's sign-in text; for a member, the offers board */}
      <Panel style={{ gap: 10 }}>
        <AppText variant="heading" accessibilityRole="header">
          {t('home.recommended')}
        </AppText>
        <View style={[styles.empty, { borderColor: colors.line }]}>
          {signedIn ? (
            <View style={{ alignSelf: 'center' }}>
              <TextLink label={t('home.steps.browse_offers')} onPress={() => openPage(router, 'opportunities')} />
            </View>
          ) : (
            <>
              <AppText mute style={styles.center}>
                {t('home.recommended_guest')}
              </AppText>
              <View style={{ alignSelf: 'center' }}>
                <TextLink label={t('header.sign_in')} onPress={() => openPage(router, 'login')} />
              </View>
            </>
          )}
        </View>
      </Panel>

      {/* Next steps */}
      <Panel style={{ gap: 4 }}>
        <AppText variant="heading" accessibilityRole="header">
          {t('home.next_steps')}
        </AppText>
        {signedIn ? (
          <>
            {unread > 0 ? (
              <Step
                label={t('home.steps.unread', { count: number(unread) })}
                onPress={() => openPage(router, 'messages')}
              />
            ) : null}
            <Step label={t('home.steps.complete_passport')} onPress={() => openPage(router, 'passport')} />
            <Step label={t('home.steps.browse_offers')} onPress={() => openPage(router, 'opportunities')} />
          </>
        ) : (
          <Step label={t('home.steps.create_account')} onPress={() => openPage(router, 'register')} />
        )}
      </Panel>

      {/* All services */}
      <AppText variant="heading" accessibilityRole="header" style={{ fontSize: 26, lineHeight: 30 }}>
        {t('home.all_services')}{' '}
        <AppText mute style={{ fontFamily: Fonts.sans, fontWeight: '400', fontSize: 16 }}>
          ({number(SERVICES.length)})
        </AppText>
      </AppText>
      <View style={styles.services}>
        {SERVICES.map((id, i) => {
          const title = t(`nav.${id}`);
          return (
            <Pressable
              key={id}
              accessibilityRole="link"
              onPress={() => openPage(router, id)}
              style={({ pressed }) => [
                styles.service,
                { backgroundColor: colors.card, borderColor: pressed ? Brand.pitch2 : colors.line },
              ]}>
              <View
                style={[
                  styles.serviceIcon,
                  i % 3 === 0 && { backgroundColor: Brand.sun },
                  i % 3 === 2 && { backgroundColor: colors.soft },
                ]}>
                <AppText style={[styles.serviceInitials, i % 3 !== 0 && { color: colors.ink }]}>
                  {initials(title)}
                </AppText>
              </View>
              <View style={{ flex: 1 }}>
                <AppText style={{ fontWeight: '600' }}>{title}</AppText>
                <AppText variant="small" mute>
                  {t(`services.${id}`)}
                </AppText>
              </View>
            </Pressable>
          );
        })}
      </View>
    </Screen>
  );
}

function Step({ label, onPress }: { label: string; onPress: () => void }) {
  return (
    <Pressable accessibilityRole="link" onPress={onPress} style={styles.step}>
      <View style={styles.stepDot} />
      <AppText style={{ flex: 1 }}>{label}</AppText>
    </Pressable>
  );
}

const styles = StyleSheet.create({
  bleed: { marginHorizontal: -Spacing.three },
  stats: { flexDirection: 'row', flexWrap: 'wrap', gap: 18, marginTop: 10 },
  savedWhen: { color: Brand.chalk, fontSize: 13, lineHeight: 18 },
  poster: { width: '100%', aspectRatio: 3 / 2, borderRadius: 16, backgroundColor: Brand.posterBg },
  greeting: { flexDirection: 'row', alignItems: 'center', gap: 12 },
  avatar: {
    width: 56,
    height: 56,
    borderRadius: 28,
    backgroundColor: Brand.sun,
    alignItems: 'center',
    justifyContent: 'center',
  },
  avatarText: { color: Brand.onSun, fontSize: 24, fontWeight: '800', fontFamily: Fonts.display },
  buttons: { flexDirection: 'row', flexWrap: 'wrap', gap: 10 },
  empty: { borderWidth: 1, borderStyle: 'dashed', borderRadius: 12, padding: 20, gap: 8 },
  center: { textAlign: 'center' },
  step: { minHeight: MinTouch, flexDirection: 'row', alignItems: 'center', gap: 12, paddingVertical: 6 },
  stepDot: { width: 10, height: 10, borderRadius: 5, backgroundColor: Brand.sun },
  services: { flexDirection: 'row', flexWrap: 'wrap', gap: 10 },
  service: {
    flexGrow: 1,
    flexBasis: 230,
    minHeight: 64,
    flexDirection: 'row',
    alignItems: 'center',
    gap: 12,
    borderWidth: 1,
    borderRadius: Radius.button + 2,
    padding: 12,
  },
  serviceIcon: {
    width: 40,
    height: 40,
    borderRadius: 20,
    alignItems: 'center',
    justifyContent: 'center',
    borderWidth: 1,
    borderColor: 'transparent',
  },
  serviceInitials: { color: '#10201a', fontSize: 17, fontWeight: '800', fontFamily: Fonts.display },
});
