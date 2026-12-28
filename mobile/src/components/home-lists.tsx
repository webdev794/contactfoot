// Home's newest offers and next trial days (phone app part 6, decisions.md 2026-12-28), under the hero's numbers: the
// cards of GET /api/v1/home (only what the website shows a guest). Tapping an offer opens the Opportunities tab on it
// (/opportunities?offer=<id>, as the website Home's links); tapping a trial day opens /trial-days?event=<id> above
// the tabs. An empty list is one short line (no empty box). The trial day's date box goes above its text when the
// text would be too narrow (a 320 dp phone with big text: packages/shared/src/appUi.ts homeCardLayout).

import { homeCardLayout, type HomeOffer, type HomeTrialDay } from '@shared/appUi';
import { otherYear, shortDate } from '@shared/i18n';
import { useRouter } from 'expo-router';
import { useMemo, type ReactNode } from 'react';
import { Pressable, StyleSheet, View, useWindowDimensions } from 'react-native';

import { AppText, FontText, Panel, TextLink } from '@/components/ui';
import { Brand, Fonts, Radius } from '@/constants/theme';
import { useColors } from '@/hooks/use-colors';
import { siteUrl } from '@/lib/config';
import { useI18n } from '@/lib/i18n';
import { appHrefForSiteUrl } from '@/lib/links';
import { openPage } from '@/lib/pages';

type T = ReturnType<typeof useI18n>['t'];

/** The labels of the codes (positions, offer types…) and countries, as the website's useLabels. */
function useLabels() {
  const { t, intl } = useI18n();
  return useMemo(() => {
    let regions: Intl.DisplayNames | null = null;
    try {
      regions = typeof Intl.DisplayNames === 'function' ? new Intl.DisplayNames([intl], { type: 'region' }) : null;
    } catch {
      regions = null;
    }
    const code = (prefix: string, value: string | null) => {
      if (!value) return '';
      const key = `${prefix}.${value}`;
      const text = t(key);
      return text === key ? value.replace(/_/g, ' ') : text;
    };
    // The API names the country in the app's language (phones have no country names of their own: Hermes).
    const country = (value: string | null, name: string | null) => {
      if (name) return name;
      if (!value) return '';
      try {
        return regions?.of(value) ?? value;
      } catch {
        return value;
      }
    };
    return { code, country };
  }, [t, intl]);
}

function ages(t: T, min: number | null, max: number | null): string {
  if (min !== null && max !== null) return t('opportunities.ages', { min, max });
  if (min !== null) return t('opportunities.ages_from', { min });
  if (max !== null) return t('opportunities.ages_to', { max });
  return '';
}

const place = (city: string, country: string) => [city, country].filter(Boolean).join(', ');

export function HomeOffers({ offers }: { offers: HomeOffer[] }) {
  const { t, intl } = useI18n();
  const label = useLabels();
  const router = useRouter();
  return (
    <Panel style={styles.panel}>
      <AppText variant="heading" accessibilityRole="header">
        {t('home.latest_offers')}
      </AppText>
      {offers.length === 0 ? (
        <AppText mute>{t('home.latest_empty')}</AppText>
      ) : (
        offers.map((o) => {
          const title = label.code('positions', o.position) || label.code('offer_types', o.type);
          const meta = [
            place(o.city, label.country(o.country, o.countryName)),
            o.position ? label.code('offer_types', o.type) : '',
            ages(t, o.ageMin, o.ageMax),
            o.deadline ? `${t('home.closes')} ${shortDate(o.deadline, intl)}` : '',
          ].filter(Boolean);
          return (
            <Card
              key={o.id}
              label={[title, o.club, ...meta, o.womens ? t('opportunities.tag.womens') : ''].filter(Boolean).join(', ')}
              onPress={() => {
                const href = appHrefForSiteUrl(siteUrl(`/opportunities?offer=${o.id}`));
                if (href) router.navigate(href as never);
              }}>
              <View style={{ flex: 1, minWidth: 0, gap: 2 }}>
                <AppText style={styles.title}>{title}</AppText>
                {o.club ? <AppText style={styles.club}>{o.club}</AppText> : null}
                <AppText variant="small" mute>
                  {meta.join(' · ')}
                </AppText>
                {o.womens ? <Tag text={t('opportunities.tag.womens')} /> : null}
              </View>
            </Card>
          );
        })
      )}
      <View style={styles.more}>
        <TextLink label={t('app.all_offers')} onPress={() => openPage(router, 'opportunities')} />
      </View>
    </Panel>
  );
}

export function HomeTrialDays({ days }: { days: HomeTrialDay[] }) {
  const { t, intl, number } = useI18n();
  const label = useLabels();
  const router = useRouter();
  const colors = useColors();
  const { width, fontScale } = useWindowDimensions();
  const layout = homeCardLayout(width, fontScale);
  return (
    <Panel style={styles.panel}>
      <AppText variant="heading" accessibilityRole="header">
        {t('app.next_trial_days')}
      </AppText>
      {days.length === 0 ? (
        <AppText mute>{t('app.no_trial_days')}</AppText>
      ) : (
        days.map((d) => {
          const when = new Date(`${d.date}T12:00:00`);
          const year = otherYear(d.date, intl);
          const meta = [
            place(d.city, label.country(d.country, d.countryName)),
            d.position ? label.code('positions', d.position) : '',
            ages(t, d.ageMin, d.ageMax),
          ].filter(Boolean);
          const spots =
            d.spotsLeft > 0 ? t('trial_days.spots_left', { count: number(d.spotsLeft) }) : t('trial_days.full');
          const day = [shortDate(d.date, intl, { weekday: true }), d.time ?? ''].filter(Boolean).join(' · ');
          return (
            <Card
              key={d.id}
              label={[day, d.title, d.club, ...meta, spots, d.womens ? t('opportunities.tag.womens') : '']
                .filter(Boolean)
                .join(', ')}
              onPress={() => {
                const href = appHrefForSiteUrl(siteUrl(`/trial-days?event=${d.id}`));
                if (href) router.push(href as never);
              }}
              stacked={!layout.dateBeside}>
              <View
                style={[
                  styles.dateBox,
                  { minWidth: layout.dateBox, backgroundColor: colors.soft },
                  !layout.dateBeside && styles.dateBoxAbove,
                ]}>
                <FontText style={[styles.dateDay, { color: colors.ink, fontFamily: Fonts.display }]}>
                  {new Intl.DateTimeFormat(intl, { day: 'numeric' }).format(when)}
                </FontText>
                <FontText style={[styles.dateMonth, { color: colors.mute }]}>
                  {[new Intl.DateTimeFormat(intl, { month: 'short' }).format(when), year].filter(Boolean).join(' ')}
                </FontText>
              </View>
              <View style={{ flex: layout.dateBeside ? 1 : undefined, minWidth: 0, gap: 2 }}>
                <AppText style={styles.title}>{d.title}</AppText>
                {d.club ? <AppText style={styles.club}>{d.club}</AppText> : null}
                <AppText variant="small" mute>
                  {[day, ...meta].join(' · ')}
                </AppText>
                <AppText
                  variant="small"
                  style={{ color: d.spotsLeft > 0 ? colors.accent : Brand.alert, fontWeight: '600' }}>
                  {spots}
                </AppText>
                {d.womens ? <Tag text={t('opportunities.tag.womens')} /> : null}
              </View>
            </Card>
          );
        })
      )}
      <View style={styles.more}>
        <TextLink label={t('app.all_trial_days')} onPress={() => openPage(router, 'trial_days')} />
      </View>
    </Panel>
  );
}

function Card({
  label,
  onPress,
  stacked = false,
  children,
}: {
  label: string;
  onPress: () => void;
  stacked?: boolean;
  children: ReactNode;
}) {
  const colors = useColors();
  return (
    <Pressable
      accessibilityRole="link"
      accessibilityLabel={label}
      onPress={onPress}
      style={({ pressed }) => [
        styles.card,
        stacked && styles.cardStacked,
        { borderColor: pressed ? Brand.pitch2 : colors.line, backgroundColor: colors.card },
      ]}>
      {children}
    </Pressable>
  );
}

function Tag({ text }: { text: string }) {
  return (
    <View style={styles.tag}>
      <FontText style={styles.tagText}>{text}</FontText>
    </View>
  );
}

const styles = StyleSheet.create({
  panel: { gap: 10 },
  card: {
    minHeight: 64,
    flexDirection: 'row',
    alignItems: 'center',
    gap: 10,
    borderWidth: 1,
    borderRadius: Radius.button + 2,
    padding: 12,
  },
  cardStacked: { flexDirection: 'column', alignItems: 'stretch' },
  title: { fontWeight: '700' },
  club: { fontWeight: '600' },
  dateBox: { borderRadius: Radius.button, paddingVertical: 6, paddingHorizontal: 4, alignItems: 'center' },
  dateBoxAbove: {
    alignSelf: 'flex-start',
    flexDirection: 'row',
    gap: 6,
    alignItems: 'baseline',
    paddingHorizontal: 10,
  },
  dateDay: { fontSize: 22, lineHeight: 24, fontWeight: '800' },
  dateMonth: { fontSize: 13, lineHeight: 16 },
  tag: {
    alignSelf: 'flex-start',
    marginTop: 4,
    backgroundColor: Brand.mint,
    borderRadius: Radius.chip,
    paddingHorizontal: 8,
    paddingVertical: 2,
  },
  tagText: { color: Brand.pitch, fontSize: 12, fontWeight: '600' },
  more: { alignSelf: 'flex-start' },
});
