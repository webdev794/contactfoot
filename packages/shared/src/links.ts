// Links inside the phone app (Website app mode, decisions.md 2026-12-24). No imports: also run by node --test.

/** True when href (absolute or relative) points to the same site (scheme, host and port) as the page at pageUrl. */
export function isSameSite(href: string, pageUrl: string): boolean {
  try {
    const page = new URL(pageUrl);
    const target = new URL(href, page);
    return (
      (target.protocol === "http:" || target.protocol === "https:") &&
      target.origin === page.origin
    );
  } catch {
    return false;
  }
}

/**
 * Whether a link that the website opens in a new tab should still do so. In the phone app (appMode) a link to the same
 * site opens in the same view, so it stays inside the app (a WebView has no tabs); links to other sites keep their new
 * tab (the app hands them to the phone's browser). On the website every such link keeps its new tab.
 */
export function opensNewTab(
  href: string,
  pageUrl: string,
  appMode: boolean,
): boolean {
  return !(appMode && isSameSite(href, pageUrl));
}
