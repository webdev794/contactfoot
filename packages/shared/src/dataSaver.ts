// Data saver (decisions.md 2026-12-30; spec: "Data saver. On by default on mobile data: videos load only on tap and in
// the lowest quality, images are compressed, animations are off"; prototype: My passport's checkbox, videos
// preload="none"). One rule for the website (every page that plays videos) and the phone app (same pages).

/** The account's choice (users.data_saver). Guests have none: automatic. */
export const DATA_SAVER_CHOICES = ["auto", "on", "off"] as const;
export type DataSaverChoice = (typeof DATA_SAVER_CHOICES)[number];

/** What the browser tells about the connection (Network Information API; missing on iPhone and Firefox). */
export interface ConnectionHint {
  saveData?: boolean;
  type?: string;
  effectiveType?: string;
}

/** Connections slow enough to count as "a slow connection" (3G and below). */
export const SLOW_CONNECTIONS = ["slow-2g", "2g", "3g"] as const;

/**
 * Is the data saver on? "on" / "off" as chosen; "auto" (and guests, null, anything unknown) = on when the browser
 * asks to save data (Lite mode, Android's Data Saver), uses mobile data, or the connection is 3G or slower. A browser
 * that tells nothing (iPhone, Firefox) counts as off: the person can still choose "Always on".
 */
export function dataSaverOn(choice: string | null | undefined, connection?: ConnectionHint | null): boolean {
  if (choice === "on") return true;
  if (choice === "off") return false;
  if (!connection) return false;
  return (
    connection.saveData === true ||
    connection.type === "cellular" ||
    (SLOW_CONNECTIONS as readonly string[]).includes(connection.effectiveType ?? "")
  );
}

/** How a video element is shown. */
export interface VideoPlan {
  /** Put the <video> element on the page (else: a plain frame with a Play button and the file size). */
  mount: boolean;
  /** The link played: the lowest quality while the data saver is on, when there is one. */
  src: string | null;
  preload: "none" | "metadata";
  autoPlay: boolean;
}

/**
 * Data saver on: nothing loads before the person taps Play (no <video>, so no preload, no poster download), then the
 * lowest quality plays at once (preload="none" + autoplay: the tap was the request). Off: as before (metadata only,
 * autoplay only where the page asks for it after its own "Watch" tap).
 */
export function videoPlan(opts: {
  saver: boolean;
  tapped: boolean;
  url: string | null | undefined;
  lowUrl?: string | null;
  autoPlay?: boolean;
}): VideoPlan {
  const src = (opts.saver && opts.lowUrl ? opts.lowUrl : opts.url) || null;
  if (!src) return { mount: false, src: null, preload: "none", autoPlay: false };
  if (opts.saver) {
    return { mount: opts.tapped, src, preload: "none", autoPlay: opts.tapped };
  }
  return { mount: true, src, preload: "metadata", autoPlay: opts.autoPlay === true };
}

/** File size in megabytes for the Play button (1 MB = 1 048 576 bytes, as the upload limits), or null when unknown. */
export function sizeInMb(bytes: number | null | undefined): number | null {
  if (typeof bytes !== "number" || !Number.isFinite(bytes) || bytes <= 0) return null;
  const mb = bytes / 1048576;
  // One decimal under 10 MB, whole numbers above; never "0 MB" for a small file.
  return Math.max(0.1, mb < 10 ? Math.round(mb * 10) / 10 : Math.round(mb));
}
