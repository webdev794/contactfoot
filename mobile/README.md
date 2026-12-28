# Contactfoot phone app (Expo)

Expo SDK 58, Expo Router (routes in `src/app/`). Read `AGENTS.md` first (always `npx expo install`, versioned Expo docs).

The app shows the **website's pages inside the app** (WebViews, `react-native-webview`): only Home, the tabs, the menu,
the language picker and the bell are the app's own screens. The website hides its own header and footer when the
WebView's User-Agent contains `ContactfootApp/1` (APP MODE), pages open as `<site>/<path>?lang=<app language>`, and
`GET <site>/app/badge` (session cookie) gives `{ signed_in, bells, messages }` for the bell and the My space badge
(no `/app/badge` on the server yet = no badge and the guest's Home).

## Run

```powershell
. ..\dev-shell.ps1        # PowerShell, from the repo root's mobile folder
npm install               # once (node_modules is not in git)
npx expo start            # w = browser, a = Android emulator, QR code = Expo Go on a phone
```

Default server: the test server `https://testcaresortwork.co.in/ContactFoot`. Another server: set
`EXPO_PUBLIC_API_URL` (e.g. `http://127.0.0.1:8510` for a local website) in the shell or in `mobile/.env.local` before
`npx expo start` (Expo reads it when it bundles the app).

`react-native-webview` is part of Expo Go, so a phone with Expo Go can open the app from `npx expo start` without
building it.

Type check: `npx tsc --noEmit`.

### Run in a browser (testers)

`npx expo start --web` (or `w`) opens the app at `http://localhost:8081`. In the browser the WebView is an `<iframe>`
(`src/components/site-view.web.tsx`): the tabs, the page list of My space and Network, the Menu, the language (the
frame reloads with `?lang=`) and the loading bar can be checked; the browser can't read a page of another site in a
frame, so there is no page history (Android back), no switch to the app's Home and no badge (the website sends no CORS
headers for `/app/badge`). To see the website's APP MODE in the frame, start Chrome with a User-Agent that contains
the marker, e.g. `chrome --user-data-dir=<new folder> --user-agent="Mozilla/5.0 (Linux; Android 14) Chrome/131 Mobile ContactfootApp/1"`.
Sign-in in the frame works only when the website and the app share a site (e.g. both on `127.0.0.1`: the session
cookie is `SameSite=Lax`).

## Build the Android app (APK)

App identity (`app.json`): name **Contactfoot**, package `com.contactfoot.app` (change it before the first Play Store
upload if the client wants another: it can't change afterwards), version `1.0.0`, `versionCode` 1 (raise it for every
new upload), icon and splash made from the website's logo (`assets/images/icon.png`, `android-icon-foreground.png`,
`splash-icon.png`). The server the app uses is set at build time (`EXPO_PUBLIC_API_URL`, in `eas.json` for the cloud).
Links to that server's site folder open in the app (`app.config.ts` adds the Android intent filter for its host and
folder, autoVerify off; on Android 12+ turn them on once in the app's settings, Open by default › Add links; decisions.md
2026-12-28, part 5).

### A. In Expo's cloud (an Expo account; nothing to install)

```powershell
. ..\dev-shell.ps1
npx eas-cli login                                   # the owner's Expo account (LOGINS.private.md)
npx eas-cli build -p android --profile preview      # first time: let EAS create the Android signing key
```

The `preview` profile (`eas.json`) makes an installable **APK** (the link to download it is shown at the end and on
expo.dev). `production` makes the `.aab` for Google Play. EAS keeps the signing key in the account (decisions.md:
hand it to the client with the app).

### B. On this PC (JDK 17 + Android SDK in `E:\tools`)

Needs JDK 17 (e.g. `E:\tools\jdk-17`) and the Android SDK (e.g. `E:\tools\android-sdk`, with platform-tools, the
build-tools and platform of Expo SDK 58's `compileSdkVersion`). Then, in PowerShell:

```powershell
. ..\dev-shell.ps1
$env:JAVA_HOME = 'E:\tools\jdk-17'; $env:ANDROID_HOME = 'E:\tools\android-sdk'
$env:Path = "$env:JAVA_HOME\bin;$env:ANDROID_HOME\platform-tools;$env:Path"
$env:EXPO_PUBLIC_API_URL = 'https://testcaresortwork.co.in/ContactFoot'
npx expo prebuild -p android          # writes android/ (git-ignored, made again each time)
cd android; .\gradlew assembleRelease
# -> android\app\build\outputs\apk\release\app-release.apk
```

Release builds (both ways) are made smaller by `expo-build-properties` in `app.json` (decisions.md 2026-12-28): R8 code
shrinking and resource shrinking, ARM phones only (`armeabi-v7a`, `arm64-v8a`: every real Android phone; x86 emulators
need an image with ARM translation, Android 11+), native libraries compressed in the APK; `package.json`
`expo.autolinking.exclude` keeps out gesture-handler, reanimated and worklets (installed only as peers of expo-router's
drawer, never used). Minimum Android: Expo's default API 24 (Android 7), so Android 8 phones are covered.

Expo's generated project signs the release APK with the **debug key** (fine to install and test, not for Google Play;
a real upload key is set up before the store). A plain `http://` server needs `usesCleartextTraffic` and is for local
tests only; the test server is `https`.

## What is where

- `src/app/_layout.tsx`: frame (translations, theme, right-to-left, `AccountProvider`); `(tabs)/`: Home (the app's own
  screen), Opportunities (the website page), My space and Network (`components/group-tab.tsx`: the group's pages as
  buttons above one WebView that keeps its history), Menu (Football, Data, Plans, the account, the language);
  `page/[id].tsx`: a website page above the tabs (Menu pages, Notifications, sign-in, sign-up, My account, sign-out);
  `language.tsx`: the language picker.
- `src/components/site-view.tsx`: the WebView (User-Agent marker, cookies kept, Android back, loading bar, error panel
  with Try again, other sites in the browser, file inputs, "Copy my data" to the share sheet; offline on Android: the
  saved copy of a page opened before, under "You are offline: saved copy" + Try again); `site-view.web.tsx`: the
  browser version (`<iframe>`). `components/web-data-cleaner.tsx`: clears the WebViews' cookies and saved pages when a
  member who was signed in on the phone no longer is. `components/icon.tsx`: the 6 icons (PNGs from Material Symbols).
- `src/lib/account.tsx`: `/app/badge` (on start, when the app comes back, every 3 minutes, after page loads); whether
  the website answered (network back: saved copies are left); when to clear member pages (`memberDataStep`).
- Shared with the website (`../packages/shared`, imported as `@shared/...`, never copied): the 8 locale files
  (`@shared/i18n`), the menu and pages (`@shared/nav`), the app's address and badge rules (`@shared/appWeb`, node tests
  `appWeb.test.ts`), code lists. New app texts go in `scripts/i18n/specs/74-app.json`, then
  `node scripts/i18n/build-locales.mjs` from the repo root.
- `src/constants/theme.ts`: the website's colours (light and dark), fonts and sizes.
