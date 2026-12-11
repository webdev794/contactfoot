# Contactfoot

Website and Android/iPhone app that help African football players and coaches reach verified clubs, with no paid trials and guardian protection for under-18s.

| Folder | What it is |
|---|---|
| `backend/` | Laravel 12 + Inertia + React: the website, club dashboard, admin console, and the API for the app |
| `mobile/` | Expo (React Native) app for Android and iPhone |
| `packages/shared/` | TypeScript code used by both the website and the app |

## Start working

```powershell
cd E:\Projects\contactfoot
. .\dev-shell.ps1          # puts PHP 8.4, Node 24 and Composer from E: first on PATH
```

Start MySQL in the XAMPP control panel (`E:\xampp`), then:

```powershell
cd backend; composer run dev      # website at http://127.0.0.1:8000
cd mobile;  npx expo start        # scan the QR code with Expo Go
```
