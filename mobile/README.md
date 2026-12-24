# Contactfoot phone app (Expo)

Expo SDK 58, Expo Router (routes in `src/app/`). Read `AGENTS.md` first (always `npx expo install`, versioned Expo docs).

## Run

```powershell
. ..\dev-shell.ps1        # PowerShell, from the repo root's mobile folder
npm install               # once (node_modules is not in git)
npx expo start            # w = browser, a = Android emulator, QR code = Expo Go on a phone
```

The app talks to the website's JSON API (`backend/routes/api.php`, under `/api/v1`). Default server: the test server
`https://testcaresortwork.co.in/ContactFoot`. Another server: set `EXPO_PUBLIC_API_URL` (e.g. `http://127.0.0.1:8000`
for a local website) in the shell or in `mobile/.env.local` before `npx expo start`.

Type check: `npx tsc --noEmit`.

## What is where

- `src/app/_layout.tsx`: frame (translations, theme, right-to-left), `(tabs)/`: the tabs (Home, Opportunities,
  My space, Network, Menu), `page/[id].tsx`: website pages not in the app yet ("Open on the website"),
  `language.tsx`: the language picker.
- Shared with the website (`../packages/shared`, imported as `@shared/...`, never copied): the 8 locale files
  (`@shared/i18n`), the menu and pages (`@shared/nav`), code lists. New app texts go in
  `scripts/i18n/specs/74-app.json`, then `node scripts/i18n/build-locales.mjs` from the repo root.
- `src/constants/theme.ts`: the website's colours (light and dark), fonts and sizes.
