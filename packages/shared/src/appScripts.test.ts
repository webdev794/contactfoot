// Run: node --test packages/shared/src/appScripts.test.ts   (Node 23.6+ runs TypeScript directly)
// B310 (2026-12-31): the scripts the phone app injects into the website are template literals in
// mobile/src/components/site-view.tsx. A template turns "\/" into "/" and "\." into ".", so one single backslash in
// a regular expression broke the whole download bridge in APK preview 7 (QR code PNG/SVG and "Copy my data" did
// nothing). Every injected script must still parse once the template is applied.
// B330 (2026-12-31): the app's install patches react-native-webview so file downloads carry the sign-in cookie of
// the file's own address (a site in a subfolder such as /ContactFoot).
import assert from "node:assert/strict";
import { existsSync, readFileSync } from "node:fs";
import { test } from "node:test";

const MOBILE = new URL("../../../mobile/", import.meta.url);
const SITE_VIEW = readFileSync(new URL("src/components/site-view.tsx", MOBILE), "utf8");

/** Each template literal that starts with "(function", as the app sends it (interpolations replaced by 0). */
function injectedScripts(source: string): string[] {
  const scripts: string[] = [];
  let from = 0;
  for (;;) {
    const start = source.indexOf("`(function", from);
    if (start < 0) return scripts;
    let end = start + 1;
    while (end < source.length && source[end] !== "`") end += source[end] === "\\" ? 2 : 1;
    const body = source.slice(start + 1, end).replace(/\$\{[^{}]*\}/g, "0");
    scripts.push(new Function("return `" + body + "`;")() as string);
    from = end + 1;
  }
}

test("every script the app injects parses as JavaScript", () => {
  const scripts = injectedScripts(SITE_VIEW);
  assert.ok(scripts.length >= 5, `found ${scripts.length} scripts`);
  for (const code of scripts) {
    assert.doesNotThrow(() => new Function(code), code.slice(0, 80));
  }
});

test("the download bridge keeps its regular expressions (B310)", () => {
  const bridge = injectedScripts(SITE_VIEW).find((code) => code.includes("__cfAppBridge"));
  assert.ok(bridge);
  assert.ok(bridge.includes("/^(text\\/|application\\/(json|xml))/i"));
  assert.ok(bridge.includes("/\\.(png|jpe?g|gif|webp|svg|pdf)$/i"));
});

test("installs patch react-native-webview's download cookies (B330)", () => {
  const scripts = JSON.parse(readFileSync(new URL("package.json", MOBILE), "utf8")).scripts;
  assert.equal(scripts.postinstall, "node scripts/patch-webview-cookies.cjs");
  assert.equal(scripts["eas-build-post-install"], "node scripts/patch-webview-cookies.cjs");
  const kt = new URL(
    "node_modules/react-native-webview/android/src/main/java/com/reactnativecommunity/webview/RNCWebViewManagerImpl.kt",
    MOBILE,
  );
  if (!existsSync(kt)) return; // not installed here
  const source = readFileSync(kt, "utf8");
  assert.ok(source.includes("CookieManager.getInstance().getCookie(url)"));
  assert.ok(!source.includes("CookieManager.getInstance().getCookie(baseUrl)"));
});
