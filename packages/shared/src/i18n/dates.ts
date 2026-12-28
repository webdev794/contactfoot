// Date formats shared by the web app and the Expo app (no imports: also run by node --test, see dates.test.ts).

const shortDateFormats = new Map<string, Intl.DateTimeFormat>();

/**
 * Day and short month ("23 Oct", "Thu 23 Oct" with weekday), with the year when the date is not in the current year
 * ("23 Oct 2027"; B121). Use it for every day-month date on the site (deadlines, events, kick-offs, bell texts).
 * date: a Date, an ISO date-time, or a "Y-m-d" day (read at local noon, so it never moves to the day before).
 * intl: an Intl locale tag (INTL_LOCALES[locale], or useLocale().intl on the web).
 */
export function shortDate(
  date: Date | string,
  intl: string,
  options: { weekday?: boolean; now?: Date } = {},
): string {
  const d =
    typeof date === "string"
      ? new Date(/^\d{4}-\d{2}-\d{2}$/.test(date) ? `${date}T12:00:00` : date)
      : date;
  if (Number.isNaN(d.getTime())) return "";
  const withYear =
    d.getFullYear() !== (options.now ?? new Date()).getFullYear();
  const key = `${intl}|${options.weekday ? 1 : 0}|${withYear ? 1 : 0}`;
  let format = shortDateFormats.get(key);
  if (!format) {
    format = new Intl.DateTimeFormat(intl, {
      ...(options.weekday ? { weekday: "short" as const } : {}),
      day: "numeric",
      month: "short",
      ...(withYear ? { year: "numeric" as const } : {}),
    });
    shortDateFormats.set(key, format);
  }
  return format.format(d);
}

/**
 * The year of a date when it is not the current year, else '' (B121): for date blocks that show the day and the month
 * apart ("21 / Jan"), so a date next year reads "21 / Jan / 2027".
 */
export function otherYear(
  date: Date | string,
  intl: string,
  now: Date = new Date(),
): string {
  const d =
    typeof date === "string"
      ? new Date(/^\d{4}-\d{2}-\d{2}$/.test(date) ? `${date}T12:00:00` : date)
      : date;
  if (Number.isNaN(d.getTime()) || d.getFullYear() === now.getFullYear())
    return "";
  return new Intl.DateTimeFormat(intl, { year: "numeric" }).format(d);
}

/**
 * A full date with the year ("28 December 2026"), whatever the year: for texts read long after they were written, such as
 * the "Last updated" date of the legal pages (B255). The day-month rule of shortDate (B121) is for cards and bells.
 */
export function longDate(date: Date | string, intl: string): string {
  const d =
    typeof date === "string"
      ? new Date(/^\d{4}-\d{2}-\d{2}$/.test(date) ? `${date}T12:00:00` : date)
      : date;
  if (Number.isNaN(d.getTime())) return "";
  return new Intl.DateTimeFormat(intl, { dateStyle: "long" }).format(d);
}
