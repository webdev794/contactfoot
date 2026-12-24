// Home for a guest (phone app part 1), with the website Home's public content: the hero and its three numbers (from
// the API, as the website), the poster, the greeting card ("See my offers", "Create my account"), "Recommended for you"
// with the guest's sign-in text, "Next steps" and "All services" (the 24 cards of packages/shared/src/nav.ts).
// Sign-in comes with part 2: until then the account buttons open the website.

import { SERVICES } from '@shared/nav';
import { Image } from 'expo-image';
import { useRouter } from 'expo-router';
import { useCallback, useEffect, useState } from 'react';
import { Pressable, RefreshControl, StyleSheet, View } from 'react-native';

import { Hero, HeroStat } from '@/components/hero';
import { AppText, Button, Panel, Screen, TextLink } from '@/components/ui';
import { Brand, Fonts, MinTouch, Radius, Spacing } from '@/constants/theme';
import { useColors } from '@/hooks/use-colors';
import { fetchHomeStats, type HomeStats } from '@/lib/api';
import { useI18n } from '@/lib/i18n';
import { initials, openPage, openWebsitePath } from '@/lib/pages';

type Load = { state: 'loading' } | { state: 'error' } | { state: 'done'; stats: HomeStats };

export default function HomeScreen() {
  const { t, number } = useI18n();
  const colors = useColors();
  const router = useRouter();
  const [load, setLoad] = useState<Load>({ state: 'loading' });
  const [refreshing, setRefreshing] = useState(false);

  const refresh = useCallback(async () => {
    try {
      setLoad({ state: 'done', stats: await fetchHomeStats() });
    } catch {
      setLoad({ state: 'error' });
    }
  }, []);

  useEffect(() => {
    void refresh();
  }, [refresh]);

  const stat = (key: keyof HomeStats) => (load.state === 'done' ? number(load.stats[key]) : '—');

  return (
    <Screen
      refreshControl={
        <RefreshControl
          refreshing={refreshing}
          onRefresh={() => {
            setRefreshing(true);
            void refresh().finally(() => setRefreshing(false));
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
        </Hero>
      </View>

      {load.state === 'error' ? (
        <Panel style={{ borderColor: Brand.alert, gap: 4 }}>
          <AppText accessibilityRole="alert">{t('app.load_error')}</AppText>
          <TextLink
            label={t('app.retry')}
            onPress={() => {
              setLoad({ state: 'loading' });
              void refresh();
            }}
          />
        </Panel>
      ) : null}

      <Image
        source={require('@/assets/images/home-poster.webp')}
        accessibilityLabel={t('home.poster_alt')}
        style={styles.poster}
        contentFit="cover"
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
          <Button kind="outline" label={t('home.create_account')} onPress={() => openWebsitePath('/register')} />
        </View>
      </Panel>

      {/* Recommended for you: for a guest, the website's sign-in text */}
      <Panel style={{ gap: 10 }}>
        <AppText variant="heading" accessibilityRole="header">
          {t('home.recommended')}
        </AppText>
        <View style={[styles.empty, { borderColor: colors.line }]}>
          <AppText mute style={styles.center}>
            {t('home.recommended_guest')}
          </AppText>
          <AppText variant="small" mute style={styles.center}>
            {t('app.sign_in_later')}
          </AppText>
          <View style={{ alignSelf: 'center' }}>
            <TextLink label={t('app.sign_in_website')} onPress={() => openWebsitePath('/login')} />
          </View>
        </View>
      </Panel>

      {/* Next steps */}
      <Panel style={{ gap: 4 }}>
        <AppText variant="heading" accessibilityRole="header">
          {t('home.next_steps')}
        </AppText>
        <Pressable accessibilityRole="link" onPress={() => openWebsitePath('/register')} style={styles.step}>
          <View style={styles.stepDot} />
          <AppText style={{ flex: 1 }}>{t('home.steps.create_account')}</AppText>
        </Pressable>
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

const styles = StyleSheet.create({
  bleed: { marginHorizontal: -Spacing.three },
  stats: { flexDirection: 'row', flexWrap: 'wrap', gap: 18, marginTop: 10 },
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
